<?php
/**
 * Server-side WebP delivery, without JavaScript.
 *
 * Takes the final HTML of the page and swaps every uploads URL ending in .jpg/.png for its
 * .webp, only when that .webp exists on disk and is newer than the image. The browser receives
 * the WebP directly: a single download, no flicker and no reliance on the Accept header, so it
 * works the same with LiteSpeed Cache, WP Rocket or Cloudflare.
 *
 * Covers src, srcset, data-* (lazy loaders), inline styles (Elementor and Woodmart backgrounds)
 * and JSON with escaped slashes (https:\/\/...). It leaves <meta> tags alone (og:image, so social
 * networks keep getting a JPG) and the site icons.
 *
 * Native lazy loading (on by default): loading="lazy" on the <img> and <iframe> tags below the
 * fold. The header and the first N content images load right away (if WordPress or Elementor
 * gave them loading="lazy", it is removed). No JavaScript: the browser fetches them shortly
 * before they scroll into view. Images already handled by a JavaScript lazy loader (data-src)
 * and Slider Revolution images are left alone.
 *
 * Optional extras (off by default):
 * - width/height on <img> tags that lack them (CLS).
 * - LCP image: the first large image outside the header loads without lazy and with
 *   fetchpriority="high". Also, when the first Elementor section has a background image (in
 *   Elementor's CSS, inline or as a slideshow), it is preloaded in the <head>, with its mobile
 *   version when there is one.
 *
 * Exclusions ("Exclude" setting): tags and URLs containing any of those strings are not switched
 * to WebP and get no lazy loading.
 *
 * Lightweight YouTube videos (optional, off by default): each YouTube iframe keeps its tag,
 * size and classes (so the theme's CSS still applies) but gets a srcdoc with the video thumbnail
 * and a play button. The YouTube player, about 1 MB of JavaScript per video, only loads when
 * the visitor clicks, and then starts playing.
 *
 * Lightweight Google Maps (optional, off by default): same idea as YouTube. Each embedded map
 * shows a light placeholder with a pin and a "Show map" button; the map (about 1 MB between
 * scripts, tiles and fonts) loads inside the same iframe on click. Google gives no thumbnail
 * without an API key, so the placeholder is drawn with CSS.
 *
 * Fonts (optional, off by default): Google Fonts URLs get display=swap (or have auto/block
 * replaced), inline @font-face rules without font-display get font-display: swap, and a
 * preconnect to fonts.gstatic.com is added when the page uses Google Fonts. Text shows right
 * away in a fallback font instead of staying invisible while the font downloads. @font-face
 * rules inside the theme's own CSS files are not changed.
 *
 * Non-blocking CSS (optional, off by default): the listed stylesheets are requested with
 * media="print" and switched to "all" once loaded, so they do not hold back the first paint.
 * Meant for CSS that is not visible at the top (Font Awesome icons in the footer, for example):
 * used on header CSS, the page shows unstyled for an instant.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Rewriter {

	private static $baseurl_path = '';
	private static $basedir      = '';
	private static $hosts        = array();
	private static $cache        = array();
	private static $size_lookups = 0;
	private static $excl         = array();
	private static $hero_id      = '';

	public static function init() {
		$s = BeyondOpt_Settings::get();
		if ( empty( $s['serve_webp'] ) && empty( $s['add_dimensions'] ) && empty( $s['lcp'] ) && empty( $s['lazy'] ) && empty( $s['lazy_bg'] ) && empty( $s['css_async'] ) && empty( $s['yt_facade'] ) && empty( $s['maps_facade'] ) && empty( $s['font_swap'] ) ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 1 );
	}

	public static function start() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_embed() || is_customize_preview() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['beyondopt-off'] ) || isset( $_GET['fl_builder'] ) || isset( $_GET['et_fb'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}
		ob_start( array( __CLASS__, 'filter' ) );
	}

	/**
	 * Output buffer callback. On any problem it returns the HTML untouched.
	 */
	public static function filter( $html ) {
		if ( ! is_string( $html ) || strlen( $html ) < 200 ) {
			return $html;
		}
		$head = substr( $html, 0, 1000 );
		if ( false === stripos( $head, '<html' ) && false === stripos( $head, '<!doctype' ) ) {
			return $html;
		}
		try {
			$out = self::process( $html );
			return ( is_string( $out ) && '' !== $out ) ? $out : $html;
		} catch ( Throwable $e ) {
			return $html;
		}
	}

	/**
	 * Processes an HTML document. Public so it can be tested from WP-CLI.
	 */
	public static function process( $html ) {
		$s = BeyondOpt_Settings::get();
		self::setup();

		self::$excl    = BeyondOpt_Settings::exclusions();
		self::$hero_id = '';

		// Protect <meta> tags and icons.
		$protected = array();
		$protect   = function ( $m ) use ( &$protected ) {
			$key               = '<!--beyondopt-' . count( $protected ) . '-->';
			$protected[ $key ] = $m[0];
			return $key;
		};
		$html = preg_replace_callback( '~<meta\b[^>]*>|<link\b[^>]*\brel=["\']?[^"\'>]*icon[^>]*>~i', $protect, $html );

		// Preload of the main background (before background lazy loading, so that section is skipped).
		$preload = array( 'rewrite' => '', 'keep' => '' );
		if ( ! empty( $s['lcp'] ) ) {
			$preload = self::hero_preload( $html );
			if ( '' !== $preload['keep'] ) {
				// Background from a CSS file: the preload uses the same URL that CSS requests (the
				// .htaccess serves it as WebP). Pointing it to the .webp would download it twice.
				$preload['keep'] = $protect( array( $preload['keep'] ) );
			}
			$html = self::head_insert( $html, $preload['keep'] . $preload['rewrite'] );
		}

		if ( ! empty( $s['add_dimensions'] ) || ! empty( $s['lcp'] ) || ! empty( $s['lazy'] ) ) {
			$html = self::process_img_tags( $html, ! empty( $s['add_dimensions'] ), ! empty( $s['lcp'] ), ! empty( $s['lazy'] ), (int) $s['lazy_skip'] );
		}
		if ( ! empty( $s['yt_facade'] ) ) {
			$html = self::youtube_facades( $html );
		}
		if ( ! empty( $s['maps_facade'] ) ) {
			$html = self::maps_facades( $html );
		}
		if ( ! empty( $s['lazy'] ) ) {
			$html = self::lazy_iframes( $html );
		}
		if ( ! empty( $s['font_swap'] ) ) {
			$html = self::fonts( $html );
		}
		if ( ! empty( $s['lazy_bg'] ) ) {
			$html = self::lazy_backgrounds( $html, (int) $s['lazy_bg_skip'] );
		}

		if ( ! empty( $s['css_async'] ) ) {
			$html = self::async_css( $html, BeyondOpt_Settings::exclusions( 'css_async_list' ) );
		}

		if ( ! empty( $s['serve_webp'] ) ) {
			if ( self::$excl ) {
				// Excluded tags (by class, id or URL) are left alone.
				$html = preg_replace_callback(
					'~<(?:img|source|picture|div|section|figure|a|span|li|article|aside|video)\b[^>]*>~i',
					function ( $m ) use ( $protect ) {
						return self::excluded( $m[0] ) ? $protect( $m ) : $m[0];
					},
					$html
				);
			}
			$html = self::rewrite_urls( $html );
		}

		if ( $protected ) {
			$html = strtr( $html, $protected );
		}
		return $html;
	}

	/**
	 * Does it contain any of the "Exclude" strings?
	 */
	private static function excluded( $text ) {
		foreach ( self::$excl as $needle ) {
			if ( false !== stripos( $text, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private static function head_insert( $html, $code ) {
		if ( '' === $code ) {
			return $html;
		}
		if ( preg_match( '~<head\b[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = $m[0][1] + strlen( $m[0][0] );
			// After <meta charset> (protected as a placeholder), which must come first.
			if ( preg_match( '~\G\s*<!--beyondopt-\d+-->~', $html, $c, 0, $pos ) ) {
				$pos += strlen( $c[0] );
			}
			return substr_replace( $html, $code, $pos, 0 );
		}
		return $html;
	}

	private static function setup() {
		if ( self::$basedir ) {
			return;
		}
		$up                 = wp_get_upload_dir();
		self::$basedir      = untrailingslashit( wp_normalize_path( $up['basedir'] ) );
		self::$baseurl_path = untrailingslashit( (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ) );

		foreach ( array( $up['baseurl'], home_url(), site_url() ) as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host ) {
				self::$hosts[ $host ] = true;
				self::$hosts[ 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host ] = true;
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* URLs → WebP                                                         */
	/* ------------------------------------------------------------------ */

	private static function rewrite_urls( $html ) {
		$segments = array_filter( explode( '/', self::$baseurl_path ), 'strlen' );
		if ( ! $segments ) {
			return $html;
		}
		$sep      = '\\\\?/'; // "/" or "\/" (JSON).
		$path_re  = implode( $sep, array_map( function ( $seg ) {
			return preg_quote( $seg, '~' );
		}, $segments ) );
		$stop     = '\s"\'<>()\\\\,;?#&';
		$pattern  = '~(?:(?:https?:)?(?:' . $sep . '){2}([a-z0-9.\-]+)(?::\d+)?)?' . $sep . $path_re
			. '((?:' . $sep . '[^' . $stop . '/]+)+?)\.(jpe?g|png)(?=[' . $stop . ']|$)~i';

		$result = preg_replace_callback( $pattern, array( __CLASS__, 'replace_url' ), $html );
		return null === $result ? $html : $result;
	}

	private static function replace_url( $m ) {
		$host = isset( $m[1] ) ? strtolower( $m[1] ) : '';
		if ( '' !== $host && ! isset( self::$hosts[ $host ] ) ) {
			return $m[0];
		}
		if ( self::$excl && self::excluded( str_replace( '\\/', '/', $m[0] ) ) ) {
			return $m[0];
		}

		$rel = rawurldecode( str_replace( '\\/', '/', $m[2] ) );
		$ext = $m[3];
		$key = $rel . '.' . $ext;

		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = self::find_webp( $rel, $ext );
		}

		switch ( self::$cache[ $key ] ) {
			case 'long': // photo.jpg → photo.jpg.webp
				return $m[0] . '.webp';
			case 'short': // photo.jpg → photo.webp
				return substr( $m[0], 0, -strlen( $ext ) ) . 'webp';
		}
		return $m[0];
	}

	private static function find_webp( $rel, $ext ) {
		if ( false !== strpos( $rel, "\0" ) || false !== strpos( $rel, '..' ) || 0 === strpos( ltrim( $rel, '/' ), BEYONDOPT_BACKUP_DIRNAME . '/' ) ) {
			return '';
		}
		$src = self::$basedir . $rel . '.' . $ext;
		if ( ! file_exists( $src ) ) {
			return '';
		}
		$src_time = filemtime( $src );
		foreach ( array( 'long' => $src . '.webp', 'short' => self::$basedir . $rel . '.webp' ) as $type => $candidate ) {
			if ( file_exists( $candidate ) && filemtime( $candidate ) >= $src_time ) {
				return $type;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Extras: width/height and LCP                                        */
	/* ------------------------------------------------------------------ */

	private static function process_img_tags( $html, $dimensions, $lcp, $lazy = false, $lazy_skip = 3 ) {
		if ( ! preg_match_all( '~<img\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		// End of the site header: the logo is never the LCP image.
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		$body_start = 0;
		if ( preg_match( '~<body\b~i', $html, $bm, PREG_OFFSET_CAPTURE ) ) {
			$body_start = $bm[0][1];
		}

		$lcp_done     = ! $lcp;
		$replacements = array();

		// If the first section's background was preloaded, that is the LCP: an <img> is only
		// prioritized inside that same section (priority is not shared with one further down).
		$hero_start = -1;
		$hero_end   = -1;
		if ( $lcp && '' !== self::$hero_id ) {
			$hero_start = strpos( $html, 'data-id="' . self::$hero_id . '"' );
			if ( false === $hero_start ) {
				$hero_start = -1;
			} else {
				$hero_end = strlen( $html );
				if ( preg_match( '~<(?:div|section)\b[^>]*\bclass\s*=\s*["\'][^"\']*(?:elementor-top-section|e-con\b[^"\']*\be-parent)[^>]*>~i', $html, $nx, PREG_OFFSET_CAPTURE, $hero_start + 10 ) ) {
					$hero_end = $nx[0][1];
				}
			}
		}
		$content_imgs = 0;

		foreach ( $matches[0] as $match ) {
			list( $tag, $offset ) = $match;
			$new                  = $tag;

			if ( $offset < $body_start || self::inside_noscript( $html, $offset ) ) {
				continue;
			}

			$src  = self::real_src( $tag );
			$size = null;

			if ( $dimensions && ! preg_match( '~\swidth\s*=~i', $tag ) && ! preg_match( '~\sheight\s*=~i', $tag ) ) {
				$size = self::image_size( $src );
				if ( $size ) {
					$new = preg_replace( '~^<img\b~i', '<img width="' . (int) $size[0] . '" height="' . (int) $size[1] . '"', $new );
				}
			}

			$in_header = $offset < $header_end;

			if ( $hero_start >= 0 && ! $in_header && ( $offset < $hero_start || $offset >= $hero_end ) ) {
				// Outside the main section: no high priority (WordPress gives it to the first large
				// image it finds, even when it sits below the preloaded background).
				$new = preg_replace( '~\sfetchpriority\s*=\s*(["\']?)high\1~i', '', $new );
				if ( $offset >= $hero_end ) {
					$lcp_done = true;
				}
			} elseif ( ! $lcp_done && ! $in_header && self::is_lcp_candidate( $tag, $src, $size ) ) {
				$new      = self::make_eager( $new );
				$lcp_done = true;
			}

			if ( $lazy && ! self::lazy_excluded( $new ) ) {
				if ( $in_header || $content_imgs < $lazy_skip ) {
					// Visible when the page opens: load right away.
					$new = preg_replace( '~\sloading\s*=\s*(["\']?)lazy\1~i', '', $new );
				} elseif ( ! preg_match( '~\sloading\s*=~i', $new ) ) {
					$new = preg_replace( '~^<img\b~i', '<img loading="lazy"', $new );
				}
			}

			if ( ! $in_header ) {
				$content_imgs++;
			}

			if ( $new !== $tag ) {
				$replacements[] = array( $offset, strlen( $tag ), $new );
			}
		}

		// Replace back to front so offsets do not shift.
		for ( $i = count( $replacements ) - 1; $i >= 0; $i-- ) {
			$html = substr_replace( $html, $replacements[ $i ][2], $replacements[ $i ][0], $replacements[ $i ][1] );
		}
		return $html;
	}

	/**
	 * Images native lazy loading leaves alone: those already handled by a JavaScript lazy loader,
	 * those marked as no-lazy, the LCP image and Slider Revolution images.
	 */
	private static function lazy_excluded( $tag ) {
		if ( self::$excl && self::excluded( $tag ) ) {
			return true;
		}
		if ( preg_match( '~\s(data-src|data-lazy-src|data-wood-src|data-lazyload|data-no-lazy|fetchpriority)\s*=~i', $tag ) ) {
			return true;
		}
		if ( preg_match( '~\ssrc\s*=\s*["\']?data:~i', $tag ) ) {
			return true;
		}
		return (bool) preg_match( '~\bclass\s*=\s*(["\'])[^"\']*\b(skip-lazy|no-lazy|no-lazyload|rev-slidebg|tp-rs-img|rs-lazyload)\b~i', $tag );
	}

	/**
	 * loading="lazy" on iframes outside the header (videos, maps).
	 */
	private static function lazy_iframes( $html ) {
		if ( ! preg_match_all( '~<iframe\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		for ( $i = count( $matches[0] ) - 1; $i >= 0; $i-- ) {
			list( $tag, $offset ) = $matches[0][ $i ];
			if ( $offset < $header_end || self::inside_noscript( $html, $offset ) || preg_match( '~\s(loading|data-src|data-lazy-src)\s*=~i', $tag ) || preg_match( '~\b(no-lazy|skip-lazy)\b~i', $tag ) || ( self::$excl && self::excluded( $tag ) ) ) {
				continue;
			}
			$html = substr_replace( $html, preg_replace( '~^<iframe\b~i', '<iframe loading="lazy"', $tag ), $offset, strlen( $tag ) );
		}
		return $html;
	}

	/**
	 * YouTube iframes → thumbnail with a play button (srcdoc). Browsers that support srcdoc ignore
	 * src until the click; older ones keep loading the video as before. Iframes in the header,
	 * inside <noscript>, already lazy-loaded by JavaScript (data-src), marked no-lazy/skip-lazy or
	 * matching "Exclude" are left alone, as are playlists (no single video id).
	 */
	private static function youtube_facades( $html ) {
		if ( false === stripos( $html, 'youtube' ) || ! preg_match_all( '~<iframe\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		for ( $i = count( $matches[0] ) - 1; $i >= 0; $i-- ) {
			list( $tag, $offset ) = $matches[0][ $i ];
			if ( $offset < $header_end || self::inside_noscript( $html, $offset ) || preg_match( '~\s(srcdoc|data-src|data-lazy-src)\s*=~i', $tag ) || preg_match( '~\b(no-lazy|skip-lazy)\b~i', $tag ) || ( self::$excl && self::excluded( $tag ) ) ) {
				continue;
			}
			if ( ! preg_match( '~\ssrc\s*=\s*(["\'])(.*?)\1~is', $tag, $sm ) ) {
				continue;
			}
			$src = html_entity_decode( trim( $sm[2] ), ENT_QUOTES );
			if ( ! preg_match( '~^(?:https?:)?//(?:www\.)?(youtube(?:-nocookie)?\.com)/embed/([A-Za-z0-9_-]{11})(?=[?&#]|$)~i', $src, $ym ) ) {
				continue;
			}
			$id    = $ym[2];
			$query = array();
			parse_str( (string) wp_parse_url( $src, PHP_URL_QUERY ), $query );
			$query['autoplay'] = '1';
			$play  = 'https://www.' . strtolower( $ym[1] ) . '/embed/' . $id . '?' . http_build_query( $query );
			$title = preg_match( '~\stitle\s*=\s*(["\'])(.*?)\1~is', $tag, $tm ) ? html_entity_decode( $tm[2], ENT_QUOTES ) : __( 'YouTube video', 'beyond-optimization' );

			$e   = function ( $text ) {
				return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
			};
			$doc = '<style>*{margin:0;padding:0;overflow:hidden}html,body{height:100%;background:#000}'
				. 'a{display:block;position:relative;height:100%}img{width:100%;height:100%;object-fit:cover}'
				. 'svg{position:absolute;top:50%;left:50%;margin:-24px 0 0 -34px;opacity:.9}a:hover svg{opacity:1}</style>'
				. '<a href="' . $e( $play ) . '" aria-label="' . $e( $title ) . '">'
				. '<img src="https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg" alt="' . $e( $title ) . '">'
				. '<svg width="68" height="48" viewBox="0 0 68 48" aria-hidden="true"><path fill="#f00" d="M66.5 7.7c-.8-2.9-2.5-5.4-5.4-6.2C55.8.1 34 0 34 0S12.2.1 6.9 1.6c-3 .7-4.6 3.2-5.4 6.1C.1 13 0 24 0 24s.1 11 1.5 16.3c.8 2.9 2.5 5.4 5.4 6.2C12.2 47.9 34 48 34 48s21.8-.1 27.1-1.6c3-.8 4.6-3.3 5.4-6.2C68 35 68 24 68 24s-.1-11-1.5-16.3z"/><path fill="#fff" d="M45 24 27 14v20z"/></svg></a>';

			$new = preg_replace( '~^<iframe\b~i', '<iframe srcdoc="' . $e( $doc ) . '"', $tag );
			// The click navigates inside the iframe: it needs permission to autoplay there.
			if ( preg_match( '~\sallow\s*=\s*(["\'])(.*?)\1~is', $new, $am ) ) {
				if ( false === stripos( $am[2], 'autoplay' ) ) {
					$new = str_replace( $am[0], ' allow=' . $am[1] . rtrim( trim( $am[2] ), ';' ) . '; autoplay' . $am[1], $new );
				}
			} else {
				$new = preg_replace( '~^<iframe\b~i', '<iframe allow="autoplay; encrypted-media; picture-in-picture; fullscreen"', $new );
			}
			$html = substr_replace( $html, $new, $offset, strlen( $tag ) );
		}
		return $html;
	}

	/**
	 * Google Maps iframes → placeholder with a pin and a button (srcdoc). The click opens the real
	 * map inside the same iframe. Same exceptions as the YouTube facade.
	 */
	private static function maps_facades( $html ) {
		if ( false === stripos( $html, 'google' ) || ! preg_match_all( '~<iframe\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		$e = function ( $text ) {
			return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
		};
		for ( $i = count( $matches[0] ) - 1; $i >= 0; $i-- ) {
			list( $tag, $offset ) = $matches[0][ $i ];
			if ( $offset < $header_end || self::inside_noscript( $html, $offset ) || preg_match( '~\s(srcdoc|data-src|data-lazy-src)\s*=~i', $tag ) || preg_match( '~\b(no-lazy|skip-lazy)\b~i', $tag ) || ( self::$excl && self::excluded( $tag ) ) ) {
				continue;
			}
			if ( ! preg_match( '~\ssrc\s*=\s*(["\'])(.*?)\1~is', $tag, $sm ) ) {
				continue;
			}
			$src = html_entity_decode( trim( $sm[2] ), ENT_QUOTES );
			if ( ! preg_match( '~^(?:https?:)?//(?:www\.|maps\.)?google\.[a-z.]{2,6}/maps(?:/embed|\?|/)~i', $src ) ) {
				continue;
			}
			if ( 0 === strpos( $src, '//' ) ) {
				$src = 'https:' . $src;
			}
			$title = preg_match( '~\stitle\s*=\s*(["\'])(.*?)\1~is', $tag, $tm ) ? trim( html_entity_decode( $tm[2], ENT_QUOTES ) ) : '';
			$label = __( 'Show map', 'beyond-optimization' );

			$doc = '<style>*{margin:0;padding:0;box-sizing:border-box}html,body{height:100%;overflow:hidden}'
				. 'a{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;height:100%;'
				. 'color:#1f2937;font:600 14px/1.3 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-decoration:none;'
				. 'background:#e9eef2;background-image:linear-gradient(115deg,transparent 46%,#fff 46%,#fff 50%,transparent 50%),'
				. 'linear-gradient(25deg,transparent 62%,#fde68a 62%,#fde68a 65%,transparent 65%),'
				. 'linear-gradient(#dfe6ec 2px,transparent 2px),linear-gradient(90deg,#dfe6ec 2px,transparent 2px);'
				. 'background-size:100% 100%,100% 100%,48px 48px,48px 48px}'
				. 'svg{filter:drop-shadow(0 4px 6px rgba(0,0,0,.25))}'
				. 'span{padding:9px 16px;border-radius:999px;background:#fff;box-shadow:0 2px 10px rgba(0,0,0,.15)}'
				. 'small{max-width:80%;color:#4b5563;font-weight:500;text-align:center}a:hover span{background:#f3f4f6}</style>'
				. '<a href="' . $e( $src ) . '" aria-label="' . $e( '' !== $title ? $title : $label ) . '">'
				. '<svg width="34" height="46" viewBox="0 0 34 46" aria-hidden="true"><path fill="#ea4335" d="M17 0C7.6 0 0 7.4 0 16.6 0 29 17 46 17 46s17-17 17-29.4C34 7.4 26.4 0 17 0z"/><circle cx="17" cy="16.5" r="6.5" fill="#a50e0e"/></svg>'
				. '<span>' . $e( $label ) . '</span>'
				. ( '' !== $title ? '<small>' . $e( $title ) . '</small>' : '' )
				. '</a>';

			$new  = preg_replace( '~^<iframe\b~i', '<iframe srcdoc="' . $e( $doc ) . '"', $tag );
			$html = substr_replace( $html, $new, $offset, strlen( $tag ) );
		}
		return $html;
	}

	/**
	 * font-display: swap for Google Fonts and inline @font-face rules, plus a preconnect.
	 */
	private static function fonts( $html ) {
		$google = false;
		$html   = preg_replace_callback(
			'~(https?:)?//fonts\.googleapis\.com/css2?\?[^"\'\s<>)]+~i',
			function ( $m ) use ( &$google ) {
				$google = true;
				$url    = $m[0];
				if ( preg_match( '~([?&]|&amp;)display=(auto|block)\b~i', $url ) ) {
					return preg_replace( '~(([?&]|&amp;)display=)(auto|block)\b~i', '${1}swap', $url );
				}
				if ( preg_match( '~([?&]|&amp;)display=~i', $url ) ) {
					return $url;
				}
				return $url . ( false !== strpos( $url, '&amp;' ) ? '&amp;' : '&' ) . 'display=swap';
			},
			$html
		);

		if ( false !== stripos( $html, '@font-face' ) ) {
			$html = preg_replace_callback(
				'~(<style\b[^>]*>)(.*?)(</style>)~is',
				function ( $m ) {
					if ( false === stripos( $m[2], '@font-face' ) ) {
						return $m[0];
					}
					$css = preg_replace_callback(
						'~@font-face\s*\{([^{}]*)\}~i',
						function ( $f ) {
							return false !== stripos( $f[1], 'font-display' ) ? $f[0] : '@font-face{font-display:swap;' . $f[1] . '}';
						},
						$m[2]
					);
					return $m[1] . $css . $m[3];
				},
				$html
			);
		}

		if ( $google && ! preg_match( '~<link\b[^>]*rel=["\']?preconnect[^>]*fonts\.gstatic\.com~i', $html ) ) {
			$html = self::head_insert( $html, '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' );
		}
		return $html;
	}

	/**
	 * Background lazy loading, like Elementor ("Lazy Load Background Images") and WP Rocket.
	 *
	 * Adds the bo-lazy-bg class to Elementor's top-level sections and containers, and to elements
	 * with an inline background, below the first N. A CSS rule sets their background (and their
	 * children's) to "none" until a tiny script sees them approaching the viewport (600 px ahead)
	 * and adds bo-bg-on. It also works for backgrounds defined in CSS files, without reading them.
	 * Without JavaScript (or if the script fails before starting) nothing is hidden.
	 */
	private static function lazy_backgrounds( $html, $skip ) {
		if ( ! preg_match_all( '~<(?:div|section|article|figure|aside|footer|li|a|span)\b[^>]*>~i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		$body_start = 0;
		if ( preg_match( '~<body\b~i', $html, $bm, PREG_OFFSET_CAPTURE ) ) {
			$body_start = $bm[0][1];
		}

		$tops    = 0;
		$inlines = 0;
		$lazy    = false;
		$changes = array();

		foreach ( $matches[0] as $match ) {
			list( $tag, $offset ) = $match;
			if ( $offset < $body_start || $offset < $header_end ) {
				continue;
			}
			$class  = preg_match( '~\sclass\s*=\s*(["\'])(.*?)\1~is', $tag, $cm ) ? ' ' . $cm[2] . ' ' : '';
			$is_top = ( false !== strpos( $class, ' elementor-top-section ' ) ) || ( false !== strpos( $class, ' e-con ' ) && false !== strpos( $class, ' e-parent ' ) );
			$inline = (bool) preg_match( '~\sstyle\s*=\s*(["\'])[^"\']*background(?:-image)?\s*:[^"\']*url\(~i', $tag );
			if ( ! $is_top && ! $inline ) {
				continue;
			}
			if ( preg_match( '~elementor-location-header|elementor-sticky|skip-lazy|no-lazy|data-no-lazy|rev_slider|rs-module|\bbo-lazy-bg\b~i', $tag ) ) {
				continue;
			}
			if ( ( self::$excl && self::excluded( $tag ) ) || ( '' !== self::$hero_id && false !== strpos( $tag, 'data-id="' . self::$hero_id . '"' ) ) ) {
				if ( $is_top ) {
					$tops++;
				}
				continue; // Excluded, or the section whose background is preloaded.
			}

			if ( $is_top ) {
				$tops++;
				$lazy = $tops > $skip;
			} else {
				$inlines++;
				if ( 0 === $tops && $inlines > $skip ) {
					$lazy = true;
				}
			}
			if ( ! $lazy ) {
				continue;
			}

			if ( '' !== $class ) {
				$new = preg_replace( '~(\sclass\s*=\s*)(["\'])~i', '$1$2bo-lazy-bg ', $tag, 1 );
			} else {
				$new = preg_replace( '~^<(\w+)~', '<$1 class="bo-lazy-bg"', $tag, 1 );
			}
			$changes[] = array( $offset, strlen( $tag ), $new );
		}

		if ( ! $changes ) {
			return $html;
		}
		for ( $i = count( $changes ) - 1; $i >= 0; $i-- ) {
			$html = substr_replace( $html, $changes[ $i ][2], $changes[ $i ][0], $changes[ $i ][1] );
		}

		// Attributes so WP Rocket, LiteSpeed, Autoptimize and Cloudflare neither delay nor move it.
		$attrs = ' nowprocket data-no-optimize="1" data-no-defer="1" data-noptimize="1" data-cfasync="false"';
		$off   = 'html.bo-js .bo-lazy-bg:not(.bo-bg-on)';
		$css   = $off . ',' . $off . '::before,' . $off . '::after,' . $off . ' *,' . $off . ' *::before,' . $off . ' *::after{background-image:none!important}';
		$js    = '(function(d){d.documentElement.classList.add("bo-js");function r(){var e=d.querySelectorAll(".bo-lazy-bg"),i;'
			. 'if(!("IntersectionObserver" in window)){for(i=0;i<e.length;i++)e[i].classList.add("bo-bg-on");return}'
			. 'var o=new IntersectionObserver(function(t){t.forEach(function(x){if(x.isIntersecting){x.target.classList.add("bo-bg-on");o.unobserve(x.target)}})},{rootMargin:"600px 0px"});'
			. 'for(i=0;i<e.length;i++)o.observe(e[i])}if(d.readyState!=="loading")r();else d.addEventListener("DOMContentLoaded",r)})(document);';
		$head  = '<style id="bo-lazy-bg">' . $css . '</style><script id="bo-lazy-bg-js"' . $attrs . '>' . $js . '</script>';

		$pos = stripos( $html, '</head>' );
		return false === $pos ? $html : substr_replace( $html, $head, $pos, 0 );
	}

	/* ------------------------------------------------------------------ */
	/* Main background preload (LCP)                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Finds the background of the first Elementor section with an image (among the first two
	 * below the header) and builds the <link rel="preload"> tags.
	 *
	 * @return array rewrite: preload rewritten to WebP (background in the HTML);
	 *               keep: preload that keeps the original URL (background in a CSS file).
	 */
	private static function hero_preload( $html ) {
		$none = array( 'rewrite' => '', 'keep' => '' );
		self::setup();
		$header_end = 0;
		if ( preg_match( '~</header>~i', $html, $hm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = $hm[0][1];
		}
		if ( preg_match( '~<body\b~i', $html, $bm, PREG_OFFSET_CAPTURE ) ) {
			$header_end = max( $header_end, $bm[0][1] );
		}
		if ( ! preg_match_all( '~<(?:div|section)\b[^>]*\bclass\s*=\s*(["\'])([^"\']*)\1[^>]*>~i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $header_end ) ) {
			return $none;
		}

		$checked = 0;
		foreach ( $tags as $t ) {
			$tag   = $t[0][0];
			$class = ' ' . $t[2][0] . ' ';
			$top   = false !== strpos( $class, ' elementor-top-section ' ) || ( false !== strpos( $class, ' e-con ' ) && false !== strpos( $class, ' e-parent ' ) );
			if ( ! $top ) {
				continue;
			}
			if ( preg_match( '~elementor-location-header|elementor-sticky~', $class ) || ( self::$excl && self::excluded( $tag ) ) ) {
				continue;
			}
			if ( ++$checked > 2 ) {
				break;
			}
			if ( ! preg_match( '~\sdata-id\s*=\s*["\']([a-z0-9]+)["\']~i', $tag, $idm ) ) {
				continue;
			}
			$id = $idm[1];

			// 1) Inline background or slideshow: it is in the HTML, so it is rewritten to WebP like the rest.
			$url = '';
			if ( preg_match( '~\sstyle\s*=\s*(["\'])[^"\']*background(?:-image)?\s*:[^"\']*url\(\s*(?:&quot;|&#039;|["\'])?([^"\')&]+)~i', $tag, $sm ) ) {
				$url = $sm[2];
			} elseif ( preg_match( '~\sdata-settings\s*=\s*(["\'])(.*?)\1~is', $tag, $dm ) ) {
				$settings = html_entity_decode( $dm[2], ENT_QUOTES );
				if ( preg_match( '~"background_slideshow_gallery"\s*:\s*\[\s*\{[^}]*?"url"\s*:\s*"([^"]+)"~', $settings, $gm ) ) {
					$url = str_replace( '\\/', '/', $gm[1] );
				}
			}
			if ( '' !== $url ) {
				$link = self::preload_link( $url, '' );
				if ( '' !== $link ) {
					self::$hero_id = $id;
					return array( 'rewrite' => $link, 'keep' => '' );
				}
			}

			// 2) Elementor CSS: in a <style> on the page (rewritten) or in files (kept).
			$found = self::css_backgrounds( self::inline_styles( $html ), $id );
			$mode  = 'rewrite';
			if ( ! array_filter( $found ) ) {
				$found = self::css_backgrounds( self::elementor_css_files( $html ), $id );
				$mode  = 'keep';
			}
			$links = self::preload_set( $found );
			if ( '' !== $links ) {
				self::$hero_id = $id;
				return 'rewrite' === $mode ? array( 'rewrite' => $links, 'keep' => '' ) : array( 'rewrite' => '', 'keep' => $links );
			}
		}
		return $none;
	}

	/**
	 * Desktop and mobile: two preloads with media when they differ, one when they match.
	 */
	private static function preload_set( $found ) {
		$desk = $found['desktop'];
		$mob  = $found['mobile'] ? $found['mobile'] : ( $found['tablet'] ? $found['tablet'] : '' );
		if ( $desk && $mob && $mob !== $desk ) {
			return self::preload_link( $desk, '(min-width: 768px)' ) . self::preload_link( $mob, '(max-width: 767px)' );
		}
		if ( $desk ) {
			return self::preload_link( $desk, '' );
		}
		return $mob ? self::preload_link( $mob, '(max-width: 767px)' ) : '';
	}

	private static function preload_link( $url, $media ) {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		if ( ! self::url_to_path( $url ) ) {
			return ''; // Only images that exist in uploads.
		}
		return '<link rel="preload" as="image" href="' . esc_url( $url ) . '"' . ( $media ? ' media="' . esc_attr( $media ) . '"' : '' ) . ' fetchpriority="high">';
	}

	private static function inline_styles( $html ) {
		$css = '';
		if ( preg_match_all( '~<style\b[^>]*>(.*?)</style>~is', $html, $m ) ) {
			foreach ( $m[1] as $block ) {
				if ( false !== strpos( $block, 'elementor-element-' ) ) {
					$css .= $block . "\n";
				}
			}
		}
		return $css;
	}

	/**
	 * Contents of the page's Elementor CSS files (uploads/elementor/css/post-*.css), up to 6.
	 */
	private static function elementor_css_files( $html ) {
		$css = '';
		if ( preg_match_all( '~<link\b[^>]*href\s*=\s*["\']([^"\']*/elementor/css/post-\d+\.css[^"\']*)["\']~i', $html, $m ) ) {
			foreach ( array_slice( array_unique( $m[1] ), 0, 6 ) as $href ) {
				$path = self::url_to_path( html_entity_decode( $href ) );
				if ( $path && '.css' === strtolower( substr( $path, -4 ) ) && filesize( $path ) < 1048576 ) {
					$css .= (string) file_get_contents( $path ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
			}
		}
		return $css;
	}

	/**
	 * Background image of an Elementor element per device, read from the minified CSS.
	 * The last rule wins (as in the browser). The overlay layer is ignored.
	 */
	private static function css_backgrounds( $css, $id ) {
		$out = array( 'desktop' => '', 'tablet' => '', 'mobile' => '' );
		if ( '' === $css || false === strpos( $css, 'elementor-element-' . $id ) ) {
			return $out;
		}
		$css = preg_replace( '~/\*.*?\*/~s', '', $css );
		if ( ! preg_match_all( '~(@[a-z-]+[^{;]*)\{|([^{}@;][^{}]*)\{([^{}]*)\}|\}~i', $css, $tokens, PREG_SET_ORDER ) ) {
			return $out;
		}
		$stack = array();
		$sel   = '~\.elementor-element-' . preg_quote( $id, '~' ) . '(?=\s*$|:not\(|\s*>\s*\.elementor-motion-effects-container)~';
		foreach ( $tokens as $tk ) {
			if ( ! empty( $tk[1] ) ) {
				$stack[] = $tk[1];
				continue;
			}
			if ( empty( $tk[2] ) ) {
				array_pop( $stack );
				continue;
			}
			if ( false === strpos( $tk[2], 'elementor-element-' . $id ) || ! preg_match( '~background(?:-image)?\s*:[^;]*url\(\s*["\']?([^"\')]+)~i', $tk[3], $um ) ) {
				continue;
			}
			$match = false;
			foreach ( explode( ',', $tk[2] ) as $part ) {
				if ( preg_match( $sel, trim( $part ) ) ) {
					$match = true;
					break;
				}
			}
			if ( ! $match ) {
				continue;
			}
			$device = '';
			if ( ! $stack ) {
				$device = 'desktop';
			} elseif ( 1 === count( $stack ) && preg_match( '~^@media\b(?!.*min-width).*max-width\s*:\s*(\d+)~i', $stack[0], $mm ) ) {
				$device = (int) $mm[1] <= 767 ? 'mobile' : ( (int) $mm[1] <= 1024 ? 'tablet' : '' );
			}
			if ( $device ) {
				$out[ $device ] = trim( $um[1] );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Non-blocking CSS                                                    */
	/* ------------------------------------------------------------------ */

	private static function async_css( $html, $list ) {
		if ( ! $list ) {
			return $html;
		}
		return preg_replace_callback(
			'~<link\b[^>]*>~i',
			function ( $m ) use ( $html, $list ) {
				$tag = $m[0][0];
				if ( ! preg_match( '~\brel=(["\']?)stylesheet\1[\s/>]~i', $tag ) || false !== stripos( $tag, 'onload=' ) ) {
					return $tag;
				}
				if ( ! preg_match( '~\bhref=(["\'])([^"\']+)\1~i', $tag, $href ) ) {
					return $tag;
				}
				$id   = preg_match( '~\bid=(["\'])([^"\']+)\1~i', $tag, $idm ) ? $idm[2] : '';
				$hit  = false;
				foreach ( $list as $needle ) {
					if ( false !== stripos( $href[2], $needle ) || ( '' !== $id && false !== stripos( $id, $needle ) ) ) {
						$hit = true;
						break;
					}
				}
				if ( ! $hit || self::inside_noscript( $html, $m[0][1] ) ) {
					return $tag;
				}
				// Only stylesheets for every screen: one with media="(max-width…)" is left as is.
				if ( preg_match( '~\bmedia=(["\']?)([^"\'\s>]*)\1~i', $tag, $media ) ) {
					if ( ! in_array( strtolower( $media[2] ), array( '', 'all', 'screen' ), true ) ) {
						return $tag;
					}
					$new = str_replace( $media[0], 'media="print"', $tag );
				} else {
					$new = preg_replace( '~\s*/?>$~', ' media="print">', $tag );
				}
				$new = preg_replace( '~\s*/?>$~', ' onload="this.onload=null;this.media=\'all\'">', $new );
				return $new . '<noscript>' . $tag . '</noscript>';
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);
	}

	private static function inside_noscript( $html, $offset ) {
		$before = substr( $html, max( 0, $offset - 3000 ), min( $offset, 3000 ) );
		$open   = strripos( $before, '<noscript' );
		if ( false === $open ) {
			return false;
		}
		$close = strripos( $before, '</noscript' );
		return false === $close || $close < $open;
	}

	/**
	 * Real image URL, even when a lazy loader left a placeholder in src.
	 */
	private static function real_src( $tag ) {
		foreach ( array( 'data-lazy-src', 'data-src', 'data-wood-src', 'data-lazyload', 'src' ) as $attr ) {
			if ( preg_match( '~\s' . preg_quote( $attr, '~' ) . '\s*=\s*(["\'])(.*?)\1~is', $tag, $m ) && '' !== trim( $m[2] ) && 0 !== stripos( trim( $m[2] ), 'data:' ) ) {
				return html_entity_decode( trim( $m[2] ) );
			}
		}
		return '';
	}

	/**
	 * Width and height of the local file (up to 60 lookups per page).
	 */
	private static function image_size( $url ) {
		$path = self::url_to_path( $url );
		if ( ! $path || self::$size_lookups >= 60 || preg_match( '~\.svgz?$~i', $path ) ) {
			return null;
		}
		self::$size_lookups++;
		$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : @getimagesize( $path );
		return ( $size && $size[0] > 0 && $size[1] > 0 ) ? array( $size[0], $size[1] ) : null;
	}

	private static function url_to_path( $url ) {
		if ( '' === $url ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! empty( $parts['host'] ) && ! isset( self::$hosts[ strtolower( $parts['host'] ) ] ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '';
		if ( '' === $path || false !== strpos( $path, "\0" ) || 0 !== strpos( $path, self::$baseurl_path . '/' ) || false !== strpos( $path, '..' ) ) {
			return '';
		}
		$file = self::$basedir . substr( $path, strlen( self::$baseurl_path ) );
		return file_exists( $file ) ? $file : '';
	}

	private static function is_lcp_candidate( $tag, $src, $size ) {
		if ( self::$excl && self::excluded( $tag ) ) {
			return false;
		}
		if ( '' === $src || preg_match( '~\.svgz?(\?|$)~i', $src ) ) {
			return false;
		}
		if ( preg_match( '~\bclass\s*=\s*(["\'])[^"\']*\b(logo|avatar|emoji|icon)\b~i', $tag ) ) {
			return false;
		}
		$width = 0;
		if ( preg_match( '~\swidth\s*=\s*["\']?(\d+)~i', $tag, $m ) ) {
			$width = (int) $m[1];
		} elseif ( $size ) {
			$width = (int) $size[0];
		} else {
			$found = self::image_size( $src );
			$width = $found ? (int) $found[0] : 0;
		}
		return $width >= 300;
	}

	/**
	 * Load right away: no lazy loading (native or from plugins), high priority.
	 */
	private static function make_eager( $tag ) {
		// If a lazy loader left a placeholder, the real URL goes back to src/srcset.
		foreach ( array( 'data-lazy-src', 'data-src', 'data-wood-src', 'data-lazyload' ) as $attr ) {
			if ( preg_match( '~\s' . preg_quote( $attr, '~' ) . '\s*=\s*(["\'])(.*?)\1~is', $tag, $m ) && '' !== trim( $m[2] ) ) {
				$real = str_replace( array( '"', '<', '>' ), array( '&quot;', '&lt;', '&gt;' ), $m[2] );
				$tag  = str_replace( $m[0], '', $tag );
				if ( preg_match( '~\ssrc\s*=\s*(["\']).*?\1~is', $tag ) ) {
					$tag = preg_replace( '~\ssrc\s*=\s*(["\']).*?\1~is', ' src="' . $real . '"', $tag, 1 );
				} else {
					$tag = preg_replace( '~^<img\b~i', '<img src="' . $real . '"', $tag );
				}
				break;
			}
		}
		foreach ( array( 'data-lazy-srcset', 'data-srcset' ) as $attr ) {
			if ( preg_match( '~\s' . preg_quote( $attr, '~' ) . '\s*=\s*(["\'])(.*?)\1~is', $tag, $m ) && '' !== trim( $m[2] ) ) {
				$tag = str_replace( $m[0], '', $tag );
				$tag = preg_replace( '~\ssrcset\s*=\s*(["\']).*?\1~is', '', $tag );
				$set = str_replace( array( '"', '<', '>' ), array( '&quot;', '&lt;', '&gt;' ), $m[2] );
				$tag = preg_replace( '~^<img\b~i', '<img srcset="' . $set . '"', $tag );
				break;
			}
		}

		$tag = preg_replace( '~\sloading\s*=\s*(["\']?)lazy\1~i', '', $tag );
		$tag = preg_replace( '~\sfetchpriority\s*=\s*(["\']?)\w+\1~i', '', $tag );

		if ( preg_match( '~\sclass\s*=\s*(["\'])(.*?)\1~is', $tag, $m ) ) {
			$classes = preg_replace( '~\b(lazyload|lazy|wd-lazy-load|wd-lazy-fade|lazyloading)\b~i', '', $m[2] );
			$classes = trim( preg_replace( '~\s+~', ' ', $classes ) . ' skip-lazy no-lazyload' );
			$tag     = str_replace( $m[0], ' class="' . esc_attr( $classes ) . '"', $tag );
		} else {
			$tag = preg_replace( '~^<img\b~i', '<img class="skip-lazy no-lazyload"', $tag );
		}

		return preg_replace( '~^<img\b~i', '<img fetchpriority="high" data-no-lazy="1"', $tag );
	}
}
