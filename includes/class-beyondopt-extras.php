<?php
/**
 * Images in uploads that are not in the media library: Slider Revolution (uploads/revslider),
 * sizes a theme generates on its own (Woodmart), Elementor thumbnails, etc. The HTML shows them
 * anyway, so they are worth a WebP too.
 *
 * Rules:
 * - Only the WebP is created next to the file. The JPG/PNG is never touched (nothing to back up).
 * - Files that already have a current WebP (from another plugin) are skipped: they are not
 *   recorded and restoring never touches them.
 * - Each file is recorded in the {prefix}beyondopt_extra table with its modification time: if it
 *   changes, it goes back to pending. Restoring deletes only the WebP files this plugin created.
 *
 * The table's column names (estado, antes, despues = status, bytes before, bytes after) and its
 * status values are kept from 1.x so existing rows stay valid.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Extras {

	const DB_VERSION  = '1';
	const DB_OPTION   = 'beyondopt_db';
	const SCAN_OPTION = 'beyondopt_extras_scanned'; // Time of the last complete scan.
	const SCAN_EVERY  = HOUR_IN_SECONDS;
	const MAX_FILES   = 80000; // Maximum files examined per scan.
	const MIN_BYTES   = 2048;  // Smaller files gain nothing from WebP.

	// Stored status values.
	const STATUS_PENDING   = 'pendiente';
	const STATUS_WEBP      = 'webp';
	const STATUS_UNCHANGED = 'sin_cambios';
	const STATUS_ERROR     = 'error';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'beyondopt_extra';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id char(40) NOT NULL,
			rel varchar(700) NOT NULL,
			mtime int(10) unsigned NOT NULL DEFAULT 0,
			estado varchar(12) NOT NULL DEFAULT 'pendiente',
			antes bigint(20) unsigned NOT NULL DEFAULT 0,
			despues bigint(20) unsigned NOT NULL DEFAULT 0,
			webp varchar(255) NOT NULL DEFAULT '',
			error varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY estado (estado)
			) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install();
		}
	}

	public static function enabled() {
		$s = BeyondOpt_Settings::get();
		return ! empty( $s['extras'] ) && ! empty( $s['webp'] ) && BeyondOpt_Engine::supports_webp();
	}

	/* ------------------------------------------------------------------ */
	/* Scan                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Upload folders that are never scanned: backups, caches, generated CSS and private files.
	 */
	private static function skipped( $rel_dir ) {
		$rel_dir = strtolower( $rel_dir );
		$first   = strtok( $rel_dir, '/' );
		if ( '' === $first || false === $first ) {
			return false;
		}
		if ( '.' === $first[0] || preg_match( '~^(' . preg_quote( BEYONDOPT_BACKUP_DIRNAME, '~' ) . '|cache|wpcf7_uploads|woocommerce_uploads|wc-logs|wpvivid.*|ai1wm-backups|updraft.*|backups?|backwpup.*|wp-staging.*|et-cache|siteground-optimizer-assets|gravity_forms|wpforms|shortpixelbackups|ewww|smush-webp|wp-file-manager.*|wflogs|imunify.*|bb-plugin|wp-defender)$~', $first ) ) {
			return true;
		}
		if ( 'sites' === $first && is_multisite() && is_main_site() ) {
			return true; // Files of the other sites in the network.
		}
		return (bool) preg_match( '~^elementor/(css|google-fonts|tmp|fonts)(/|$)~', $rel_dir );
	}

	/**
	 * Paths (relative to uploads) of every media library file: main file, sizes and scaled
	 * original. Those belong to the media library optimizer.
	 */
	private static function library_set() {
		global $wpdb;
		$set  = array();
		$last = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, f.meta_value AS file, m.meta_value AS meta FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
					LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
					WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png') AND p.ID > %d
					ORDER BY p.ID ASC LIMIT 500",
					$last
				)
			);
			foreach ( $rows as $row ) {
				$last         = (int) $row->ID;
				$file         = ltrim( (string) $row->file, '/' );
				$set[ $file ] = true;
				$dir          = dirname( $file );
				$dir          = ( '.' === $dir ) ? '' : $dir . '/';
				$meta         = maybe_unserialize( $row->meta );
				if ( ! is_array( $meta ) ) {
					continue;
				}
				if ( ! empty( $meta['original_image'] ) ) {
					$set[ $dir . $meta['original_image'] ] = true;
				}
				if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $size ) {
						if ( ! empty( $size['file'] ) ) {
							$set[ $dir . $size['file'] ] = true;
						}
					}
				}
			}
		} while ( count( $rows ) === 500 );
		return $set;
	}

	/**
	 * Does it have a current WebP (long or short name) newer than the file?
	 */
	private static function has_valid_webp( $path ) {
		$time = filemtime( $path );
		$info = pathinfo( $path );
		foreach ( array( $path . '.webp', $info['dirname'] . '/' . $info['filename'] . '.webp' ) as $candidate ) {
			if ( file_exists( $candidate ) && filemtime( $candidate ) >= $time && filesize( $candidate ) > 100 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Walks uploads and records new or modified JPG/PNG files as pending.
	 * At most once an hour, unless $force.
	 *
	 * @return int New or changed files.
	 */
	public static function scan( $force = false, $max_seconds = 20 ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return 0;
		}
		$last = (int) get_option( self::SCAN_OPTION, 0 );
		if ( ! $force && time() - $last < self::SCAN_EVERY ) {
			return 0;
		}

		$up   = wp_get_upload_dir();
		$base = untrailingslashit( wp_normalize_path( $up['basedir'] ) );
		if ( ! is_dir( $base ) ) {
			return 0;
		}

		$library = self::library_set();
		$table   = self::table();
		$known   = array();
		foreach ( $wpdb->get_results( "SELECT id, mtime, estado FROM {$table}" ) as $row ) { // phpcs:ignore WordPress.DB
			$known[ $row->id ] = array( (int) $row->mtime, $row->estado );
		}

		$start    = microtime( true );
		$seen     = array();
		$new_rows = array();
		$changed  = array();
		$examined = 0;
		$complete = true;

		try {
			$dirs   = new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO );
			$filter = new RecursiveCallbackFilterIterator(
				$dirs,
				function ( $current ) use ( $base ) {
					if ( $current->isLink() ) {
						return false; // Symbolic links are not followed.
					}
					if ( $current->isDir() ) {
						$rel = ltrim( substr( wp_normalize_path( $current->getPathname() ), strlen( $base ) ), '/' );
						return ! self::skipped( $rel );
					}
					return (bool) preg_match( '~\.(jpe?g|png)$~i', $current->getFilename() );
				}
			);
			$it = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY );

			foreach ( $it as $file ) {
				if ( ++$examined > self::MAX_FILES || microtime( true ) - $start > $max_seconds ) {
					$complete = false;
					break;
				}
				$path = wp_normalize_path( $file->getPathname() );
				$rel  = ltrim( substr( $path, strlen( $base ) ), '/' );
				if ( '' === dirname( $rel ) || '.' === dirname( $rel ) || isset( $library[ $rel ] ) || false !== strpos( $rel, "\0" ) || strlen( $rel ) > 700 ) {
					continue; // Loose files in the uploads root are left alone: they usually belong to plugins.
				}
				$size = $file->getSize();
				if ( $size < self::MIN_BYTES ) {
					continue;
				}
				$id          = sha1( $rel );
				$time        = (int) $file->getMTime();
				$seen[ $id ] = true;

				if ( isset( $known[ $id ] ) ) {
					if ( $known[ $id ][0] !== $time && self::STATUS_PENDING !== $known[ $id ][1] ) {
						$changed[] = array( $id, $time );
					}
					continue;
				}
				if ( self::has_valid_webp( $path ) ) {
					continue; // Already has another plugin's WebP: not recorded or touched.
				}
				$new_rows[] = $wpdb->prepare( '(%s, %s, %d, %s)', $id, $rel, $time, self::STATUS_PENDING );
				if ( count( $new_rows ) >= 200 ) {
					$wpdb->query( "INSERT IGNORE INTO {$table} (id, rel, mtime, estado) VALUES " . implode( ',', $new_rows ) ); // phpcs:ignore WordPress.DB
					$new_rows = array();
				}
			}
		} catch ( Exception $e ) {
			$complete = false;
		}

		if ( $new_rows ) {
			$wpdb->query( "INSERT IGNORE INTO {$table} (id, rel, mtime, estado) VALUES " . implode( ',', $new_rows ) ); // phpcs:ignore WordPress.DB
		}
		foreach ( $changed as $c ) {
			$wpdb->update( $table, array( 'mtime' => $c[1], 'estado' => self::STATUS_PENDING, 'error' => '' ), array( 'id' => $c[0] ) );
		}

		// Files that no longer exist (or moved into the media library): delete our WebP and the row.
		if ( $complete ) {
			foreach ( $known as $id => $info ) {
				if ( ! isset( $seen[ $id ] ) ) {
					$row = $wpdb->get_row( $wpdb->prepare( "SELECT rel, webp FROM {$table} WHERE id = %s", $id ) ); // phpcs:ignore WordPress.DB
					if ( $row ) {
						$path = self::path( $row->rel );
						if ( $path && ! file_exists( $path ) && $row->webp && BeyondOpt_Optimizer::safe_name( $row->webp ) ) {
							@unlink( dirname( $path ) . '/' . $row->webp );
						}
						if ( ! $path || ! file_exists( $path ) || isset( $library[ $row->rel ] ) ) {
							$wpdb->delete( $table, array( 'id' => $id ) );
						}
					}
				}
			}
			update_option( self::SCAN_OPTION, time(), false );
		}

		return count( $new_rows ) + count( $changed );
	}

	/**
	 * Safe absolute path of a file in the table, or '' when it is not valid.
	 */
	private static function path( $rel ) {
		if ( ! is_string( $rel ) || '' === $rel || false !== strpos( $rel, '..' ) || false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '\\' ) ) {
			return '';
		}
		$up   = wp_get_upload_dir();
		$base = untrailingslashit( wp_normalize_path( $up['basedir'] ) );
		return $base . '/' . ltrim( $rel, '/' );
	}

	/* ------------------------------------------------------------------ */
	/* Process and restore                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Processes the next pending file.
	 *
	 * @return array|null null when none is left; otherwise ok, rel, message.
	 */
	public static function process_next() {
		global $wpdb;
		if ( ! self::enabled() ) {
			return null;
		}
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, rel FROM {$table} WHERE estado = %s ORDER BY id LIMIT 1", self::STATUS_PENDING ) ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return null;
		}
		$fail = function ( $message ) use ( $wpdb, $table, $row ) {
			$wpdb->update( $table, array( 'estado' => self::STATUS_ERROR, 'error' => substr( $message, 0, 250 ) ), array( 'id' => $row->id ) );
			return array( 'ok' => false, 'rel' => $row->rel, 'message' => $message );
		};

		$path = self::path( $row->rel );
		if ( ! $path || ! file_exists( $path ) ) {
			$wpdb->delete( $table, array( 'id' => $row->id ) );
			return array( 'ok' => true, 'rel' => $row->rel, 'message' => '' );
		}
		$real = realpath( $path );
		$up   = wp_get_upload_dir();
		$base = realpath( $up['basedir'] );
		if ( ! $real || ! $base || 0 !== strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $base ) ) ) ) {
			return $fail( __( 'Outside the uploads folder.', 'beyond-optimization' ) );
		}

		$info = @getimagesize( $path );
		$mime = is_array( $info ) && isset( $info['mime'] ) ? $info['mime'] : '';
		if ( ! in_array( $mime, BeyondOpt_Optimizer::$mimes, true ) ) {
			return $fail( __( 'Not a valid JPG or PNG.', 'beyond-optimization' ) );
		}

		$s   = BeyondOpt_Settings::get();
		$opt = array(
			'quality'           => (int) $s['quality'],
			'max_size'          => (int) $s['max_size'],
			'compress_original' => 0, // A file outside the media library is never replaced.
			'webp'              => 1,
			'png_lossless'      => (int) $s['png_lossless'],
		);
		wp_raise_memory_limit( 'image' );
		$res = BeyondOpt_Engine::process( $path, $mime, $opt );
		BeyondOpt_Engine::flush();
		if ( ! $res['ok'] ) {
			BeyondOpt_Engine::cleanup( $res );
			return $fail( $res['error'] );
		}
		if ( $res['src_tmp'] ) {
			@unlink( $res['src_tmp'] ); // Just in case: the original is never touched.
		}

		clearstatcache();
		$bytes = filesize( $path );
		$webp  = '';
		$after = $bytes;
		if ( $res['webp_tmp'] ) {
			$target = BeyondOpt_Optimizer::webp_target( $path );
			if ( @rename( $res['webp_tmp'], $target ) ) {
				$webp = wp_basename( $target );
				clearstatcache();
				$after = filesize( $target );
			} else {
				@unlink( $res['webp_tmp'] );
			}
		}

		$wpdb->update(
			$table,
			array(
				'estado'  => $webp ? self::STATUS_WEBP : self::STATUS_UNCHANGED,
				'mtime'   => (int) filemtime( $path ),
				'antes'   => $bytes,
				'despues' => $after,
				'webp'    => $webp,
				'error'   => '',
			),
			array( 'id' => $row->id )
		);
		return array( 'ok' => true, 'rel' => $row->rel, 'message' => '' );
	}

	/**
	 * Deletes our WebP files for up to $limit files, and their rows.
	 *
	 * @return int Rows processed (0 = nothing left).
	 */
	public static function restore_batch( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		if ( ! self::table_exists() ) {
			return 0;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, rel, webp FROM {$table} WHERE webp <> '' LIMIT %d", $limit ) ); // phpcs:ignore WordPress.DB
		if ( ! $rows ) {
			$n = (int) $wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB
			delete_option( self::SCAN_OPTION );
			return $n;
		}
		foreach ( $rows as $row ) {
			$path = self::path( $row->rel );
			if ( $path && BeyondOpt_Optimizer::safe_name( $row->webp ) ) {
				$webp = dirname( $path ) . '/' . $row->webp;
				if ( file_exists( $webp ) ) {
					@unlink( $webp );
				}
			}
			$wpdb->delete( $table, array( 'id' => $row->id ) );
		}
		return count( $rows );
	}

	public static function reset_errors() {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET estado = %s, error = '' WHERE estado = %s", self::STATUS_PENDING, self::STATUS_ERROR ) ); // phpcs:ignore WordPress.DB
	}

	public static function table_exists() {
		global $wpdb;
		static $exists = null;
		if ( null === $exists ) {
			$exists = ( self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) ) );
		}
		return $exists;
	}

	/**
	 * Totals: total, done (webp + unchanged), webp, unchanged, errors, pending, before, after.
	 */
	public static function stats() {
		global $wpdb;
		$out = array( 'total' => 0, 'done' => 0, 'webp' => 0, 'unchanged' => 0, 'errors' => 0, 'pending' => 0, 'before' => 0, 'after' => 0 );
		if ( ! self::table_exists() ) {
			return $out;
		}
		$rows = $wpdb->get_results( 'SELECT estado AS status, COUNT(*) AS n, SUM(antes) AS a, SUM(despues) AS d FROM ' . self::table() . ' GROUP BY estado' ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $row ) {
			$n             = (int) $row->n;
			$out['total'] += $n;
			if ( self::STATUS_WEBP === $row->status || self::STATUS_UNCHANGED === $row->status ) {
				$out['done']   += $n;
				$out['before'] += (int) $row->a;
				$out['after']  += (int) $row->d;
				$out[ self::STATUS_WEBP === $row->status ? 'webp' : 'unchanged' ] = $n;
			} elseif ( self::STATUS_ERROR === $row->status ) {
				$out['errors'] = $n;
			} elseif ( self::STATUS_PENDING === $row->status ) {
				$out['pending'] = $n;
			}
		}
		return $out;
	}
}
