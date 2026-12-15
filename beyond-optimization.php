<?php
/**
 * Plugin Name:       Beyond Optimization
 * Plugin URI:        https://www.beyondagency.cl
 * Description:       Image optimization for PageSpeed without external services: WebP next to every JPG/PNG (media library, sliders and theme images), served without JavaScript, native lazy loading, LCP hints, lightweight YouTube and Google Maps embeds, font and WordPress clean-up, and long browser caching. Originals are never touched by default. Built at Beyond Agency.
 * Version:           2.3.3
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Rodrigo Stemann
 * Author URI:        https://www.beyondagency.cl
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       beyond-optimization
 * Domain Path:       /languages
 *
 * Post meta keys, the extras table and the backup folder keep the names used since 1.0, so
 * existing installations keep their optimization records and can still restore originals.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BEYONDOPT_VERSION', '2.3.3' );
define( 'BEYONDOPT_FILE', __FILE__ );
define( 'BEYONDOPT_DIR', plugin_dir_path( __FILE__ ) );
define( 'BEYONDOPT_URL', plugin_dir_url( __FILE__ ) );
define( 'BEYONDOPT_OPTION', 'beyondopt_settings' );
define( 'BEYONDOPT_BACKUP_DIRNAME', 'beyond-optimization-originales' );

require_once BEYONDOPT_DIR . 'includes/class-beyondopt-settings.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-overlap.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-engine.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-optimizer.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-extras.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-batch.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-rewriter.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-htaccess.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-cache.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-cleanup.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-conflicts.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-admin.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-credit.php';
require_once BEYONDOPT_DIR . 'includes/class-beyondopt-plugin.php';

register_activation_hook( __FILE__, array( 'BeyondOpt_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BeyondOpt_Plugin', 'deactivate' ) );

BeyondOpt_Plugin::instance();
