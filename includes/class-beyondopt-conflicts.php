<?php
/**
 * Detects other plugins that optimize images or serve WebP, to avoid duplicate work.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Conflicts {

	/**
	 * Plugins that do the same job. When active, they should be deactivated.
	 */
	private static function known() {
		return array(
			'ewww-image-optimizer/ewww-image-optimizer.php'             => 'EWWW Image Optimizer',
			'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php' => 'EWWW Image Optimizer Cloud',
			'wp-smushit/wp-smush.php'                                   => 'Smush',
			'wp-smush-pro/wp-smush.php'                                 => 'Smush Pro',
			'shortpixel-image-optimiser/wp-shortpixel.php'              => 'ShortPixel',
			'imagify/imagify.php'                                       => 'Imagify',
			'optimole-wp/optimole-wp.php'                               => 'Optimole',
			'webp-express/webp-express.php'                             => 'WebP Express',
			'webp-converter-for-media/webp-converter-for-media.php'     => 'Converter for Media',
			'webp-uploads/load.php'                                     => 'Modern Image Formats',
			'tiny-compress-images/tiny-compress-images.php'             => 'TinyPNG',
			'robin-image-optimizer/robin-image-optimizer.php'           => 'Robin Image Optimizer',
			'resmushit-image-optimizer/resmushit.php'                   => 'reSmush.it',
		);
	}

	/**
	 * List of notices: [ 'level' => 'error'|'warning', 'text' => '...' ].
	 */
	public static function detect() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$notes = array();

		foreach ( self::known() as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$notes[] = array(
					'level' => 'error',
					/* translators: %s: plugin name. */
					'text'  => sprintf( __( '%s is active and also optimizes images. Deactivate it so images are not compressed twice or served as different WebP files.', 'beyond-optimization' ), $name ),
				);
			}
		}

		// LiteSpeed Cache: only a problem when its image optimization or WebP features are on.
		if ( is_plugin_active( 'litespeed-cache/litespeed-cache.php' ) ) {
			$checks = array(
				'litespeed.conf.img_optm-auto'      => __( 'automatic image optimization', 'beyond-optimization' ),
				'litespeed.conf.img_optm-webp'      => __( 'WebP creation', 'beyond-optimization' ),
				'litespeed.conf.media-webp_replace' => __( 'WebP replacement', 'beyond-optimization' ),
			);
			$on = array();
			foreach ( $checks as $option => $label ) {
				$value = get_option( $option );
				if ( ! empty( $value ) && '0' !== (string) $value ) {
					$on[] = $label;
				}
			}
			if ( $on ) {
				$notes[] = array(
					'level' => 'error',
					/* translators: %s: comma-separated list of LiteSpeed Cache features. */
					'text'  => sprintf( __( 'LiteSpeed Cache has %s turned on. Turn it off in LiteSpeed Cache → Image Optimization.', 'beyond-optimization' ), implode( ', ', $on ) ),
				);
			}
		}

		// Another lazy loader: keep only one. JavaScript lazy loading delays the main image.
		if ( BeyondOpt_Settings::get( 'lazy' ) ) {
			$lazy = array();
			if ( is_plugin_active( 'litespeed-cache/litespeed-cache.php' ) && get_option( 'litespeed.conf.media-lazy' ) ) {
				$lazy[] = __( 'LiteSpeed Cache (Media optimization → Lazy load images)', 'beyond-optimization' );
			}
			if ( is_plugin_active( 'ewww-image-optimizer/ewww-image-optimizer.php' ) && get_option( 'ewww_image_optimizer_lazy_load' ) ) {
				$lazy[] = 'EWWW (Lazy Load)';
			}
			$rocket = get_option( 'wp_rocket_settings' );
			if ( is_plugin_active( 'wp-rocket/wp-rocket.php' ) && is_array( $rocket ) && ! empty( $rocket['lazyload'] ) ) {
				$lazy[] = __( 'WP Rocket (LazyLoad for images)', 'beyond-optimization' );
			}
			foreach ( array( 'rocket-lazy-load/rocket-lazy-load.php' => 'Lazy Load by WP Rocket', 'a3-lazy-load/a3-lazy-load.php' => 'a3 Lazy Load', 'lazy-load/lazy-load.php' => 'Lazy Load' ) as $file => $name ) {
				if ( is_plugin_active( $file ) ) {
					$lazy[] = $name;
				}
			}
			if ( BeyondOpt_Settings::get( 'lazy_bg' ) ) {
				if ( is_array( $rocket ) && ! empty( $rocket['lazyload_css_bg_img'] ) && is_plugin_active( 'wp-rocket/wp-rocket.php' ) ) {
					$lazy[] = __( 'WP Rocket (LazyLoad for CSS background images)', 'beyond-optimization' );
				}
				if ( 'active' === get_option( 'elementor_experiment-e_lazyload' ) ) {
					$lazy[] = __( 'Elementor (Lazy Load Background Images, in Elementor → Settings → Features)', 'beyond-optimization' );
				}
			}
			$woodmart = get_option( 'xts-woodmart-options' );
			if ( is_array( $woodmart ) && ! empty( $woodmart['lazy_loading'] ) ) {
				$lazy[] = __( 'Woodmart (Theme settings → Performance → Lazy loading)', 'beyond-optimization' );
			}
			if ( $lazy ) {
				$notes[] = array(
					'level' => 'warning',
					/* translators: %s: comma-separated list of lazy loading features. */
					'text'  => sprintf( __( 'Another lazy loader is active: %s. Keep only one. Recommended: turn the other one off and use this plugin\'s, which needs no JavaScript and does not delay the main image.', 'beyond-optimization' ), implode( ', ', $lazy ) ),
				);
			}
		}

		// Cloudflare: the .htaccess fallback relies on "Vary: Accept", which Cloudflare ignores.
		if ( isset( $_SERVER['HTTP_CF_RAY'] ) && BeyondOpt_Settings::get( 'htaccess' ) ) {
			$notes[] = array(
				'level' => 'warning',
				'text'  => __( 'The site runs behind Cloudflare. Turn off ".htaccess fallback" in Settings: Cloudflare may cache the wrong version of an image. Serving through the HTML keeps working.', 'beyond-optimization' ),
			);
		}

		if ( ! BeyondOpt_Engine::supports_webp() ) {
			$notes[] = array(
				'level' => 'error',
				'text'  => __( 'This server cannot create WebP files (no WebP support in Imagick or GD). Images will be compressed and resized, but without WebP. Ask your host to enable it.', 'beyond-optimization' ),
			);
		}

		if ( BeyondOpt_Settings::get( 'htaccess' ) && ! BeyondOpt_Htaccess::server_supported() ) {
			$notes[] = array(
				'level' => 'warning',
				'text'  => __( 'The server is neither Apache nor LiteSpeed, so it does not read .htaccess files. The HTML is still rewritten; only backgrounds inside CSS files stay as JPG/PNG.', 'beyond-optimization' ),
			);
		}

		return $notes;
	}
}
