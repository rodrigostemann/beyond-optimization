<?php
/**
 * Long browser caching for static files (CSS, JS, images, fonts).
 *
 * Why: many hosts (LiteSpeed, cPanel) send their own Cache-Control with a short max-age that
 * overrides the Expires header set by caching plugins. It is common to see a caching plugin ask
 * for one year while the server answers with a 15-day max-age, which PageSpeed flags under
 * "Use efficient cache lifetimes". This rule sets Cache-Control to one year.
 *
 * Safe for CSS and JS because WordPress and plugins request them with ?ver= or new file names
 * when they change. Images replaced under the same name (rare: WordPress appends -1, -2) may look
 * outdated to returning visitors.
 *
 * It goes in the root .htaccess, in its own block. Since that file affects the whole site, the
 * home page is tested right after writing: if it answers with a 500 error, the block removes itself.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Cache {

	// Must not start with "Beyond Optimization": insert_with_markers() matches the marker as a
	// substring, and that is the marker of the uploads/.htaccess block.
	const MARKER        = 'Browser cache (Beyond Optimization)';
	const LEGACY_MARKER = 'Cache de Beyond Optimization'; // 1.x name of the same block.
	const TEST_OPTION   = 'beyondopt_cache_test';
	const MAX_AGE       = 31536000; // One year.

	public static function init() {
		add_action( 'update_option_' . BEYONDOPT_OPTION, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . BEYONDOPT_OPTION, array( __CLASS__, 'sync' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_sync' ) );
	}

	public static function on_activate() {
		self::migrate_legacy_marker();
		self::sync();
	}

	public static function on_deactivate() {
		self::write( array() );
		delete_option( self::TEST_OPTION );
	}

	public static function file() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . '.htaccess';
	}

	private static function wanted() {
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}
		return (bool) BeyondOpt_Settings::get( 'cache_static' ) && BeyondOpt_Htaccess::server_supported();
	}

	public static function rules() {
		return array(
			'# One-year browser cache for static files. The host may send a short max-age that',
			'# overrides the Expires header of other plugins: this Cache-Control replaces it.',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(?i:css|js|mjs|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|eot|mp4|webm)$">',
			'Header set Cache-Control "public, max-age=' . self::MAX_AGE . '"',
			'</FilesMatch>',
			'</IfModule>',
		);
	}

	/**
	 * Renames the 1.x block in place (same position, same rules). The earlier self-test result
	 * stays valid, so no new test request is made. An empty 1.x block (its rules were removed
	 * after a failed test) is simply deleted: the rules are never written back untested.
	 */
	public static function migrate_legacy_marker() {
		$file = self::file();
		if ( ! file_exists( $file ) || ! is_writable( $file ) ) {
			return;
		}
		$content = (string) @file_get_contents( $file );
		$body    = BeyondOpt_Htaccess::block_body( $content, self::LEGACY_MARKER );
		if ( null === $body ) {
			return;
		}
		if ( false === strpos( $body, 'Header set Cache-Control' ) || BeyondOpt_Htaccess::block_body( $content, self::MARKER ) !== null ) {
			BeyondOpt_Htaccess::remove_block( $file, self::LEGACY_MARKER );
			return;
		}
		$content = str_replace(
			array( '# BEGIN ' . self::LEGACY_MARKER, '# END ' . self::LEGACY_MARKER ),
			array( '# BEGIN ' . self::MARKER, '# END ' . self::MARKER ),
			$content
		);
		if ( false === @file_put_contents( $file, $content, LOCK_EX ) ) {
			return;
		}
		// Refresh the block body (English comments); the rules themselves are identical.
		self::write( self::wanted() ? self::rules() : array() );
	}

	/**
	 * Updates without reactivating the plugin: writes the rule once if it is missing. It is not
	 * written again after a failed test (that is only retried by saving the settings).
	 */
	public static function maybe_sync() {
		$want   = self::wanted();
		$active = self::is_active();
		if ( $want && ! $active && ! get_option( self::TEST_OPTION ) ) {
			self::sync();
		} elseif ( ! $want && $active ) {
			self::write( array() );
			delete_option( self::TEST_OPTION );
		}
	}

	public static function sync() {
		if ( self::wanted() ) {
			if ( self::write( self::rules() ) ) {
				self::self_test();
			} else {
				BeyondOpt_Htaccess::save_test( self::TEST_OPTION, 'no_permission' );
			}
		} else {
			self::write( array() );
			delete_option( self::TEST_OPTION );
		}
	}

	private static function write( $lines ) {
		$file = self::file();
		if ( ! $lines ) {
			return BeyondOpt_Htaccess::remove_block( $file, self::MARKER );
		}
		if ( ! file_exists( $file ) || ! is_writable( $file ) ) {
			return false; // No root .htaccess means WordPress does not use Apache rewrites there: none is created.
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return insert_with_markers( $file, self::MARKER, $lines );
	}

	public static function is_active() {
		return BeyondOpt_Htaccess::has_block( self::file(), self::MARKER );
	}

	/**
	 * Two requests to the site itself: the home page (on a 500 the rule is removed) and a CSS file
	 * of the plugin (to see whether the server applies the header).
	 *
	 * @return string ok | no_effect | failed | untested
	 */
	public static function self_test() {
		$args = array(
			'timeout'             => 15,
			'redirection'         => 2,
			'sslverify'           => false,
			'limit_response_size' => 4096,
			'headers'             => array( 'Cache-Control' => 'no-cache' ),
		);

		$home = wp_remote_get( add_query_arg( 'beyondopt-off', '1', home_url( '/' ) ), $args );
		if ( is_wp_error( $home ) ) {
			return BeyondOpt_Htaccess::save_test( self::TEST_OPTION, 'untested', $home->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $home );
		if ( $code >= 500 ) {
			self::write( array() );
			/* translators: %d: HTTP status code. */
			return BeyondOpt_Htaccess::save_test( self::TEST_OPTION, 'failed', sprintf( __( 'Home page HTTP %d: the rule was removed.', 'beyond-optimization' ), $code ) );
		}

		$css    = wp_remote_head( BEYONDOPT_URL . 'assets/css/admin.css?ver=' . time(), $args );
		$header = is_wp_error( $css ) ? '' : wp_remote_retrieve_header( $css, 'cache-control' );
		$header = is_array( $header ) ? implode( ', ', $header ) : (string) $header;
		$status = ( false !== strpos( $header, 'max-age=' . self::MAX_AGE ) ) ? 'ok' : 'no_effect';
		return BeyondOpt_Htaccess::save_test( self::TEST_OPTION, $status, 'Cache-Control: ' . ( '' === $header ? '(none)' : $header ) );
	}
}
