<?php
/**
 * Bootstrap: translations, component start-up, activation, deactivation and upgrades.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Plugin {

	const TEXT_DOMAIN    = 'beyond-optimization';
	const VERSION_OPTION = 'beyondopt_version';

	/** @var BeyondOpt_Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		BeyondOpt_Credit::init();
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	/**
	 * Loads translations. The plugin ships a single Spanish translation (es_ES), which is
	 * also used for any other Spanish locale (es_CL, es_MX, es_AR...) without a file of its own.
	 */
	public function load_textdomain() {
		$locale = determine_locale();
		$dir    = BEYONDOPT_DIR . 'languages/';

		if ( 0 === strpos( $locale, 'es_' ) && ! file_exists( $dir . self::TEXT_DOMAIN . '-' . $locale . '.mo' ) ) {
			load_textdomain( self::TEXT_DOMAIN, $dir . self::TEXT_DOMAIN . '-es_ES.mo' );
			return;
		}
		load_plugin_textdomain( self::TEXT_DOMAIN, false, dirname( plugin_basename( BEYONDOPT_FILE ) ) . '/languages' );
	}

	public function boot() {
		self::maybe_upgrade();

		BeyondOpt_Optimizer::init();
		BeyondOpt_Batch::init();
		BeyondOpt_Rewriter::init();
		BeyondOpt_Htaccess::init();
		BeyondOpt_Cache::init();
		BeyondOpt_Cleanup::init();

		if ( is_admin() ) {
			BeyondOpt_Admin::init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once BEYONDOPT_DIR . 'includes/class-beyondopt-cli.php';
			WP_CLI::add_command( 'beyond-optimization', 'BeyondOpt_CLI' );
		}
	}

	public static function activate() {
		BeyondOpt_Extras::install();
		BeyondOpt_Htaccess::on_activate();
		BeyondOpt_Cache::on_activate();
		BeyondOpt_Batch::schedule_daily();
		update_option( self::VERSION_OPTION, BEYONDOPT_VERSION, true );
	}

	public static function deactivate() {
		BeyondOpt_Batch::on_deactivate();
		BeyondOpt_Htaccess::on_deactivate();
		BeyondOpt_Cache::on_deactivate();
	}

	/**
	 * Runs once after an update that did not go through activation (e.g. replacing the files
	 * or `wp plugin install --force`).
	 */
	public static function maybe_upgrade() {
		$installed = (string) get_option( self::VERSION_OPTION, '' );
		if ( BEYONDOPT_VERSION === $installed ) {
			return;
		}

		BeyondOpt_Extras::maybe_install();

		if ( '' === $installed || version_compare( $installed, '2.0.0', '<' ) ) {
			self::migrate_from_1x();
		}

		update_option( self::VERSION_OPTION, BEYONDOPT_VERSION, true );
	}

	/**
	 * 1.x used Spanish names for its working options and its daily cron hook. Stored image data
	 * (post meta, the extras table and the backup folder) is not renamed: it stays readable by
	 * both versions.
	 */
	private static function migrate_from_1x() {
		if ( get_option( 'beyondopt_segundo_plano' ) ) {
			update_option( BeyondOpt_Batch::FLAG, time(), false );
		}
		$scanned = get_option( 'beyondopt_extras_escaneo' );
		if ( $scanned ) {
			update_option( BeyondOpt_Extras::SCAN_OPTION, (int) $scanned, false );
		}
		delete_option( 'beyondopt_segundo_plano' );
		delete_option( 'beyondopt_candado' );
		delete_option( 'beyondopt_extras_escaneo' );

		wp_clear_scheduled_hook( 'beyondopt_diario' );
		BeyondOpt_Batch::schedule_daily();

		// The browser cache block in the root .htaccess changes its marker name.
		BeyondOpt_Cache::migrate_legacy_marker();
	}
}
