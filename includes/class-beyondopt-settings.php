<?php
/**
 * Plugin settings: defaults, reading and sanitizing.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Settings {

	/**
	 * Defaults. The PageSpeed extras ship turned off: they are worth testing site by site.
	 */
	public static function defaults() {
		return array(
			'quality'           => 75,   // JPG and WebP quality. With the WebP generated from the original image,
			                             // 75 is lighter and closer to the source than 80 from the resized copy.
			'max_size'          => 1920, // Longest side in px (0 = no limit). Aspect ratio is kept.
			'auto_upload'       => 1,    // Optimize on upload.
			'compress_original' => 0,    // Also compress and resize the JPG/PNG (the original goes to the backup folder).
			                             // Off by default: originals stay untouched and deactivating restores the site as it was.
			'webp'              => 1,    // Create the .webp next to the image.
			'png_lossless'      => 0,    // Lossless PNG to WebP (heavier; for logos with fine edges).
			'serve_webp'        => 1,    // Rewrite the HTML so it points to the .webp.
			'htaccess'          => 1,    // .htaccess fallback for backgrounds inside CSS files.
			'add_dimensions'    => 0,    // Add width/height to images that lack them (CLS).
			'lcp'               => 0,    // First large image without lazy and with fetchpriority="high" (LCP).
			'lazy'              => 1,    // Native lazy loading (loading="lazy") below the fold, no JavaScript.
			'lazy_skip'         => 3,    // First content images that load right away (the header never gets lazy).
			'lazy_bg'           => 1,    // Lazy backgrounds (Elementor sections and inline backgrounds), with a tiny script.
			'lazy_bg_skip'      => 2,    // First sections with a background that load right away.
			'extras'            => 1,    // Also images outside the media library (Slider Revolution, themes).
			'exclude'           => '',   // One per line: part of a URL, file name or class. Kept as JPG/PNG and without lazy.
			'cache_static'      => 1,    // One-year Cache-Control for CSS, JS, images and fonts (root .htaccess, self-tested).
			'css_async'         => 0,    // Load the listed stylesheets without blocking (media="print" + onload).
			'css_async_list'    => 'font-awesome', // One per line: part of the stylesheet URL or id.
			'yt_facade'         => 0,    // YouTube iframes show a thumbnail; the player loads on click.
			'maps_facade'       => 0,    // Google Maps iframes show a placeholder; the map loads on click.
			'font_swap'         => 0,    // font-display: swap for Google Fonts and inline @font-face, plus preconnect.
			'no_emoji'          => 0,    // Remove the WordPress emoji script and styles (browsers draw emoji natively).
			'no_embeds'         => 0,    // Remove the oEmbed discovery links and wp-embed script from the front end.
			'no_jquery_migrate' => 0,    // Load jQuery without jQuery Migrate on the front end (old themes may need it).
			'no_dashicons'      => 0,    // Do not load Dashicons for visitors who are not logged in.
		);
	}

	/**
	 * Settings in effect, filled in with the defaults. Features that LiteSpeed Cache or WP Rocket
	 * already handle on this site are reported as off (see BeyondOpt_Overlap).
	 */
	public static function get( $key = null ) {
		$settings = self::get_saved();
		foreach ( BeyondOpt_Overlap::handled() as $handled => $plugin ) {
			if ( isset( $settings[ $handled ] ) ) {
				$settings[ $handled ] = 0;
			}
		}

		if ( null === $key ) {
			return $settings;
		}

		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Settings as saved, filled in with the defaults, without the overlap check. For the admin form.
	 */
	public static function get_saved() {
		$saved = get_option( BEYONDOPT_OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * Cleans what comes from the settings form.
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$clean    = array();

		$clean['quality']  = min( 100, max( 40, absint( isset( $input['quality'] ) ? $input['quality'] : $defaults['quality'] ) ) );
		$max               = absint( isset( $input['max_size'] ) ? $input['max_size'] : 0 );
		$clean['max_size'] = ( $max > 0 && $max < 320 ) ? 320 : $max;

		$clean['lazy_skip']    = min( 20, absint( isset( $input['lazy_skip'] ) ? $input['lazy_skip'] : $defaults['lazy_skip'] ) );
		$clean['lazy_bg_skip'] = min( 20, absint( isset( $input['lazy_bg_skip'] ) ? $input['lazy_bg_skip'] : $defaults['lazy_bg_skip'] ) );

		foreach ( array( 'auto_upload', 'compress_original', 'webp', 'png_lossless', 'serve_webp', 'htaccess', 'add_dimensions', 'lcp', 'lazy', 'lazy_bg', 'extras', 'cache_static', 'css_async', 'yt_facade', 'maps_facade', 'font_swap', 'no_emoji', 'no_embeds', 'no_jquery_migrate', 'no_dashicons' ) as $flag ) {
			$clean[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}

		// Lists: plain text, one per line, no quotes or tags (they are searched inside the HTML).
		$clean['exclude']        = self::clean_lines( isset( $input['exclude'] ) ? $input['exclude'] : '' );
		$clean['css_async_list'] = self::clean_lines( isset( $input['css_async_list'] ) ? $input['css_async_list'] : '' );

		return $clean;
	}

	private static function clean_lines( $raw ) {
		$keep = array();
		foreach ( preg_split( '~\R~', (string) $raw ) as $line ) {
			$line = trim( str_replace( array( '"', "'", '<', '>' ), '', sanitize_text_field( $line ) ) );
			if ( strlen( $line ) >= 3 && strlen( $line ) <= 200 ) {
				$keep[ $line ] = true;
			}
			if ( count( $keep ) >= 50 ) {
				break;
			}
		}
		return implode( "\n", array_keys( $keep ) );
	}

	/**
	 * A list setting as an array (exclusions by default).
	 */
	public static function exclusions( $key = 'exclude' ) {
		$raw = (string) self::get( $key );
		return '' === $raw ? array() : array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ), 'strlen' ) );
	}

	public static function save( $input ) {
		$clean = self::sanitize( $input );
		update_option( BEYONDOPT_OPTION, $clean, true );
		return $clean;
	}
}
