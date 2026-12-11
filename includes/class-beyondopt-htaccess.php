<?php
/**
 * .htaccess fallback, only inside uploads.
 *
 * The HTML rewriter covers almost everything. What it cannot see are backgrounds inside CSS
 * files (e.g. uploads/elementor/css/post-123.css). For those, a rule in uploads/.htaccess serves
 * the .webp at the same URL when the browser accepts it and the file exists.
 *
 * It is written to uploads/.htaccess (never the root one): if anything goes wrong, only images
 * are affected, never the whole site. After writing, ONE request to an optimized image tests
 * it; if it answers with a server error, the rule removes itself.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Htaccess {

	const MARKER      = 'Beyond Optimization';
	const TEST_OPTION = 'beyondopt_htaccess_test';

	public static function init() {
		add_action( 'update_option_' . BEYONDOPT_OPTION, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . BEYONDOPT_OPTION, array( __CLASS__, 'sync' ) );
	}

	public static function on_activate() {
		BeyondOpt_Optimizer::protect_backup_root();
		self::sync();
	}

	public static function on_deactivate() {
		self::write( array() );
		delete_option( self::TEST_OPTION );
	}

	public static function file() {
		$up = wp_get_upload_dir();
		return trailingslashit( $up['basedir'] ) . '.htaccess';
	}

	/**
	 * Does the server read .htaccess files? (Apache or LiteSpeed.)
	 */
	public static function server_supported() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( '' === $software || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			// From WP-CLI the server is unknown: if WordPress already uses .htaccess, assume it is read.
			return file_exists( ABSPATH . '.htaccess' );
		}
		return ( false !== strpos( $software, 'apache' ) || false !== strpos( $software, 'litespeed' ) );
	}

	public static function rules() {
		return array(
			'# Serves the .webp at the same URL when the browser accepts it and the file exists.',
			'# Fallback for backgrounds inside CSS files; the HTML already points straight to the .webp.',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_FILENAME} -f',
			'RewriteCond %{REQUEST_FILENAME}.webp -f',
			'RewriteRule ^(.+)\.(jpe?g|png)$ $1.$2.webp [NC,T=image/webp,L]',
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_FILENAME} -f',
			'RewriteCond %{REQUEST_FILENAME} ^(.+)\.(jpe?g|png)$ [NC]',
			'RewriteCond %1.webp -f',
			'RewriteRule ^(.+)\.(jpe?g|png)$ $1.webp [NC,T=image/webp,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(?i:jpe?g|png)$">',
			'Header append Vary Accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'</IfModule>',
		);
	}

	/**
	 * Writes or removes the rules according to the settings.
	 */
	public static function sync() {
		$s    = BeyondOpt_Settings::get();
		$want = ! empty( $s['htaccess'] ) && ! empty( $s['webp'] ) && self::server_supported();
		self::write( $want ? self::rules() : array() );
		if ( $want ) {
			self::self_test();
		} else {
			delete_option( self::TEST_OPTION );
		}
	}

	private static function write( $lines ) {
		$file = self::file();
		if ( ! $lines ) {
			$ok = self::remove_block( $file, self::MARKER );
			// If the file is left empty (it only existed for us), delete it.
			if ( $ok && file_exists( $file ) && '' === trim( (string) @file_get_contents( $file ) ) ) {
				@unlink( $file );
			}
			return $ok;
		}
		if ( ( file_exists( $file ) && ! is_writable( $file ) ) || ( ! file_exists( $file ) && ! is_writable( dirname( $file ) ) ) ) {
			return false;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return insert_with_markers( $file, self::MARKER, $lines );
	}

	public static function is_active() {
		return self::has_block( self::file(), self::MARKER );
	}

	/**
	 * Whether the file holds a block with this marker that has at least one rule in it.
	 */
	public static function has_block( $file, $marker ) {
		$body = file_exists( $file ) ? self::block_body( (string) @file_get_contents( $file ), $marker ) : null;
		return null !== $body && (bool) preg_match( '~^[ \t]*[^#\s]~m', $body );
	}

	/**
	 * Lines between "# BEGIN marker" and "# END marker", or null when there is no such block.
	 */
	public static function block_body( $content, $marker ) {
		$quoted = preg_quote( $marker, '~' );
		return preg_match( '~^# BEGIN ' . $quoted . '[ \t]*\r?\n(.*?)^# END ' . $quoted . '[ \t]*$~ms', $content, $m ) ? $m[1] : null;
	}

	/**
	 * Removes a block, markers included. insert_with_markers() with no lines keeps an empty
	 * "# BEGIN / # END" pair, which would still look like an active rule.
	 *
	 * @return bool True when the block is gone (or was never there).
	 */
	public static function remove_block( $file, $marker ) {
		if ( ! file_exists( $file ) || null === self::block_body( (string) @file_get_contents( $file ), $marker ) ) {
			return true;
		}
		if ( ! is_writable( $file ) ) {
			return false;
		}
		$quoted  = preg_quote( $marker, '~' );
		$content = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$clean   = preg_replace( '~^# BEGIN ' . $quoted . '\s*$.*?^# END ' . $quoted . '[ \t]*(?:\r?\n|\z)~ms', '', $content );
		if ( null === $clean || $clean === $content ) {
			return false;
		}
		return false !== file_put_contents( $file, $clean, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Result of the last self-test, or null when there is none.
	 *
	 * @return array|null status (ok | no_effect | failed | untested), detail, time.
	 */
	public static function test_result() {
		return self::normalize_test( get_option( self::TEST_OPTION ) );
	}

	/**
	 * Reads a stored self-test result. 1.x stored it with Spanish keys and values.
	 *
	 * @param mixed $raw Stored option value.
	 * @return array|null
	 */
	public static function normalize_test( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$legacy = array(
			'sin_efecto'  => 'no_effect',
			'fallo'       => 'failed',
			'sin_prueba'  => 'untested',
			'sin_permiso' => 'no_permission',
		);
		$status = isset( $raw['status'] ) ? $raw['status'] : ( isset( $raw['estado'] ) ? $raw['estado'] : '' );
		if ( isset( $legacy[ $status ] ) ) {
			$status = $legacy[ $status ];
		}
		if ( '' === $status ) {
			return null;
		}
		return array(
			'status' => (string) $status,
			'detail' => isset( $raw['detail'] ) ? (string) $raw['detail'] : ( isset( $raw['detalle'] ) ? (string) $raw['detalle'] : '' ),
			'time'   => isset( $raw['time'] ) ? (int) $raw['time'] : ( isset( $raw['fecha'] ) ? (int) $raw['fecha'] : 0 ),
		);
	}

	public static function save_test( $option, $status, $detail = '' ) {
		update_option( $option, array( 'status' => $status, 'time' => time(), 'detail' => $detail ), false );
		return $status;
	}

	/**
	 * A single request to an image that already has a WebP. If it fails, the rule is removed.
	 *
	 * @return string ok | no_effect | untested | failed
	 */
	public static function self_test() {
		$sample = self::sample_image();
		// Only the site itself is ever requested.
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$to  = strtolower( (string) wp_parse_url( (string) $sample, PHP_URL_HOST ) );
		if ( $sample && preg_replace( '~^www\.~', '', $to ) !== preg_replace( '~^www\.~', '', $own ) ) {
			$sample = '';
		}
		if ( ! $sample ) {
			return self::save_test( self::TEST_OPTION, 'untested' );
		}

		$response = wp_remote_get(
			$sample,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'sslverify'           => false,
				'headers'             => array( 'Accept' => 'image/avif,image/webp,image/*,*/*;q=0.8' ),
				'limit_response_size' => 2048,
			)
		);

		if ( is_wp_error( $response ) ) {
			// The site cannot call itself: it cannot be tested, so the rule stays.
			return self::save_test( self::TEST_OPTION, 'untested', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );

		if ( $code >= 500 ) {
			self::write( array() );
			/* translators: %d: HTTP status code. */
			return self::save_test( self::TEST_OPTION, 'failed', sprintf( __( 'HTTP %d: the rule was removed.', 'beyond-optimization' ), $code ) );
		}

		$status = ( 200 === $code && false !== stripos( $type, 'webp' ) ) ? 'ok' : 'no_effect';
		return self::save_test( self::TEST_OPTION, $status, 'HTTP ' . $code . ' ' . $type );
	}

	private static function sample_image() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY post_id DESC LIMIT 20", BeyondOpt_Optimizer::META_STATUS, BeyondOpt_Optimizer::STATUS_OPTIMIZED ) );
		foreach ( $ids as $id ) {
			$record = get_post_meta( (int) $id, BeyondOpt_Optimizer::META, true );
			$file   = get_attached_file( (int) $id );
			if ( ! is_array( $record ) || empty( $record['archivos'] ) || ! $file ) {
				continue;
			}
			$main = wp_basename( $file );
			if ( ! empty( $record['archivos'][ $main ]['webp'] ) && file_exists( dirname( $file ) . '/' . $record['archivos'][ $main ]['webp'] ) ) {
				return wp_get_attachment_url( (int) $id );
			}
		}
		return '';
	}
}
