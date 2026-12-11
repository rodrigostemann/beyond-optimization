<?php
/**
 * Optimizes and restores media library images.
 *
 * For each JPG/PNG attachment it processes the main file and all its sizes (not the
 * "original_image" WordPress keeps when it scales a big upload, since the site never shows it).
 *
 * Safety rules:
 * - A file is never overwritten before its copy exists in the backup folder.
 * - A file's backup is written only once: it is always the true original.
 * - New files are written to a temporary file and swapped in with a rename (atomic).
 *
 * Stored format (unchanged since 1.0 so existing data keeps working, also after a rollback):
 * the per-attachment record in META is an array with the keys
 *   archivos => [ file name => [ antes, despues, jpg_png, webp, webp_ajeno, respaldo ] ],
 *   fecha, ts, calidad, motor
 * meaning files => [ bytes before, bytes served now, JPG/PNG bytes, WebP file name,
 * WebP made by another plugin, original in the backup folder ], date, timestamp, quality, engine.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Optimizer {

	const META          = '_beyondopt';               // Per-file details (see the format above).
	const META_STATUS   = '_beyondopt_estado';        // One of the STATUS_* values.
	const META_BEFORE   = '_beyondopt_antes';         // Original bytes (sum of all files).
	const META_AFTER    = '_beyondopt_despues';       // Bytes served now (the WebP when there is one).
	const META_ORIG     = '_beyondopt_meta_original'; // WordPress metadata before optimizing.
	const META_ERROR    = '_beyondopt_error';
	const META_MODIFIED = '_beyondopt_modificado';    // 1 when the JPG/PNG was replaced (the original is in the backup).

	// Stored status values.
	const STATUS_OPTIMIZED = 'optimizada';
	const STATUS_UNCHANGED = 'sin_cambios';
	const STATUS_ERROR     = 'error';

	public static $mimes = array( 'image/jpeg', 'image/png' );

	/** True while the plugin itself saves metadata (so it is not mistaken for an edit). */
	private static $saving = false;

	public static function init() {
		if ( BeyondOpt_Settings::get( 'auto_upload' ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate' ), 99, 2 );
		}
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_update_metadata' ), 99, 2 );
		add_action( 'beyondopt_optimize_one', array( __CLASS__, 'cron_one' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Hooks                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * On upload (or thumbnail regeneration): optimize with the freshly created metadata.
	 */
	public static function on_generate( $metadata, $attachment_id ) {
		if ( ! in_array( get_post_mime_type( $attachment_id ), self::$mimes, true ) ) {
			return $metadata;
		}
		$result = self::optimize( $attachment_id, $metadata, false );
		return isset( $result['metadata'] ) && is_array( $result['metadata'] ) ? $result['metadata'] : $metadata;
	}

	/**
	 * Image edited in WordPress (crop, rotate) or replaced by another plugin: the main file has a
	 * new name or is newer than the optimization. It is marked as pending and optimized again in
	 * a minute (WP-Cron), without slowing down the save.
	 */
	public static function on_update_metadata( $data, $attachment_id ) {
		if ( self::$saving || ! is_array( $data ) || empty( $data['file'] ) || ! in_array( get_post_mime_type( $attachment_id ), self::$mimes, true ) ) {
			return $data;
		}
		if ( '' === get_post_meta( $attachment_id, self::META_STATUS, true ) ) {
			return $data; // Not optimized yet: it stays pending anyway.
		}
		$record = get_post_meta( $attachment_id, self::META, true );
		$main   = wp_basename( $data['file'] );
		$stale  = ! is_array( $record ) || ! isset( $record['archivos'][ $main ] );
		if ( ! $stale && ! empty( $record['ts'] ) ) {
			$up    = wp_get_upload_dir();
			$path  = trailingslashit( $up['basedir'] ) . $data['file'];
			$stale = file_exists( $path ) && filemtime( $path ) > (int) $record['ts'];
		}
		if ( ! $stale ) {
			return $data;
		}
		// The edited version becomes the reference for restoring.
		update_post_meta( $attachment_id, self::META_ORIG, $data );
		delete_post_meta( $attachment_id, self::META_STATUS );
		delete_post_meta( $attachment_id, self::META_ERROR );
		if ( BeyondOpt_Settings::get( 'auto_upload' ) && ! wp_next_scheduled( 'beyondopt_optimize_one', array( (int) $attachment_id ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'beyondopt_optimize_one', array( (int) $attachment_id ) );
		}
		return $data;
	}

	public static function cron_one( $attachment_id ) {
		if ( '' === get_post_meta( (int) $attachment_id, self::META_STATUS, true ) ) {
			self::optimize( (int) $attachment_id );
		}
	}

	/**
	 * When an attachment is deleted: delete its WebP files and its backup copies.
	 */
	public static function on_delete( $attachment_id ) {
		$record = get_post_meta( $attachment_id, self::META, true );
		$file   = get_attached_file( $attachment_id );
		if ( ! is_array( $record ) || empty( $record['archivos'] ) || ! $file ) {
			return;
		}
		$dir = dirname( $file );
		foreach ( $record['archivos'] as $name => $entry ) {
			if ( ! self::safe_name( $name ) || ( ! empty( $entry['webp'] ) && ! self::safe_name( $entry['webp'] ) ) ) {
				continue;
			}
			if ( ! empty( $entry['webp'] ) && file_exists( $dir . '/' . $entry['webp'] ) ) {
				@unlink( $dir . '/' . $entry['webp'] ); // The attachment is gone: its WebP (ours or not) is useless.
			}
			$backup = self::backup_path( $dir . '/' . $name );
			if ( $backup && file_exists( $backup ) ) {
				@unlink( $backup );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Optimize                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Optimizes one attachment.
	 *
	 * @param int        $id       Attachment ID.
	 * @param array|null $metadata Metadata (when called from the upload filter).
	 * @param bool       $persist  Save the WordPress metadata (false inside the filter).
	 * @return array ok, status, message, before, after, metadata.
	 */
	public static function optimize( $id, $metadata = null, $persist = true ) {
		$id   = (int) $id;
		$lock = 'beyondopt_lock_' . $id;

		if ( get_transient( $lock ) ) {
			return array( 'ok' => false, 'status' => 'busy', 'message' => __( 'Already being processed.', 'beyond-optimization' ) );
		}
		set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

		$result = self::do_optimize( $id, $metadata, $persist );

		delete_transient( $lock );
		return $result;
	}

	private static function do_optimize( $id, $metadata, $persist ) {
		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, self::$mimes, true ) ) {
			return array( 'ok' => false, 'status' => 'skipped', 'message' => __( 'Not a JPG or PNG.', 'beyond-optimization' ) );
		}

		$file = get_attached_file( $id );
		if ( ! $file || ! file_exists( $file ) ) {
			return self::fail( $id, __( 'The file does not exist on the server.', 'beyond-optimization' ) );
		}
		if ( ! self::backup_path( $file ) ) {
			return self::fail( $id, __( 'The file is not inside the uploads folder.', 'beyond-optimization' ) );
		}

		$lib = BeyondOpt_Engine::library();
		if ( '' === $lib ) {
			return self::fail( $id, __( 'The server has neither Imagick nor GD.', 'beyond-optimization' ) );
		}

		if ( null === $metadata ) {
			$metadata = wp_get_attachment_metadata( $id );
		}
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		// Original metadata, saved once, to be able to restore.
		if ( '' === get_post_meta( $id, self::META_ORIG, true ) ) {
			update_post_meta( $id, self::META_ORIG, $metadata );
		}

		wp_raise_memory_limit( 'image' );

		$settings = BeyondOpt_Settings::get();
		$opt      = array(
			'quality'           => (int) $settings['quality'],
			'max_size'          => (int) $settings['max_size'],
			'compress_original' => (int) $settings['compress_original'],
			'webp'              => (int) $settings['webp'] && BeyondOpt_Engine::supports_webp(),
			'png_lossless'      => (int) $settings['png_lossless'],
		);

		$record = get_post_meta( $id, self::META, true );
		if ( ! is_array( $record ) || ! isset( $record['archivos'] ) ) {
			$record = array( 'archivos' => array() );
		}

		$dir   = dirname( $file );
		$files = array( '__main__' => wp_basename( $file ) );
		if ( ! empty( $metadata['original_image'] ) && ! self::safe_name( $metadata['original_image'] ) ) {
			unset( $metadata['original_image'] );
		}
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size => $data ) {
				if ( ! empty( $data['file'] ) && ( empty( $data['mime-type'] ) || $data['mime-type'] === $mime ) ) {
					$files[ $size ] = $data['file'];
				}
			}
		}

		$changed = false;
		$errors  = array();
		$done    = array();

		// Source for the WebP files: the largest image available (the original if WordPress scaled it).
		$full       = ( ! empty( $metadata['original_image'] ) && file_exists( $dir . '/' . $metadata['original_image'] ) ) ? $dir . '/' . $metadata['original_image'] : $file;
		$registered = function_exists( 'wp_get_registered_image_subsizes' ) ? wp_get_registered_image_subsizes() : array();

		foreach ( $files as $key => $name ) {
			if ( ! self::safe_name( $name ) ) {
				continue; // A name with a path in the metadata: not touched.
			}
			if ( isset( $done[ $name ] ) ) {
				$res = $done[ $name ];
			} else {
				$path = $dir . '/' . $name;
				if ( ! file_exists( $path ) ) {
					continue;
				}
				$prev     = isset( $record['archivos'][ $name ] ) ? $record['archivos'][ $name ] : null;
				$file_opt = $opt;
				if ( empty( $opt['compress_original'] ) ) {
					if ( '__main__' === $key && $full !== $file && ! empty( $metadata['width'] ) ) {
						$file_opt['from'] = array( 'file' => $full, 'w' => $metadata['width'], 'h' => $metadata['height'], 'crop' => false );
					} elseif ( '__main__' !== $key && isset( $registered[ $key ] ) && ! empty( $metadata['sizes'][ $key ]['width'] ) ) {
						$file_opt['from'] = array(
							'file' => $full,
							'w'    => $metadata['sizes'][ $key ]['width'],
							'h'    => $metadata['sizes'][ $key ]['height'],
							'crop' => $registered[ $key ]['crop'],
						);
					}
				}
				$res           = self::process_file( $path, $mime, $file_opt, $prev );
				$done[ $name ] = $res;

				if ( ! $res['ok'] ) {
					$errors[] = $name . ': ' . $res['error'];
					continue;
				}
				$record['archivos'][ $name ] = $res['entry'];
				if ( $res['changed'] ) {
					$changed = true;
				}
			}

			if ( empty( $res['ok'] ) ) {
				continue;
			}

			// Dimensions and file size in the WordPress metadata.
			if ( '__main__' === $key ) {
				if ( $res['resized'] ) {
					$metadata['width']  = $res['width'];
					$metadata['height'] = $res['height'];
				}
				if ( $res['src_written'] ) {
					$metadata['filesize'] = $res['src_bytes'];
				}
			} elseif ( isset( $metadata['sizes'][ $key ] ) ) {
				if ( $res['resized'] ) {
					$metadata['sizes'][ $key ]['width']  = $res['width'];
					$metadata['sizes'][ $key ]['height'] = $res['height'];
				}
				if ( $res['src_written'] ) {
					$metadata['sizes'][ $key ]['filesize'] = $res['src_bytes'];
				}
			}
		}

		BeyondOpt_Engine::flush();

		if ( empty( $record['archivos'] ) && $errors ) {
			return self::fail( $id, implode( ' | ', $errors ) );
		}

		// Sizes and status: only the current files count (after an edit, entries for the previous
		// files remain so their WebP can be deleted and their backups restored).
		$current  = array_flip( $files );
		$before   = 0;
		$after    = 0;
		$has_work = false;
		foreach ( $record['archivos'] as $name => $entry ) {
			if ( ! isset( $current[ $name ] ) ) {
				continue;
			}
			$before += (int) $entry['antes'];
			$after  += (int) $entry['despues'];
			if ( ! empty( $entry['respaldo'] ) || ! empty( $entry['webp'] ) ) {
				$has_work = true;
			}
		}

		$record['fecha']   = current_time( 'mysql' );
		$record['ts']      = time();
		$record['calidad'] = $opt['quality'];
		$record['motor']   = $lib;
		$status            = ( $changed || $has_work ) ? self::STATUS_OPTIMIZED : self::STATUS_UNCHANGED;

		$modified = false;
		foreach ( $record['archivos'] as $entry ) {
			if ( ! empty( $entry['respaldo'] ) ) {
				$modified = true;
			}
		}

		update_post_meta( $id, self::META, $record );
		update_post_meta( $id, self::META_STATUS, $status );
		if ( $modified ) {
			update_post_meta( $id, self::META_MODIFIED, 1 );
		}
		update_post_meta( $id, self::META_BEFORE, $before );
		update_post_meta( $id, self::META_AFTER, $after );
		if ( $errors ) {
			update_post_meta( $id, self::META_ERROR, implode( ' | ', $errors ) );
		} else {
			delete_post_meta( $id, self::META_ERROR );
		}

		if ( $persist ) {
			self::$saving = true;
			wp_update_attachment_metadata( $id, $metadata );
			self::$saving = false;
		}

		return array(
			'ok'       => true,
			'status'   => $status,
			'message'  => $errors ? implode( ' | ', $errors ) : '',
			'before'   => $before,
			'after'    => $after,
			'metadata' => $metadata,
		);
	}

	/**
	 * Processes one file: backup, atomic replacement and WebP.
	 */
	private static function process_file( $path, $mime, $opt, $prev ) {
		$backup     = self::backup_path( $path );
		$had_backup = $backup && file_exists( $backup );
		$original   = $prev && isset( $prev['antes'] ) ? (int) $prev['antes'] : ( $had_backup ? filesize( $backup ) : filesize( $path ) );

		$res = BeyondOpt_Engine::process( $path, $mime, $opt );
		if ( ! $res['ok'] ) {
			BeyondOpt_Engine::cleanup( $res );
			return array( 'ok' => false, 'error' => $res['error'] );
		}

		$changed     = false;
		$src_written = (bool) $res['src_tmp'];

		// 1) Replace the JPG/PNG (only with "compress the original" on), once the backup exists.
		if ( $res['src_tmp'] ) {
			if ( ! self::make_backup( $path ) ) {
				BeyondOpt_Engine::cleanup( $res );
				return array( 'ok' => false, 'error' => __( 'The backup could not be saved; the file was not touched.', 'beyond-optimization' ) );
			}
			if ( ! @rename( $res['src_tmp'], $path ) ) {
				BeyondOpt_Engine::cleanup( $res );
				return array( 'ok' => false, 'error' => __( 'The file could not be replaced.', 'beyond-optimization' ) );
			}
			$changed = true;
		}

		// 2) The WebP next to it.
		$webp_name = $prev && ! empty( $prev['webp'] ) ? $prev['webp'] : '';
		$foreign   = $prev && ! empty( $prev['webp_ajeno'] );
		if ( $res['webp_tmp'] ) {
			$target = self::webp_target( $path, $webp_name );
			clearstatcache();
			$existing_ok = file_exists( $target ) && filemtime( $target ) >= filemtime( $path ) && filesize( $target ) > 100;
			if ( $existing_ok && filesize( $target ) <= filesize( $res['webp_tmp'] ) ) {
				// A current, lighter WebP already exists (another plugin's or from an earlier run): keep it.
				@unlink( $res['webp_tmp'] );
				if ( ! $webp_name ) {
					$foreign = true; // Not created by this plugin: restoring will not delete it.
				}
				$webp_name = wp_basename( $target );
			} elseif ( @rename( $res['webp_tmp'], $target ) ) {
				$webp_name = wp_basename( $target );
				$foreign   = false;
				$changed   = true;
			} else {
				@unlink( $res['webp_tmp'] );
			}
		} elseif ( $webp_name && $res['src_tmp'] && ! $foreign ) {
			// The JPG/PNG changed and the WebP is no longer worth it: delete the old one so it is not served stale.
			@unlink( dirname( $path ) . '/' . $webp_name );
			$webp_name = '';
		}

		clearstatcache();
		$src_bytes = filesize( $path );

		// No WebP of our own (it was not lighter): if another plugin already made a current one with the
		// long name (photo.png.webp) that weighs less, record it as foreign. The site already serves it.
		if ( ! $webp_name ) {
			$long = $path . '.webp';
			if ( file_exists( $long ) && filemtime( $long ) >= filemtime( $path ) && filesize( $long ) > 100 && filesize( $long ) < $src_bytes ) {
				$webp_name = wp_basename( $long );
				$foreign   = true;
			}
		}

		$webp_bytes = ( $webp_name && file_exists( dirname( $path ) . '/' . $webp_name ) ) ? filesize( dirname( $path ) . '/' . $webp_name ) : 0;
		if ( ! $webp_bytes ) {
			$webp_name = '';
		}

		// WordPress metadata only changes when the JPG/PNG changed; a resized WebP does not touch it.
		$size = ( $res['resized'] && $src_written ) ? array( $res['width'], $res['height'] ) : null;

		return array(
			'ok'          => true,
			'changed'     => $changed,
			'resized'     => (bool) $size,
			'src_written' => $src_written,
			'width'       => $res['width'],
			'height'      => $res['height'],
			'src_bytes'   => $src_bytes,
			'entry'       => array(
				'antes'      => $original,
				'despues'    => $webp_bytes ? $webp_bytes : $src_bytes,
				'jpg_png'    => $src_bytes,
				'webp'       => $webp_name,
				'webp_ajeno' => $foreign ? 1 : 0,
				'respaldo'   => $backup && file_exists( $backup ) ? 1 : 0,
			),
		);
	}

	/**
	 * WebP name: "photo.webp" next to "photo.jpg".
	 * If a foreign "photo.webp" already exists, or another image shares the name with a different
	 * extension (photo.jpg and photo.png), "photo.jpg.webp" is used so one does not overwrite the other.
	 * The rewriter looks for "photo.jpg.webp" first and then "photo.webp".
	 */
	public static function webp_target( $path, $current_name = '' ) {
		$dir = dirname( $path );
		if ( $current_name && self::safe_name( $current_name ) ) {
			return $dir . '/' . $current_name;
		}

		$info  = pathinfo( $path );
		$short = $dir . '/' . $info['filename'] . '.webp';
		$long  = $path . '.webp';

		if ( file_exists( $long ) ) {
			return $long; // An old one from another plugin uses that name: ours replaces it.
		}

		$siblings = 0;
		foreach ( array( 'jpg', 'jpeg', 'png', 'JPG', 'JPEG', 'PNG' ) as $ext ) {
			if ( $ext !== $info['extension'] && file_exists( $dir . '/' . $info['filename'] . '.' . $ext ) ) {
				$siblings++;
			}
		}

		if ( $siblings || file_exists( $short ) ) {
			return $long;
		}
		return $short;
	}

	/* ------------------------------------------------------------------ */
	/* Restore                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Puts the attachment back as it was: originals back in place, WebP deleted, original metadata.
	 *
	 * @return array ok, message.
	 */
	public static function restore( $id ) {
		$id     = (int) $id;
		$record = get_post_meta( $id, self::META, true );
		$file   = get_attached_file( $id );
		$errors = array();

		if ( is_array( $record ) && ! empty( $record['archivos'] ) && $file ) {
			$dir = dirname( $file );
			foreach ( $record['archivos'] as $name => $entry ) {
				if ( ! self::safe_name( $name ) || ( ! empty( $entry['webp'] ) && ! self::safe_name( $entry['webp'] ) ) ) {
					continue;
				}
				$path   = $dir . '/' . $name;
				$backup = self::backup_path( $path );
				if ( $backup && file_exists( $backup ) ) {
					if ( ! @rename( $backup, $path ) ) {
						if ( @copy( $backup, $path ) ) {
							@unlink( $backup );
						} else {
							$errors[] = $name;
							continue;
						}
					}
				}
				if ( ! empty( $entry['webp'] ) && empty( $entry['webp_ajeno'] ) && file_exists( $dir . '/' . $entry['webp'] ) ) {
					@unlink( $dir . '/' . $entry['webp'] );
				}
			}
		}

		if ( $errors ) {
			/* translators: %s: comma-separated file names. */
			$message = sprintf( __( 'Could not restore: %s', 'beyond-optimization' ), implode( ', ', $errors ) );
			update_post_meta( $id, self::META_ERROR, $message );
			return array( 'ok' => false, 'message' => $message );
		}

		// Metadata is only put back if the plugin changed a JPG/PNG ("compress the original" mode);
		// otherwise it never touched it and it is left as is (for example after an edit).
		$orig = get_post_meta( $id, self::META_ORIG, true );
		if ( is_array( $orig ) && $orig && get_post_meta( $id, self::META_MODIFIED, true ) ) {
			self::$saving = true;
			wp_update_attachment_metadata( $id, $orig );
			self::$saving = false;
		}

		foreach ( array( self::META, self::META_STATUS, self::META_BEFORE, self::META_AFTER, self::META_ORIG, self::META_ERROR, self::META_MODIFIED ) as $key ) {
			delete_post_meta( $id, $key );
		}

		return array( 'ok' => true, 'message' => '' );
	}

	/**
	 * A file name with no path or odd characters (the ones in the metadata always are).
	 */
	public static function safe_name( $name ) {
		return is_string( $name ) && '' !== $name && wp_basename( $name ) === $name && false === strpos( $name, '..' ) && false === strpos( $name, "\0" ) && false === strpos( $name, '\\' );
	}

	/* ------------------------------------------------------------------ */
	/* Backup                                                              */
	/* ------------------------------------------------------------------ */

	public static function backup_root() {
		$up = wp_get_upload_dir();
		return trailingslashit( $up['basedir'] ) . BEYONDOPT_BACKUP_DIRNAME;
	}

	/**
	 * Backup path: uploads/beyond-optimization-originales/<same relative path>.
	 * Returns '' when the file is not inside uploads.
	 */
	public static function backup_path( $path ) {
		$up   = wp_get_upload_dir();
		$base = trailingslashit( wp_normalize_path( $up['basedir'] ) );
		$path = wp_normalize_path( $path );
		if ( 0 !== strpos( $path, $base ) ) {
			return '';
		}
		$rel = substr( $path, strlen( $base ) );
		if ( 0 === strpos( $rel, BEYONDOPT_BACKUP_DIRNAME . '/' ) ) {
			return '';
		}
		return $base . BEYONDOPT_BACKUP_DIRNAME . '/' . $rel;
	}

	private static function make_backup( $path ) {
		$backup = self::backup_path( $path );
		if ( ! $backup ) {
			return false;
		}
		if ( file_exists( $backup ) ) {
			return true; // The true original is already there: never overwritten.
		}
		self::protect_backup_root();
		if ( ! wp_mkdir_p( dirname( $backup ) ) ) {
			return false;
		}
		if ( ! @copy( $path, $backup ) ) {
			return false;
		}
		clearstatcache( true, $backup );
		return file_exists( $backup ) && filesize( $backup ) === filesize( $path );
	}

	/**
	 * The backup folder is not served over the web (Apache/LiteSpeed). On nginx the rule does not
	 * apply, but the file names are not published anywhere.
	 */
	public static function protect_backup_root() {
		$root = self::backup_root();
		if ( ! wp_mkdir_p( $root ) ) {
			return;
		}
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			@file_put_contents( $root . '/.htaccess', "# Beyond Optimization: original images, not served over the web.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $root . '/index.php' ) ) {
			@file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Queries                                                             */
	/* ------------------------------------------------------------------ */

	private static function fail( $id, $message ) {
		update_post_meta( $id, self::META_STATUS, self::STATUS_ERROR );
		update_post_meta( $id, self::META_ERROR, $message );
		return array( 'ok' => false, 'status' => self::STATUS_ERROR, 'message' => $message );
	}

	private static function mime_sql() {
		return "'" . implode( "','", array_map( 'esc_sql', self::$mimes ) ) . "'";
	}

	/**
	 * Pending IDs (no status yet), newest first.
	 */
	public static function pending_ids( $limit = 10, $exclude = array() ) {
		global $wpdb;
		$not = '';
		if ( $exclude ) {
			$not = ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $exclude ) ) . ')';
		}
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . self::mime_sql() . ")
					AND m.meta_id IS NULL{$not}
					ORDER BY p.ID DESC LIMIT %d",
					self::META_STATUS,
					$limit
				)
			)
		);
	}

	/**
	 * IDs with any status (to restore everything).
	 */
	public static function processed_ids( $limit = 10, $exclude = array() ) {
		global $wpdb;
		$not = '';
		if ( $exclude ) {
			$not = ' AND post_id NOT IN (' . implode( ',', array_map( 'intval', $exclude ) ) . ')';
		}
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s){$not} ORDER BY post_id DESC LIMIT %d",
					self::META_STATUS,
					self::META,
					$limit
				)
			)
		);
	}

	/**
	 * Marks the images that failed as pending again.
	 */
	public static function reset_errors() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", self::META_STATUS, self::STATUS_ERROR ) );
		foreach ( $ids as $id ) {
			delete_post_meta( (int) $id, self::META_STATUS );
		}
		return count( $ids );
	}

	/**
	 * Media library totals.
	 *
	 * @return array total, done, optimized, unchanged, errors, pending, before, after, saving_pct, percent.
	 */
	public static function stats() {
		global $wpdb;

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN (" . self::mime_sql() . ')' );

		$by_status = array( self::STATUS_OPTIMIZED => 0, self::STATUS_UNCHANGED => 0, self::STATUS_ERROR => 0 );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS status, COUNT(*) AS n FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment'
				WHERE m.meta_key = %s GROUP BY m.meta_value",
				self::META_STATUS
			)
		);
		foreach ( $rows as $row ) {
			$by_status[ $row->status ] = (int) $row->n;
		}

		$sum = function ( $key ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT SUM(CAST(m.meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} m
					INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment'
					WHERE m.meta_key = %s",
					$key
				)
			);
		};

		$before = $sum( self::META_BEFORE );
		$after  = $sum( self::META_AFTER );
		$done   = $by_status[ self::STATUS_OPTIMIZED ] + $by_status[ self::STATUS_UNCHANGED ];

		return array(
			'total'      => $total,
			'done'       => $done,
			'optimized'  => $by_status[ self::STATUS_OPTIMIZED ],
			'unchanged'  => $by_status[ self::STATUS_UNCHANGED ],
			'errors'     => $by_status[ self::STATUS_ERROR ],
			'pending'    => max( 0, $total - $done - $by_status[ self::STATUS_ERROR ] ),
			'before'     => $before,
			'after'      => $after,
			'saving_pct' => $before > 0 ? (int) round( ( 1 - $after / $before ) * 100 ) : 0,
			'percent'    => $total > 0 ? (int) floor( $done * 100 / $total ) : 0,
		);
	}

	/**
	 * How many images have their JPG/PNG replaced (their original is in the backup folder).
	 */
	public static function modified_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_MODIFIED ) );
	}

	/**
	 * Clears the known page caches, so the new HTML points to the WebP files.
	 */
	public static function purge_caches() {
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		do_action( 'breeze_clear_all_cache' );
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
		}
	}
}
