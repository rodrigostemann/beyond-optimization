=== Beyond Optimization ===
Contributors: rodrigostemann
Tags: images, webp, optimization, pagespeed, lazy load
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 2.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WebP next to every JPG/PNG, served without JavaScript, plus native lazy loading, LCP hints and long browser caching. No external services.

== Description ==

Beyond Optimization speeds up image delivery for Google PageSpeed using only your own server:

* A WebP next to every JPG/PNG of the media library, sliders and theme images, generated from the full-resolution original
* WebP served by rewriting the HTML on the server: one download, no JavaScript, compatible with any page cache or CDN
* An .htaccess fallback inside uploads for backgrounds declared in CSS files, tested right after it is written
* Originals never touched by default; an optional mode compresses them too, keeping a backup that can be restored
* Native lazy loading for images and iframes, and lazy loading for Elementor section backgrounds
* Optional width/height attributes, LCP image priority and hero background preload
* One-year browser caching for static files, tested right after it is written
* Optional lightweight YouTube videos and Google Maps that load on click
* Optional font-display: swap for Google Fonts and inline @font-face rules
* Optional front-end clean-up: emoji script, embeds, jQuery Migrate and Dashicons for visitors
* A page check that lists images much larger than the space they take on screen
* Gentle batches for shared hosting, with WP-Cron finishing the job if the tab is closed
* WP-CLI commands

Built by Rodrigo Stemann at Beyond Agency.

== Installation ==

1. Deactivate any other image optimizer or WebP plugin.
2. Upload the plugin folder to /wp-content/plugins/ or install the ZIP from Plugins → Add New.
3. Activate the plugin and open Media → Beyond Optimization.

== Frequently Asked Questions ==

= What happens if I deactivate it? =

By default the original JPG/PNG files are never modified, so the site goes back to them right away. Deactivating from the Plugins screen offers to delete the WebP files, or to restore the originals if the compression mode was used.

= Does it clash with LiteSpeed Cache or WP Rocket? =

No. When one of them already handles a feature that this plugin also offers, this plugin leaves it to them and shows it on the settings card. Lightweight Google Maps, the clean-up switches, the WebP generation and the page check have no equivalent there and keep working.

= Does it work with Cloudflare or a page cache? =

Yes. The HTML points straight to the WebP file, so it does not depend on the Accept header. Behind Cloudflare, the plugin suggests turning off the .htaccess fallback.

== Changelog ==

= 2.3.3 =
* Beyond wordmark in the header.
* "Made by Beyond Agency" line at the foot of the screen and a "Custom development" link in the plugins list.

= 2.3.2 =
* Frosted glass header: translucent cards over solid violet shapes, still without gradients.

= 2.3.1 =
* Admin screen in the Beyond Agency violet (solid colors, no gradients).
* Fix: the paused switch of a card handled by another plugin showed on top of its icon.

= 2.3.0 =
* Works alongside LiteSpeed Cache and WP Rocket: when one of them already handles lazy loading, image dimensions, lightweight YouTube, font display, emoji removal, non-blocking CSS or browser caching, this plugin's version of that feature steps aside and its card says which plugin is doing it. The saved value is kept and comes back if the feature is turned off in the other plugin.
* Flat colors in the admin screen.

= 2.2.1 =
* The Save button shows a spinner and locks while the settings are saved, so it cannot be pressed twice.

= 2.2.0 =
* New admin screen: header with savings, optimized images, active speed features and the state of the originals; settings in tabs (Images, Loading, Clean-up, Server, Analysis, Originals) as cards with live on/off state and test badges.
* Optional lightweight Google Maps: embedded maps show a CSS placeholder with a pin and load on click.
* Optional font fix: display=swap for Google Fonts, font-display: swap for inline @font-face rules and a preconnect to fonts.gstatic.com.
* Optional front-end clean-up, one switch each: emoji script and styles, oEmbed discovery and wp-embed, jQuery Migrate, Dashicons for visitors.
* Analysis tab: opens a page of the site at mobile or desktop width and lists images much wider than they are shown, with the estimated saving.
* Biggest savings list with thumbnails.
* All new features ship turned off; existing settings are kept.

= 2.1.0 =
* Optional lightweight YouTube videos: embedded YouTube iframes show their thumbnail and a play button through srcdoc, and the player loads only on click. The iframe keeps its size, classes and position, so theme CSS still applies.

= 2.0.0 =
* English base with a bundled Spanish (es_ES) translation, also used on other Spanish locales.
* New bootstrap class and upgrade routine; working options and the daily cron hook get English names (migrated automatically).
* WP-CLI commands in English: status, optimize, restore, test.
* Removing an .htaccess rule now deletes its markers too, so an emptied rule is no longer reported as active.
* Stored image records, the extras table and the backup folder are unchanged, so existing data keeps working.

= 1.2.0 =
* One-year browser caching for static files in its own root .htaccess block, with a self-test of the home page and a stylesheet.
* Optional non-blocking CSS for a list of stylesheets (media="print" + onload, with a noscript fallback).

= 1.1.0 =
* Images outside the media library (own table, WebP only, source files never touched).
* Images edited or replaced in WordPress are optimized again automatically.
* Background processing with WP-Cron and a lock so two batches never overlap.
* LCP: preload of the first Elementor section background (desktop and mobile) and no high priority for images further down.
* Exclusions by URL, file name or class.
* Restoring no longer rewrites the metadata when the plugin never changed the JPG/PNG.

= 1.0.0 =
* First release: WebP next to the original, generated from the full-resolution image at quality 75; originals untouched by default; deactivation dialog; native lazy loading and background lazy loading.
* Hardening: forced-format reads with Imagick, format check of every written file, 50-megapixel limit, safe file names, self-tests limited to the site itself, capability and nonce checks on every action.
