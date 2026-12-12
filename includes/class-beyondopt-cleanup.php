<?php
/**
 * Front-end clean-up: assets WordPress loads on every page that most sites never use.
 *
 * Each switch is off by default and only affects the public site; the admin and the
 * Customizer keep everything.
 *
 * - Emoji: the detection script and its styles (~15 KB). Every current browser draws emoji
 *   on its own.
 * - Embeds: the oEmbed discovery links and the wp-embed script. Embedding YouTube or other
 *   sites in your pages keeps working; other sites embedding your posts as cards does not.
 * - jQuery Migrate: a compatibility layer for code written before jQuery 3. Old themes and
 *   plugins may still need it, so check the site after turning it off.
 * - Dashicons: the admin icon font, which WordPress also loads for visitors when the admin
 *   bar is not shown. It is only dequeued: if a theme stylesheet depends on it, it still loads.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Cleanup {

	public static function init() {
		$s = BeyondOpt_Settings::get();

		if ( ! empty( $s['no_emoji'] ) ) {
			self::emoji();
		}
		if ( ! empty( $s['no_embeds'] ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue_embed' ), 100 );
			add_action( 'wp_footer', array( __CLASS__, 'dequeue_embed' ), 1 );
		}
		if ( ! empty( $s['no_jquery_migrate'] ) ) {
			add_action( 'wp_default_scripts', array( __CLASS__, 'jquery_without_migrate' ) );
		}
		if ( ! empty( $s['no_dashicons'] ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue_dashicons' ), 100 );
		}
	}

	private static function emoji() {
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
		remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
		remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
		add_filter( 'emoji_svg_url', '__return_false' );
		add_filter( 'wp_resource_hints', array( __CLASS__, 'drop_emoji_hint' ), 10, 2 );
	}

	/**
	 * Removes the dns-prefetch to the emoji CDN (s.w.org).
	 */
	public static function drop_emoji_hint( $urls, $relation ) {
		if ( 'dns-prefetch' !== $relation || ! is_array( $urls ) ) {
			return $urls;
		}
		return array_values(
			array_filter(
				$urls,
				function ( $url ) {
					$href = is_array( $url ) ? ( isset( $url['href'] ) ? $url['href'] : '' ) : (string) $url;
					return false === strpos( $href, 's.w.org' );
				}
			)
		);
	}

	public static function dequeue_embed() {
		wp_dequeue_script( 'wp-embed' );
	}

	/**
	 * Takes jquery-migrate out of the "jquery" handle's dependencies on the front end.
	 *
	 * @param WP_Scripts $scripts Registered scripts.
	 */
	public static function jquery_without_migrate( $scripts ) {
		if ( is_admin() || is_customize_preview() || empty( $scripts->registered['jquery'] ) ) {
			return;
		}
		$jquery       = $scripts->registered['jquery'];
		$jquery->deps = array_values( array_diff( (array) $jquery->deps, array( 'jquery-migrate' ) ) );
	}

	public static function dequeue_dashicons() {
		if ( ! is_user_logged_in() ) {
			wp_dequeue_style( 'dashicons' );
		}
	}
}
