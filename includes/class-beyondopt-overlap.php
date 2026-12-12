<?php
/**
 * Features that LiteSpeed Cache or WP Rocket already handle on this site.
 *
 * When one of those plugins is active and has the equivalent setting turned on, this plugin
 * steps aside: its own version of the feature is not applied (BeyondOpt_Settings::get()
 * reports it as off) and the admin card shows which plugin is doing it. The saved value is
 * kept, so turning the feature off in the other plugin brings this one back without touching
 * anything here.
 *
 * Only features that do the same job are mapped. Lightweight Google Maps, the jQuery Migrate,
 * Dashicons and embed clean-up, and the WebP generation have no equivalent in either plugin
 * (LiteSpeed's own image optimization is reported separately, see BeyondOpt_Conflicts).
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Overlap {

	/** @var array|null Cached result for the current request. */
	private static $handled = null;

	/**
	 * Map of this plugin's setting → the other plugin's option(s). Any of them turned on counts.
	 */
	private static function map() {
		return array(
			'litespeed' => array(
				'name'    => 'LiteSpeed Cache',
				'options' => array(
					'lazy'           => array( 'media-lazy' ),
					'add_dimensions' => array( 'media-add_missing_sizes' ),
					'font_swap'      => array( 'optm-css_font_display' ),
					'no_emoji'       => array( 'optm-emoji_rm' ),
					'css_async'      => array( 'optm-css_async' ),
					'cache_static'   => array( 'cache-browser' ),
				),
			),
			'rocket'    => array(
				'name'    => 'WP Rocket',
				'options' => array(
					'lazy'           => array( 'lazyload' ),
					'lazy_bg'        => array( 'lazyload_css_bg_img' ),
					'add_dimensions' => array( 'image_dimensions' ),
					'yt_facade'      => array( 'lazyload_youtube' ),
					'font_swap'      => array( 'minify_google_fonts', 'host_fonts_locally' ),
					'no_emoji'       => array( 'emoji' ),
					'css_async'      => array( 'async_css' ),
				),
			),
		);
	}

	/**
	 * Settings handled elsewhere: [ setting key => plugin name ].
	 */
	public static function handled() {
		if ( null !== self::$handled ) {
			return self::$handled;
		}
		$handled = array();
		$map     = self::map();

		if ( defined( 'LSCWP_V' ) ) {
			foreach ( $map['litespeed']['options'] as $key => $options ) {
				foreach ( $options as $option ) {
					if ( self::on( get_option( 'litespeed.conf.' . $option ) ) ) {
						$handled[ $key ] = $map['litespeed']['name'];
						break;
					}
				}
			}
		}

		if ( defined( 'WP_ROCKET_VERSION' ) ) {
			$rocket = get_option( 'wp_rocket_settings' );
			if ( is_array( $rocket ) ) {
				foreach ( $map['rocket']['options'] as $key => $options ) {
					if ( isset( $handled[ $key ] ) ) {
						continue;
					}
					foreach ( $options as $option ) {
						if ( isset( $rocket[ $option ] ) && self::on( $rocket[ $option ] ) ) {
							$handled[ $key ] = $map['rocket']['name'];
							break;
						}
					}
				}
			}
		}

		/**
		 * Filters the features this plugin leaves to another plugin.
		 *
		 * @param array $handled [ setting key => plugin name ].
		 */
		self::$handled = (array) apply_filters( 'beyondopt_handled_elsewhere', $handled );
		return self::$handled;
	}

	/**
	 * Forget the cached result (after another plugin's settings change in the same request).
	 */
	public static function reset() {
		self::$handled = null;
	}

	private static function on( $value ) {
		return ! empty( $value ) && '0' !== (string) $value;
	}
}
