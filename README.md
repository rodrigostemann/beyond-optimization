# Beyond Optimization

A WordPress image optimizer built for Google PageSpeed. Everything runs on your own server, with no external service and no account. It creates a WebP next to every JPG/PNG and serves it without JavaScript. It also adds native lazy loading, LCP hints, lightweight YouTube and Google Maps embeds, font and WordPress clean-up, and long browser caching. By default it never modifies your original images.

Built and maintained by Rodrigo Stemann at [Beyond Agency](https://www.beyondagency.cl), where it runs on client sites in production.

## How it works

`photo.jpg` gets a `photo.webp` beside it. Each size is generated from the full-resolution original and cropped the same way WordPress cropped it, so nothing is compressed twice. Quality and maximum size (1920 px by default) are configurable, and PNG transparency is kept.

The originals stay untouched by default, so deactivating the plugin (from the dashboard, WP-CLI or FTP) leaves the site exactly as it was. An optional mode compresses the JPG/PNG too. In that mode the original first goes to a protected backup folder, and it can be restored per image or all at once.

To serve the WebP, the plugin rewrites the final HTML on the server: `src`, `srcset`, lazy-loader attributes, inline backgrounds and escaped JSON URLs point straight to the WebP, but only when it exists and is newer than the image. Each image is downloaded once, and it works with any page cache or CDN. `og:image` and site icons keep their JPG/PNG.

Backgrounds declared in stylesheets (Elementor's, for example) can't be rewritten in the HTML, so an `.htaccess` fallback inside `uploads/` covers them. It is tested with a single request right after it is written, and removes itself if the server answers with an error.

Images outside the media library, such as Slider Revolution files and theme-generated sizes, get a WebP too. Their source files are never touched.

## Other speed features

- `loading="lazy"` for images and iframes below the fold. The header and the first images load immediately. Elementor section backgrounds are lazy-loaded with a tiny observer script that fails open.
- Optional LCP help: `width`/`height` for images that lack them, priority for the first large image, and a preload of the hero section's background, including its mobile variant.
- A one-year `Cache-Control` for static files, for hosts that send a short `max-age`. It goes in its own block of the root `.htaccess`, and the home page is tested right away. On a 500 error the block removes itself.
- Optional lightweight YouTube videos: embedded YouTube iframes show their thumbnail and a play button (via `srcdoc`), and the player loads only on click. The iframe keeps its size and classes.
- Optional non-blocking CSS: stylesheets you list (Font Awesome, for example) load with `media="print"` and switch to `all` once they arrive.
- Optional lightweight Google Maps: embedded maps show a placeholder drawn with CSS (Google gives no thumbnail without an API key), and the real map loads in the same iframe on click.
- Optional font fix: Google Fonts URLs get `display=swap`, inline `@font-face` rules without `font-display` get `swap`, and a preconnect to `fonts.gstatic.com` is added. Text shows right away instead of staying invisible while the font downloads.
- Optional front-end clean-up, one switch each: the emoji script and styles, oEmbed discovery and `wp-embed`, jQuery Migrate, and Dashicons for visitors who are not logged in. The admin is never affected.

The *Analysis* tab opens any page of the site in a frame (mobile or desktop width), scrolls it so lazy images load, and lists the images whose file is much wider than the space they take on screen, with an estimate of the bytes that could be saved. It is the "Properly size images" audit from PageSpeed, run locally. It only reads the page.

Batches run from the browser one request at a time, about 15 seconds each with a pause in between, so shared hosts don't hit a firewall rate limit. If the tab is closed, WP-Cron finishes the job every 5 minutes, and a database lock stops two batches from overlapping.

When LiteSpeed Cache or WP Rocket is active and already handles lazy loading, image dimensions, lightweight YouTube, font display, emoji removal, non-blocking CSS or browser caching, the plugin leaves that feature to them: its own version is not applied and the settings card says which plugin is doing it. The saved value is kept, so turning the feature off in the other plugin brings this one back.

The plugin warns about other optimizers, LiteSpeed Cache image features, duplicate lazy loaders and Cloudflare in front of the `.htaccess` fallback.

The interface is in English, with a bundled Spanish (`es_ES`) translation that is also used on other Spanish locales (`es_CL`, `es_MX`, …).

## Safety

- The file content is checked to really be a JPG/PNG, not just its extension, and images over 50 megapixels are skipped.
- With Imagick, files are read as a blob with a forced format, which mitigates ImageTragick-style payloads in file names. Every written file is checked to be in the format that was asked for.
- New files are written to a temporary file and swapped in with an atomic rename. A file is never overwritten before its backup exists, and a backup is written only once.
- The backup folder is closed to web access.
- The self-tests only ever request the site itself.

## Requirements

- WordPress 5.8+
- PHP 7.4+
- Imagick or GD with WebP support
- Apache or LiteSpeed for the `.htaccess` features (the HTML rewriting works on any server)

## Installation

1. Deactivate any other image optimizer or WebP plugin.
2. Download this repository as a ZIP, or clone it into `wp-content/plugins/beyond-optimization`.
3. Activate Beyond Optimization in *Plugins*.
4. Open *Media → Beyond Optimization* and click *Optimize N images*.

To remove the plugin cleanly, deactivate it from the *Plugins* screen first. The dialog offers to delete the WebP files or restore the originals. Deleting the plugin removes its settings and `.htaccess` rules, but keeps the image files.

## WP-CLI

```
wp beyond-optimization status
wp beyond-optimization optimize --limit=3        # try a few first
wp beyond-optimization optimize --all [--retry] [--no-extras] [--pause=200]
wp beyond-optimization optimize --id=123
wp beyond-optimization restore --id=123
wp beyond-optimization restore --all [--yes]
wp beyond-optimization test page.html            # preview the HTML rewrite, changes nothing
```

## Structure

```
beyond-optimization.php                 Plugin header and bootstrap
includes/
  class-beyondopt-plugin.php            Lifecycle: translations, activation, upgrades
  class-beyondopt-settings.php          Defaults and sanitizing
  class-beyondopt-overlap.php           Features LiteSpeed Cache or WP Rocket already handle
  class-beyondopt-engine.php            Imagick/GD processing of one file into temporary files
  class-beyondopt-optimizer.php         Media library: optimize, back up, restore, stats
  class-beyondopt-extras.php            Images outside the media library
  class-beyondopt-batch.php             Batches, background job and lock
  class-beyondopt-rewriter.php          HTML rewriting: WebP, lazy loading, LCP, YouTube and Maps facades, fonts, non-blocking CSS
  class-beyondopt-htaccess.php          uploads/.htaccess fallback and its self-test
  class-beyondopt-cache.php             Root .htaccess browser cache and its self-test
  class-beyondopt-cleanup.php           Front-end clean-up (emoji, embeds, jQuery Migrate, Dashicons)
  class-beyondopt-conflicts.php         Conflicting plugins and settings
  class-beyondopt-credit.php            "Made by Beyond Agency" line and plugins-list link
  class-beyondopt-admin.php             Admin screen, media library column, AJAX
  class-beyondopt-cli.php               WP-CLI commands
assets/                                 Admin CSS and JavaScript
languages/                              .pot template and the es_ES translation
uninstall.php                           Cleanup on deletion
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
