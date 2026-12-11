<?php
/**
 * On plugin deletion: removes the settings, the uploads/.htaccess rule and the root cache block.
 *
 * It also drops the table of images outside the media library (their WebP files stay on disk).
 * It does NOT delete the backed-up originals, the WebP files or each image's records: if the
 * plugin is deleted without restoring, the originals remain in uploads/beyond-optimization-originales/
 * and can be restored after reinstalling. To undo everything: "Restore the originals of all
 * images" (or the deactivation dialog) first, then delete the plugin.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$beyondopt_options = array(
	'beyondopt_settings',
	'beyondopt_version',
	'beyondopt_htaccess_test',
	'beyondopt_cache_test',
	'beyondopt_db',
	'beyondopt_extras_scanned',
	'beyondopt_background',
	'beyondopt_lock',
	// 1.x names.
	'beyondopt_extras_escaneo',
	'beyondopt_segundo_plano',
	'beyondopt_candado',
);
foreach ( $beyondopt_options as $beyondopt_option ) {
	delete_option( $beyondopt_option );
}

foreach ( array( 'beyondopt_tick', 'beyondopt_daily', 'beyondopt_diario', 'beyondopt_optimize_one' ) as $beyondopt_hook ) {
	wp_clear_scheduled_hook( $beyondopt_hook );
}

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'beyondopt_extra' ); // phpcs:ignore WordPress.DB

require_once ABSPATH . 'wp-admin/includes/file.php';

/*
 * Removes the plugin's blocks, markers included, from an .htaccess file. Deletes the file when
 * nothing else is left in it and $delete_if_empty is set (uploads/.htaccess).
 */
$beyondopt_strip = function ( $file, $markers, $delete_if_empty ) {
	if ( ! file_exists( $file ) || ! is_writable( $file ) ) {
		return;
	}
	$content = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$clean   = $content;
	foreach ( $markers as $marker ) {
		$quoted = preg_quote( $marker, '~' );
		$clean  = (string) preg_replace( '~^# BEGIN ' . $quoted . '[ \t]*$.*?^# END ' . $quoted . '[ \t]*(?:\r?\n|\z)~ms', '', $clean );
	}
	if ( $delete_if_empty && '' === trim( $clean ) ) {
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	} elseif ( $clean !== $content ) {
		file_put_contents( $file, $clean, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
};

$beyondopt_up = wp_get_upload_dir();
$beyondopt_strip( trailingslashit( $beyondopt_up['basedir'] ) . '.htaccess', array( 'Beyond Optimization' ), true );

// Cache block in the root .htaccess (deactivation normally removed it already).
$beyondopt_strip( trailingslashit( get_home_path() ) . '.htaccess', array( 'Browser cache (Beyond Optimization)', 'Cache de Beyond Optimization' ), false );
