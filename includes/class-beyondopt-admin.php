<?php
/**
 * Screen under Media → Beyond Optimization, media library column and batch processing.
 *
 * Batches: each request processes images for about 15 s at most and the browser waits 1.5 s
 * before asking for the next one. That way a shared host is never overloaded and no firewall
 * (Imunify360, ModSecurity) is triggered by a burst of requests. If the tab is closed, WP-Cron
 * carries on every 5 minutes (BeyondOpt_Batch).
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Admin {

	const SLUG = 'beyond-optimization';

	/** @var array Features another plugin handles: [ setting key => plugin name ]. */
	private static $handled = array();
	const CAP  = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_beyondopt_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_beyondopt_one', array( __CLASS__, 'one' ) );
		add_action( 'admin_post_beyondopt_retry', array( __CLASS__, 'retry' ) );
		add_action( 'wp_ajax_beyondopt_batch', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'wp_ajax_beyondopt_restore', array( __CLASS__, 'ajax_restore' ) );
		add_action( 'wp_ajax_beyondopt_pause', array( __CLASS__, 'ajax_pause' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( BEYONDOPT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_media_page( 'Beyond Optimization', 'Beyond Optimization', self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'upload.php?page=' . self::SLUG ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open', 'beyond-optimization' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'plugins.php' === $hook ) {
			self::deactivate_assets();
			return;
		}
		if ( 'media_page_' . self::SLUG !== $hook && 'upload.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'beyondopt-admin', BEYONDOPT_URL . 'assets/css/admin.css', array(), BEYONDOPT_VERSION );
		if ( 'media_page_' . self::SLUG === $hook ) {
			wp_enqueue_script( 'beyondopt-admin', BEYONDOPT_URL . 'assets/js/admin.js', array(), BEYONDOPT_VERSION, true );
			wp_localize_script(
				'beyondopt-admin',
				'BeyondOpt',
				array(
					'ajax'    => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'beyondopt' ),
					'pause'   => 1500,
					'busy'    => 3000,
					'home'    => home_url( '/' ),
					'running' => BeyondOpt_Batch::running() ? 1 : 0,
					'strings' => self::js_strings(),
				)
			);
		}
	}

	/**
	 * Strings for admin.js. Placeholders follow sprintf (%s, %d, %1$s...).
	 */
	private static function js_strings() {
		return array(
			/* translators: 1: total size before, 2: total size now. */
			'saving'          => __( 'They weighed %1$s, now %2$s', 'beyond-optimization' ),
			'no_savings'      => __( 'No images optimized yet.', 'beyond-optimization' ),
			'done_reload'     => __( 'Done · reload', 'beyond-optimization' ),
			/* translators: %d: number of images processed. */
			'paused'          => __( 'Paused · %d processed.', 'beyond-optimization' ),
			'continue'        => __( 'Continue', 'beyond-optimization' ),
			'unexpected'      => __( 'Unexpected response', 'beyond-optimization' ),
			/* translators: 1: images reviewed, 2: total images. */
			'background'      => __( 'Working in the background… %1$s of %2$s', 'beyond-optimization' ),
			/* translators: %d: number of images with errors. Appended to other progress messages. */
			'with_errors'     => __( ' · %d with errors', 'beyond-optimization' ),
			/* translators: 1: number of images processed, 2: optional " · N with errors" text. */
			'finished'        => __( 'Finished · %1$d processed%2$s. Site cache cleared.', 'beyond-optimization' ),
			/* translators: %d: number of images restored. */
			'restored_one'    => _n( 'Restored %d image. Site cache cleared.', 'Restored %d images. Site cache cleared.', 1, 'beyond-optimization' ),
			/* translators: %d: number of images restored. */
			'restored_many'   => _n( 'Restored %d image. Site cache cleared.', 'Restored %d images. Site cache cleared.', 2, 'beyond-optimization' ),
			/* translators: 1: number of images processed, 2: optional " · N with errors" text. */
			'optimizing'      => __( 'Optimizing… %1$d processed%2$s', 'beyond-optimization' ),
			/* translators: 1: number of images processed, 2: optional " · N with errors" text. */
			'restoring_count' => __( 'Restoring… %1$d processed%2$s', 'beyond-optimization' ),
			/* translators: %s: error message. */
			'stopped'         => __( 'Stopped: %s. Check the site before continuing.', 'beyond-optimization' ),
			'starting'        => __( 'Starting…', 'beyond-optimization' ),
			'restoring'       => __( 'Restoring…', 'beyond-optimization' ),
			'pausing'         => __( 'Pausing when the current batch ends…', 'beyond-optimization' ),
			'saving_settings' => __( 'Saving…', 'beyond-optimization' ),
			'scan_bad_url'    => __( 'Enter the address of a page on this site.', 'beyond-optimization' ),
			'scan_loading'    => __( 'Opening the page…', 'beyond-optimization' ),
			'scan_scrolling'  => __( 'Scrolling through the page so every image loads…', 'beyond-optimization' ),
			'scan_blocked'    => __( 'The page could not be opened here. The site may block being shown inside a frame (X-Frame-Options).', 'beyond-optimization' ),
			'scan_none'       => __( 'Every image is close to the size it is shown at. Nothing to fix here.', 'beyond-optimization' ),
			/* translators: %d: number of images. */
			'scan_found_one'  => _n( '%d image is larger than it is shown.', '%d images are larger than they are shown.', 1, 'beyond-optimization' ),
			/* translators: %d: number of images. */
			'scan_found_many' => _n( '%d image is larger than it is shown.', '%d images are larger than they are shown.', 2, 'beyond-optimization' ),
			/* translators: 1: width on screen in px, 2: real width of the file in px. */
			'scan_shown'      => __( 'Shown at %1$d px, the file is %2$d px wide', 'beyond-optimization' ),
			/* translators: %s: file size. */
			'scan_weighs'     => __( 'weighs %s', 'beyond-optimization' ),
			/* translators: %s: file size. */
			'scan_save'       => __( 'could save about %s', 'beyond-optimization' ),
			'scan_tip'        => __( 'Fix: in the page editor, pick a smaller image size (Medium or Large) or upload a version cropped to the size it is shown at.', 'beyond-optimization' ),
			'scan_bg_note'    => __( 'Background images are not included: only <img> tags.', 'beyond-optimization' ),
			'confirm_restore' => __( 'Put every image back to its original? The WebP files are deleted and the site shows the JPG/PNG files again.', 'beyond-optimization' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Screen                                                              */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s       = BeyondOpt_Settings::get_saved();
		$handled = BeyondOpt_Overlap::handled();
		self::$handled = $handled;
		BeyondOpt_Extras::scan( false, 8 ); // At most once an hour: counts the images outside the library.
		$st       = BeyondOpt_Batch::stats();
		$notes    = BeyondOpt_Conflicts::detect();
		$lib      = BeyondOpt_Engine::library();
		$webp     = BeyondOpt_Engine::supports_webp();
		$test     = BeyondOpt_Htaccess::test_result();
		$cache    = BeyondOpt_Htaccess::normalize_test( get_option( BeyondOpt_Cache::TEST_OPTION ) );
		$notice   = isset( $_GET['beyondopt'] ) ? sanitize_key( $_GET['beyondopt'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$pending  = $st['pending'];
		$modified = BeyondOpt_Optimizer::modified_count();

		$boosts = array( 'serve_webp', 'lazy', 'lazy_bg', 'lcp', 'add_dimensions', 'yt_facade', 'maps_facade', 'font_swap', 'no_emoji', 'no_embeds', 'no_jquery_migrate', 'no_dashicons', 'css_async', 'cache_static' );
		$active = 0;
		foreach ( $boosts as $key ) {
			$active += ( empty( $s[ $key ] ) || isset( $handled[ $key ] ) ) ? 0 : 1;
		}
		$saved_bytes = max( 0, $st['before'] - $st['after'] );
		?>
		<div class="wrap beyondopt">
			<section class="bo-hero">
				<div class="bo-hero-top">
					<div class="bo-brand">
						<img class="bo-wordmark" src="<?php echo esc_url( plugins_url( 'assets/img/beyond-logo.svg', BEYONDOPT_FILE ) ); ?>" alt="" width="124" height="32">
						<h1><span class="screen-reader-text">Beyond </span>Optimization</h1>
						<span class="bo-version">v<?php echo esc_html( BEYONDOPT_VERSION ); ?></span>
					</div>
					<span class="bo-engine <?php echo $webp ? '' : 'bo-engine-bad'; ?>">
						<?php echo esc_html( $lib ? ucfirst( $lib ) : __( 'No image library', 'beyond-optimization' ) ); ?> · <?php echo $webp ? 'WebP' : esc_html__( 'no WebP', 'beyond-optimization' ); ?>
					</span>
				</div>

				<div class="bo-hero-grid">
					<div class="bo-glass bo-main-card">
						<div class="bo-ring" style="--p:<?php echo (int) $st['percent']; ?>">
							<span id="bo-pct"><?php echo (int) $st['percent']; ?>%</span>
						</div>
						<div class="bo-main-body">
							<p class="bo-big">
								<?php
								printf(
									/* translators: 1: images reviewed, 2: total images. Both are wrapped in HTML. */
									esc_html( _n( '%1$s of %2$s image reviewed', '%1$s of %2$s images reviewed', $st['total'], 'beyond-optimization' ) ),
									'<strong id="bo-done">' . esc_html( number_format_i18n( $st['done'] ) ) . '</strong>',
									'<span id="bo-total">' . esc_html( number_format_i18n( $st['total'] ) ) . '</span>'
								);
								?>
							</p>
							<p class="bo-sub" id="bo-saving">
								<?php if ( $st['before'] > 0 ) : ?>
									<?php
									/* translators: 1: total size before, 2: total size now. */
									echo esc_html( sprintf( __( 'They weighed %1$s, now %2$s', 'beyond-optimization' ), size_format( $st['before'], 1 ), size_format( $st['after'], 1 ) ) );
									?>
									· <strong>−<?php echo (int) $st['saving_pct']; ?>%</strong>
								<?php else : ?>
									<?php esc_html_e( 'No images optimized yet.', 'beyond-optimization' ); ?>
								<?php endif; ?>
							</p>
							<?php if ( $st['extras']['total'] > 0 ) : ?>
								<p class="bo-faint">
									<?php
									/* translators: %s: number of images outside the media library. */
									echo esc_html( sprintf( __( 'Includes %s outside the media library (sliders, theme).', 'beyond-optimization' ), number_format_i18n( $st['extras']['total'] ) ) );
									?>
								</p>
							<?php endif; ?>

							<div class="bo-actions">
								<button type="button" class="bo-btn bo-btn-primary" id="bo-start" data-pending="<?php echo (int) $pending; ?>" <?php disabled( 0 === $pending || '' === $lib ); ?>>
									<?php
									echo $pending
										/* translators: %s: number of pending images. */
										? esc_html( sprintf( _n( 'Optimize %s image', 'Optimize %s images', $pending, 'beyond-optimization' ), number_format_i18n( $pending ) ) )
										: esc_html__( 'All optimized', 'beyond-optimization' );
									?>
								</button>
								<button type="button" class="bo-btn bo-btn-glass" id="bo-pause" hidden><?php esc_html_e( 'Pause', 'beyond-optimization' ); ?></button>
							</div>

							<div class="bo-progress" id="bo-progress" hidden>
								<div class="bo-bar"><span id="bo-bar"></span></div>
								<p class="bo-status" id="bo-status"></p>
							</div>

							<?php if ( $st['errors'] ) : ?>
								<p class="bo-faint" id="bo-errors">
									<?php
									/* translators: %d: number of images with errors. */
									echo esc_html( sprintf( _n( '%d with errors', '%d with errors', $st['errors'], 'beyond-optimization' ), $st['errors'] ) );
									?>
									·
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=beyondopt_retry' ), 'beyondopt_retry' ) ); ?>"><?php esc_html_e( 'Retry', 'beyond-optimization' ); ?></a> ·
									<a href="<?php echo esc_url( admin_url( 'upload.php?mode=list' ) ); ?>"><?php esc_html_e( 'See them in the media library', 'beyond-optimization' ); ?></a>
								</p>
							<?php endif; ?>
						</div>
					</div>

					<div class="bo-tiles">
						<?php
						self::tile( 'download', __( 'Saved', 'beyond-optimization' ), $saved_bytes ? size_format( $saved_bytes, 1 ) : '0', $st['before'] > 0 ? sprintf( '−%d%%', $st['saving_pct'] ) : '' );
						self::tile( 'image', __( 'Optimized', 'beyond-optimization' ), number_format_i18n( $st['optimized'] ), __( 'with WebP', 'beyond-optimization' ) );
						/* translators: 1: speed improvements turned on, 2: total available. */
						self::tile( 'gauge', __( 'Speed boosts', 'beyond-optimization' ), sprintf( __( '%1$d of %2$d', 'beyond-optimization' ), $active, count( $boosts ) ), __( 'turned on', 'beyond-optimization' ) );
						self::tile( 'shield', __( 'Originals', 'beyond-optimization' ), $modified ? number_format_i18n( $modified ) : __( 'Intact', 'beyond-optimization' ), $modified ? __( 'in the backup folder', 'beyond-optimization' ) : __( 'never touched', 'beyond-optimization' ) );
						?>
					</div>
				</div>
			</section>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="bo-flash"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'Settings saved.', 'beyond-optimization' ); ?></div>
			<?php elseif ( 'retry' === $notice ) : ?>
				<div class="bo-flash"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'The images with errors are pending again.', 'beyond-optimization' ); ?></div>
			<?php endif; ?>

			<?php foreach ( $notes as $note ) : ?>
				<div class="bo-note bo-note-<?php echo esc_attr( $note['level'] ); ?>"><?php echo esc_html( $note['text'] ); ?></div>
			<?php endforeach; ?>

			<nav class="bo-tabs" role="tablist">
				<?php
				$tabs = array(
					'images'    => array( 'image', __( 'Images', 'beyond-optimization' ) ),
					'loading'   => array( 'gauge', __( 'Loading', 'beyond-optimization' ) ),
					'cleanup'   => array( 'sparkles', __( 'Clean-up', 'beyond-optimization' ) ),
					'server'    => array( 'server', __( 'Server', 'beyond-optimization' ) ),
					'analysis'  => array( 'search', __( 'Analysis', 'beyond-optimization' ) ),
					'originals' => array( 'shield', __( 'Originals', 'beyond-optimization' ) ),
				);
				foreach ( $tabs as $id => $tab ) :
					?>
					<button type="button" class="bo-tab" role="tab" id="bo-tab-<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>" aria-controls="bo-panel-<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo 'images' === $id ? 'true' : 'false'; ?>">
						<?php echo self::icon( $tab[0] ); // phpcs:ignore WordPress.Security.EscapeOutput ?><span><?php echo esc_html( $tab[1] ); ?></span>
					</button>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bo-form" id="bo-form">
				<input type="hidden" name="action" value="beyondopt_save">
				<input type="hidden" name="tab" id="bo-tab-field" value="images">
				<?php wp_nonce_field( 'beyondopt_save' ); ?>

				<section class="bo-panel" id="bo-panel-images" role="tabpanel" aria-labelledby="bo-tab-images">
					<div class="bo-grid">
						<div class="bo-card bo-card-field">
							<div class="bo-card-head">
								<span class="bo-icon"><?php echo self::icon( 'sliders' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
								<label for="bo-quality" class="bo-card-title"><?php esc_html_e( 'Quality', 'beyond-optimization' ); ?></label>
								<output id="bo-quality-out" class="bo-value"><?php echo (int) $s['quality']; ?></output>
							</div>
							<input type="range" id="bo-quality" name="s[quality]" min="40" max="100" step="1" value="<?php echo (int) $s['quality']; ?>" style="--v:<?php echo (int) round( ( $s['quality'] - 40 ) * 100 / 60 ); ?>%">
							<p class="bo-help"><?php esc_html_e( '75 passes PageSpeed with no visible difference. Higher = heavier files.', 'beyond-optimization' ); ?></p>
						</div>
						<div class="bo-card bo-card-field">
							<div class="bo-card-head">
								<span class="bo-icon"><?php echo self::icon( 'maximize' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
								<label for="bo-max" class="bo-card-title"><?php esc_html_e( 'Maximum size', 'beyond-optimization' ); ?></label>
							</div>
							<div class="bo-inline"><input type="number" id="bo-max" name="s[max_size]" min="0" step="10" value="<?php echo (int) $s['max_size']; ?>"> <span>px</span></div>
							<p class="bo-help"><?php esc_html_e( 'px per side, without distortion (0 = no limit)', 'beyond-optimization' ); ?></p>
						</div>
						<?php
						self::toggle( 'auto_upload', 'upload', __( 'Optimize new uploads', 'beyond-optimization' ), __( 'Every image uploaded to the media library is optimized right away.', 'beyond-optimization' ), $s );
						self::toggle( 'webp', 'image', __( 'Create WebP', 'beyond-optimization' ), __( 'Next to the original, with the same name: photo.jpg → photo.webp.', 'beyond-optimization' ), $s );
						self::toggle( 'serve_webp', 'globe', __( 'Show WebP on the site', 'beyond-optimization' ), __( 'The HTML points straight to the WebP. No JavaScript: a single download.', 'beyond-optimization' ), $s );
						self::toggle( 'extras', 'layers', __( 'Also images outside the media library', 'beyond-optimization' ), __( 'Slider Revolution, sizes created by the theme and similar. Only the WebP is created; the file itself is not touched.', 'beyond-optimization' ), $s );
						self::toggle( 'compress_original', 'archive', __( 'Also compress and resize the JPG/PNG', 'beyond-optimization' ), __( 'Off, the original is never touched and deactivating the plugin leaves the site as it was. On, the original goes to the backup folder and deactivating offers to put it back.', 'beyond-optimization' ), $s );
						self::toggle( 'png_lossless', 'diamond', __( 'Lossless PNG to WebP', 'beyond-optimization' ), __( 'For logos or graphics with fine edges. Heavier files.', 'beyond-optimization' ), $s );
						?>
						<div class="bo-card bo-card-field bo-span-2">
							<div class="bo-card-head">
								<span class="bo-icon"><?php echo self::icon( 'ban' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
								<label for="bo-exclude" class="bo-card-title"><?php esc_html_e( 'Exclude', 'beyond-optimization' ); ?></label>
							</div>
							<textarea id="bo-exclude" name="s[exclude]" rows="3" placeholder="logo.png&#10;my-slider"><?php echo esc_textarea( (string) $s['exclude'] ); ?></textarea>
							<p class="bo-help"><?php esc_html_e( 'One per line: part of a URL, file name or class. Those images stay as JPG/PNG and without lazy loading.', 'beyond-optimization' ); ?></p>
						</div>
					</div>
				</section>

				<section class="bo-panel" id="bo-panel-loading" role="tabpanel" aria-labelledby="bo-tab-loading" hidden>
					<div class="bo-grid">
						<?php
						self::toggle(
							'lazy',
							'hourglass',
							__( 'Lazy loading', 'beyond-optimization' ),
							__( 'Images below the fold load as they get close. The ones at the top load right away.', 'beyond-optimization' ),
							$s,
							'',
							self::number( 'lazy_skip', __( 'No lazy loading for the first', 'beyond-optimization' ), __( 'content images', 'beyond-optimization' ), $s )
						);
						self::toggle(
							'lazy_bg',
							'layout',
							__( 'Lazy loading for backgrounds', 'beyond-optimization' ),
							__( 'Section backgrounds (Elementor) and inline backgrounds, with a tiny script. The first sections load right away.', 'beyond-optimization' ),
							$s,
							'',
							self::number( 'lazy_bg_skip', __( 'No background lazy loading for the first', 'beyond-optimization' ), __( 'sections', 'beyond-optimization' ), $s )
						);
						self::toggle( 'lcp', 'bolt', __( 'Prioritize the main image', 'beyond-optimization' ), __( 'The first large image loads without lazy loading and with high priority, and the first section background (Elementor) is preloaded. Improves LCP.', 'beyond-optimization' ), $s );
						self::toggle( 'add_dimensions', 'ruler', __( 'Add width and height to images', 'beyond-optimization' ), __( 'Prevents layout shifts while loading (CLS). Check the site after turning it on.', 'beyond-optimization' ), $s );
						self::toggle( 'yt_facade', 'play', __( 'Lightweight YouTube videos', 'beyond-optimization' ), __( 'Embedded YouTube videos show their thumbnail with a play button; the player (about 1 MB of JavaScript each) loads only on click. Same size and position on the page.', 'beyond-optimization' ), $s );
						self::toggle( 'maps_facade', 'pin', __( 'Lightweight Google Maps', 'beyond-optimization' ), __( 'Embedded maps show a light placeholder with a pin; the map (about 1 MB) loads only on click. Same size and position on the page.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						self::toggle( 'font_swap', 'type', __( 'Text visible while fonts load', 'beyond-optimization' ), __( 'Adds font-display: swap to Google Fonts and to the fonts declared in the page, and connects to Google Fonts in advance. Text shows right away instead of staying invisible.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						?>
					</div>
				</section>

				<section class="bo-panel" id="bo-panel-cleanup" role="tabpanel" aria-labelledby="bo-tab-cleanup" hidden>
					<p class="bo-panel-intro"><?php esc_html_e( 'Files WordPress loads on every page that most sites never use. They only change the public site, never the admin.', 'beyond-optimization' ); ?></p>
					<div class="bo-grid">
						<?php
						self::toggle( 'no_emoji', 'smile', __( 'Remove the emoji script', 'beyond-optimization' ), __( 'Every current browser shows emoji on its own. Saves a script and its styles on every page.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						self::toggle( 'no_embeds', 'code', __( 'Remove embed discovery', 'beyond-optimization' ), __( 'YouTube and other embeds in your pages keep working. Other sites can no longer show your posts as embedded cards.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						self::toggle( 'no_jquery_migrate', 'package', __( 'Remove jQuery Migrate', 'beyond-optimization' ), __( 'A compatibility layer for old jQuery code. Check sliders, menus and forms after turning it on: very old themes may need it.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						self::toggle( 'no_dashicons', 'grid', __( 'Remove Dashicons for visitors', 'beyond-optimization' ), __( 'The admin icon font is no longer loaded for visitors who are not logged in. If the theme uses it, it still loads.', 'beyond-optimization' ), $s, __( 'New', 'beyond-optimization' ) );
						?>
						<?php
						ob_start();
						?>
						<div class="bo-sub-field">
							<label for="bo-css-async"><?php esc_html_e( 'Non-blocking CSS', 'beyond-optimization' ); ?></label>
							<textarea id="bo-css-async" name="s[css_async_list]" rows="2" placeholder="font-awesome"><?php echo esc_textarea( (string) $s['css_async_list'] ); ?></textarea>
							<p class="bo-help"><?php esc_html_e( 'One per line: part of the stylesheet URL or id. Only applied with the switch above turned on.', 'beyond-optimization' ); ?></p>
						</div>
						<?php
						$css_list = ob_get_clean();
						self::toggle( 'css_async', 'file', __( 'Load CSS without blocking', 'beyond-optimization' ), __( 'The listed stylesheets do not hold back the page. Only for CSS that is not visible at the top (footer icons, for example): check the site after turning it on.', 'beyond-optimization' ), $s, '', $css_list, true );
						?>
					</div>
				</section>

				<section class="bo-panel" id="bo-panel-server" role="tabpanel" aria-labelledby="bo-tab-server" hidden>
					<div class="bo-grid">
						<?php
						self::toggle( 'cache_static', 'clock', __( 'Long browser caching', 'beyond-optimization' ), __( 'CSS, JS, images and fonts stay in the visitor\'s browser for one year (some hosts send only days). Goes in the root .htaccess and tests itself.', 'beyond-optimization' ), $s, '', '', false, self::badge( $cache, 'cache' ) );
						self::toggle( 'htaccess', 'server', __( '.htaccess fallback', 'beyond-optimization' ), __( 'For backgrounds inside CSS files (Elementor). Only in uploads.', 'beyond-optimization' ), $s, '', '', false, self::badge( $test, 'htaccess' ) );
						?>
					</div>
				</section>

				<div class="bo-savebar" id="bo-savebar">
					<span class="bo-savebar-text"><?php esc_html_e( 'Changes apply to the whole site when saved.', 'beyond-optimization' ); ?></span>
					<button type="submit" class="bo-btn bo-btn-primary"><?php esc_html_e( 'Save', 'beyond-optimization' ); ?></button>
				</div>
			</form>

			<section class="bo-panel" id="bo-panel-analysis" role="tabpanel" aria-labelledby="bo-tab-analysis" hidden>
				<div class="bo-card bo-scan">
					<div class="bo-card-head">
						<span class="bo-icon"><?php echo self::icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="bo-card-title"><?php esc_html_e( 'Images larger than they are shown', 'beyond-optimization' ); ?></span>
						<span class="bo-badge bo-badge-new"><?php esc_html_e( 'New', 'beyond-optimization' ); ?></span>
					</div>
					<p class="bo-help"><?php esc_html_e( 'Opens a page of this site below, scrolls through it and compares each image with the space it takes on screen. It is the "Properly size images" warning in PageSpeed. Nothing is changed.', 'beyond-optimization' ); ?></p>
					<div class="bo-scan-form">
						<input type="url" id="bo-scan-url" value="<?php echo esc_url( home_url( '/' ) ); ?>" aria-label="<?php esc_attr_e( 'Page to check', 'beyond-optimization' ); ?>">
						<div class="bo-segment" role="radiogroup" aria-label="<?php esc_attr_e( 'Device', 'beyond-optimization' ); ?>">
							<label><input type="radio" name="bo-device" value="mobile" checked><span><?php esc_html_e( 'Mobile', 'beyond-optimization' ); ?></span></label>
							<label><input type="radio" name="bo-device" value="desktop"><span><?php esc_html_e( 'Desktop', 'beyond-optimization' ); ?></span></label>
						</div>
						<button type="button" class="bo-btn bo-btn-primary" id="bo-scan-start"><?php esc_html_e( 'Check page', 'beyond-optimization' ); ?></button>
					</div>
					<p class="bo-status" id="bo-scan-status" aria-live="polite"></p>
					<div class="bo-scan-stage" id="bo-scan-stage" hidden>
						<div class="bo-scan-frame" id="bo-scan-frame"></div>
					</div>
					<div class="bo-scan-results" id="bo-scan-results"></div>
				</div>

				<?php $heavy = self::heaviest( 6 ); ?>
				<?php if ( $heavy ) : ?>
					<div class="bo-card">
						<div class="bo-card-head">
							<span class="bo-icon"><?php echo self::icon( 'trophy' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
							<span class="bo-card-title"><?php esc_html_e( 'Biggest savings', 'beyond-optimization' ); ?></span>
						</div>
						<ul class="bo-list">
							<?php foreach ( $heavy as $row ) : ?>
								<li>
									<span class="bo-thumb"><?php if ( $row['thumb'] ) : ?><img src="<?php echo esc_url( $row['thumb'] ); ?>" alt="" loading="lazy"><?php endif; ?></span>
									<span class="bo-list-main">
										<a href="<?php echo esc_url( $row['edit'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
										<small><?php echo esc_html( size_format( $row['before'], 1 ) . ' → ' . size_format( $row['after'], 1 ) ); ?></small>
									</span>
									<strong class="bo-pill-ok">−<?php echo (int) $row['pct']; ?>%</strong>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
			</section>

			<section class="bo-panel" id="bo-panel-originals" role="tabpanel" aria-labelledby="bo-tab-originals" hidden>
				<div class="bo-card">
					<div class="bo-card-head">
						<span class="bo-icon"><?php echo self::icon( 'shield' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<span class="bo-card-title">
							<?php
							if ( $modified ) {
								/* translators: %s: number of images. */
								echo esc_html( sprintf( _n( '%s with its original in the backup folder', '%s with their original in the backup folder', $modified, 'beyond-optimization' ), number_format_i18n( $modified ) ) );
							} else {
								esc_html_e( 'Untouched: the plugin has not modified them', 'beyond-optimization' );
							}
							?>
						</span>
					</div>
					<?php if ( $modified ) : ?>
						<p class="bo-help">
							<?php
							printf(
								/* translators: 1: number of images, 2: backup folder path wrapped in <code>. */
								esc_html( _n( '%1$s image has a compressed JPG/PNG; its original is intact in %2$s, with the same folders. The rest keep their original in place.', '%1$s images have a compressed JPG/PNG; their originals are intact in %2$s, with the same folders. The rest keep their original in place.', $modified, 'beyond-optimization' ) ),
								esc_html( number_format_i18n( $modified ) ),
								'<code>uploads/' . esc_html( BEYONDOPT_BACKUP_DIRNAME ) . '/</code>'
							);
							?>
						</p>
					<?php else : ?>
						<p class="bo-help"><?php esc_html_e( 'The JPG/PNG files are exactly as they were: the plugin only creates the WebP next to them. If it is deactivated, the site shows the originals again right away.', 'beyond-optimization' ); ?></p>
					<?php endif; ?>
					<p class="bo-help">
						<?php
						printf(
							/* translators: %s: link to the media library in list mode. */
							esc_html__( 'For a single image: %s, Optimization column.', 'beyond-optimization' ),
							'<a href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">' . esc_html__( 'Media library in list view', 'beyond-optimization' ) . '</a>'
						);
						?>
					</p>
					<p><button type="button" class="bo-btn bo-btn-danger" id="bo-restore" data-modified="<?php echo (int) $modified; ?>" <?php disabled( 0 === $st['done'] + $st['errors'] ); ?>><?php echo $modified ? esc_html__( 'Restore the originals of all images', 'beyond-optimization' ) : esc_html__( 'Remove the optimization from all images', 'beyond-optimization' ); ?></button></p>
				</div>
			</section>
			<?php BeyondOpt_Credit::render(); ?>
		</div>
		<?php
	}

	/**
	 * Stat tile in the header.
	 */
	private static function tile( $icon, $label, $value, $foot ) {
		?>
		<div class="bo-glass bo-tile">
			<span class="bo-tile-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
			<span class="bo-tile-label"><?php echo esc_html( $label ); ?></span>
			<strong class="bo-tile-value"><?php echo esc_html( $value ); ?></strong>
			<?php if ( '' !== $foot ) : ?><span class="bo-tile-foot"><?php echo esc_html( $foot ); ?></span><?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Setting card with a switch.
	 *
	 * @param string $key   Setting key.
	 * @param string $icon  Icon name (see icon()).
	 * @param string $label Title.
	 * @param string $help  Explanation.
	 * @param array  $s     Current settings.
	 * @param string $tag   Optional small label next to the title ("New").
	 * @param string $extra Optional HTML shown under the help text (already escaped).
	 * @param bool   $wide  Span both columns.
	 * @param string $badge Optional status badge HTML (already escaped).
	 */
	private static function toggle( $key, $icon, $label, $help, $s, $tag = '', $extra = '', $wide = false, $badge = '' ) {
		$on    = ! empty( $s[ $key ] );
		$other = isset( self::$handled[ $key ] ) ? self::$handled[ $key ] : '';
		?>
		<div class="bo-card bo-setting<?php echo $on && '' === $other ? ' is-on' : ''; ?><?php echo '' !== $other ? ' is-handled' : ''; ?><?php echo $wide ? ' bo-span-2' : ''; ?>">
			<label class="bo-card-head bo-toggle">
				<span class="bo-icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				<span class="bo-card-title"><?php echo esc_html( $label ); ?><?php if ( '' !== $tag ) : ?> <span class="bo-badge bo-badge-new"><?php echo esc_html( $tag ); ?></span><?php endif; ?></span>
				<?php if ( '' !== $other ) : ?>
					<?php // The switch is locked; the saved value travels in a hidden field so it comes back if the other plugin turns it off. ?>
					<input type="hidden" name="s[<?php echo esc_attr( $key ); ?>]" value="<?php echo $on ? '1' : '0'; ?>">
					<input type="checkbox" disabled aria-describedby="bo-handled-<?php echo esc_attr( $key ); ?>">
				<?php else : ?>
					<input type="checkbox" name="s[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $on ); ?>>
				<?php endif; ?>
				<span class="bo-switch" aria-hidden="true"></span>
			</label>
			<p class="bo-help"><?php echo esc_html( $help ); ?></p>
			<?php if ( '' !== $other ) : ?>
				<span class="bo-badge bo-badge-handled" id="bo-handled-<?php echo esc_attr( $key ); ?>"><i></i>
					<?php
					/* translators: %s: plugin name (LiteSpeed Cache or WP Rocket). */
					echo esc_html( sprintf( __( '%s already does this, so this switch is paused. Turn it off there to use this one instead.', 'beyond-optimization' ), $other ) );
					?>
				</span>
			<?php endif; ?>
			<?php echo $badge; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</div>
		<?php
	}

	/**
	 * Small number field inside a setting card. Returns HTML.
	 */
	private static function number( $key, $before, $after, $s ) {
		return '<div class="bo-sub-field bo-inline"><label for="bo-' . esc_attr( $key ) . '">' . esc_html( $before ) . '</label>'
			. '<input type="number" id="bo-' . esc_attr( $key ) . '" name="s[' . esc_attr( $key ) . ']" min="0" max="20" value="' . (int) $s[ $key ] . '">'
			. '<span>' . esc_html( $after ) . '</span></div>';
	}

	/**
	 * Status badge for the self-tests (.htaccess fallback and browser caching). Returns HTML.
	 */
	private static function badge( $test, $which ) {
		if ( ! $test || empty( $test['status'] ) ) {
			return '';
		}
		$map = array(
			'ok'            => array( 'ok', __( 'Tested: it works.', 'beyond-optimization' ) ),
			'no_effect'     => array( 'warn', __( 'Tested: the server does not apply it (no effect on the site).', 'beyond-optimization' ) ),
			'failed'        => array( 'bad', __( 'The test failed and the rule removed itself.', 'beyond-optimization' ) ),
			'untested'      => array( 'idle', 'htaccess' === $which ? __( 'It will be tested when the first image is optimized.', 'beyond-optimization' ) : __( 'It could not be tested.', 'beyond-optimization' ) ),
			'no_permission' => array( 'bad', __( 'The root .htaccess cannot be written.', 'beyond-optimization' ) ),
		);
		if ( ! isset( $map[ $test['status'] ] ) ) {
			return '';
		}
		return '<span class="bo-badge bo-badge-' . esc_attr( $map[ $test['status'] ][0] ) . '"><i></i>' . esc_html( $map[ $test['status'] ][1] ) . '</span>';
	}

	/**
	 * Library images with the largest savings.
	 */
	private static function heaviest( $limit ) {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT b.post_id, CAST(b.meta_value AS UNSIGNED) AS before_bytes, CAST(a.meta_value AS UNSIGNED) AS after_bytes
				FROM {$wpdb->postmeta} b
				INNER JOIN {$wpdb->postmeta} a ON a.post_id = b.post_id AND a.meta_key = %s
				WHERE b.meta_key = %s AND CAST(b.meta_value AS UNSIGNED) > CAST(a.meta_value AS UNSIGNED)
				ORDER BY (CAST(b.meta_value AS UNSIGNED) - CAST(a.meta_value AS UNSIGNED)) DESC
				LIMIT %d",
				BeyondOpt_Optimizer::META_AFTER,
				BeyondOpt_Optimizer::META_BEFORE,
				$limit
			)
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$id     = (int) $row->post_id;
			$before = (int) $row->before_bytes;
			$after  = (int) $row->after_bytes;
			$title  = get_the_title( $id );
			$out[]  = array(
				'title'  => '' !== $title ? $title : wp_basename( (string) get_attached_file( $id ) ),
				'thumb'  => wp_get_attachment_image_url( $id, 'thumbnail' ),
				'edit'   => get_edit_post_link( $id, 'raw' ),
				'before' => $before,
				'after'  => $after,
				'pct'    => $before > 0 ? (int) round( ( 1 - $after / $before ) * 100 ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Inline SVG icons (24×24, stroke). Returns HTML.
	 */
	private static function icon( $name ) {
		$paths = array(
			'bolt'      => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
			'check'     => '<path d="m5 12 5 5 9-10"/>',
			'download'  => '<path d="M12 3v12m0 0-5-5m5 5 5-5M5 21h14"/>',
			'image'     => '<rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="m21 16-5-5-9 9"/>',
			'gauge'     => '<path d="M12 14l4-4"/><path d="M3.5 18a9 9 0 1 1 17 0"/>',
			'shield'    => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
			'sparkles'  => '<path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
			'server'    => '<rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
			'search'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
			'sliders'   => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
			'maximize'  => '<path d="M8 3H3v5M16 3h5v5M8 21H3v-5M16 21h5v-5"/>',
			'upload'    => '<path d="M12 16V4m0 0-5 5m5-5 5 5M5 20h14"/>',
			'globe'     => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9s1.3-6.3 3.8-9z"/>',
			'layers'    => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
			'archive'   => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9M10 13h4"/>',
			'diamond'   => '<path d="M6 3h12l3 6-9 12L3 9z"/><path d="M3 9h18"/>',
			'ban'       => '<circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/>',
			'hourglass' => '<path d="M6 3h12M6 21h12M7 3c0 5 10 5 10 9s-10 4-10 9M17 3c0 5-10 5-10 9s10 4 10 9"/>',
			'layout'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 9v12"/>',
			'ruler'     => '<path d="m3 17 14-14 4 4L7 21z"/><path d="m7 13 2 2M10 10l2 2M13 7l2 2"/>',
			'play'      => '<rect x="2" y="5" width="20" height="14" rx="4"/><path d="m10 9 5 3-5 3z"/>',
			'pin'       => '<path d="M12 21s7-6.3 7-12a7 7 0 0 0-14 0c0 5.7 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
			'type'      => '<path d="M4 7V5h16v2M9 19h6M12 5v14"/>',
			'smile'     => '<circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 0 0 7 0M9 9.5h.01M15 9.5h.01"/>',
			'code'      => '<path d="m8 8-5 4 5 4M16 8l5 4-5 4M14 4l-4 16"/>',
			'package'   => '<path d="m12 3 8 4.5v9L12 21l-8-4.5v-9z"/><path d="m4 7.5 8 4.5 8-4.5M12 12v9"/>',
			'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
			'file'      => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
			'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'trophy'    => '<path d="M8 4h8v5a4 4 0 0 1-8 0zM8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8 21h8M9 17h6"/>',
		);
		$path = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['bolt'];
		return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg>';
	}

	/* ------------------------------------------------------------------ */
	/* Deactivation dialog                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * On the Plugins screen, the "Deactivate" link opens a dialog asking what to do with the
	 * images. Only when there are optimized images. Deactivating through WP-CLI or FTP asks
	 * nothing (which is why the default mode never touches the originals).
	 */
	private static function deactivate_assets() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$stats = BeyondOpt_Batch::stats();
		if ( 0 === $stats['optimized'] ) {
			return;
		}
		$modified = BeyondOpt_Optimizer::modified_count();
		wp_enqueue_style( 'beyondopt-admin', BEYONDOPT_URL . 'assets/css/admin.css', array(), BEYONDOPT_VERSION );
		wp_enqueue_script( 'beyondopt-deactivate', BEYONDOPT_URL . 'assets/js/deactivate.js', array(), BEYONDOPT_VERSION, true );
		wp_localize_script(
			'beyondopt-deactivate',
			'BeyondOptDeactivate',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'beyondopt' ),
				'plugin'    => plugin_basename( BEYONDOPT_FILE ),
				'optimized' => $stats['optimized'],
				'modified'  => $modified,
				'pause'     => 1500,
				'strings'   => array(
					'title'                  => __( 'What should happen to the images?', 'beyond-optimization' ),
					/* translators: %s: number of images. */
					'modified_text'          => sprintf( _n( '%s image has a compressed JPG/PNG. Its original is saved in the backup folder.', '%s images have a compressed JPG/PNG. Their originals are saved in the backup folder.', $modified, 'beyond-optimization' ), number_format_i18n( $modified ) ),
					'restore_and_deactivate' => __( 'Restore the originals and deactivate', 'beyond-optimization' ),
					'keep_and_deactivate'    => __( 'Keep them optimized and deactivate', 'beyond-optimization' ),
					'untouched_text'         => __( 'The originals were never touched: after deactivating, the site shows them exactly as before. The WebP files stay on the server unused, unless you delete them.', 'beyond-optimization' ),
					'deactivate_keep_webp'   => __( 'Deactivate and keep the WebP files', 'beyond-optimization' ),
					'delete_webp'            => __( 'Delete the WebP files and deactivate', 'beyond-optimization' ),
					'cancel'                 => __( 'Cancel', 'beyond-optimization' ),
					'restoring'              => __( 'Restoring…', 'beyond-optimization' ),
					'unexpected'             => __( 'unexpected response', 'beyond-optimization' ),
					'waiting'                => __( 'Waiting for a running batch to finish…', 'beyond-optimization' ),
					'deactivating'           => __( 'Done. Deactivating…', 'beyond-optimization' ),
					/* translators: 1: images restored so far, 2: total images. */
					'progress'               => __( 'Restoring… %1$d of %2$d', 'beyond-optimization' ),
					/* translators: %s: error message. */
					'stopped'                => __( 'Stopped (%s). The plugin was not deactivated.', 'beyond-optimization' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'beyond-optimization' ) );
		}
		check_admin_referer( 'beyondopt_save' );
		$input = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		BeyondOpt_Settings::save( $input );
		BeyondOpt_Optimizer::purge_caches();
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$url = self::page_url( array( 'beyondopt' => 'saved' ) );
		if ( in_array( $tab, array( 'images', 'loading', 'cleanup', 'server' ), true ) ) {
			$url .= '#' . $tab;
		}
		wp_safe_redirect( $url );
		exit;
	}

	public static function retry() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'beyond-optimization' ) );
		}
		check_admin_referer( 'beyondopt_retry' );
		BeyondOpt_Optimizer::reset_errors();
		BeyondOpt_Extras::reset_errors();
		wp_safe_redirect( self::page_url( array( 'beyondopt' => 'retry' ) ) );
		exit;
	}

	/**
	 * Optimize or restore a single image from the media library.
	 */
	public static function one() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$op = isset( $_GET['op'] ) ? sanitize_key( $_GET['op'] ) : '';
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'beyond-optimization' ) );
		}
		check_admin_referer( 'beyondopt_one_' . $id );

		if ( 'restore' === $op ) {
			BeyondOpt_Optimizer::restore( $id );
		} else {
			delete_post_meta( $id, BeyondOpt_Optimizer::META_STATUS );
			BeyondOpt_Optimizer::optimize( $id );
		}
		BeyondOpt_Optimizer::purge_caches();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'upload.php?mode=list' ) );
		exit;
	}

	/**
	 * One optimization batch (~15 s). Turns the background job on in case the tab is closed.
	 */
	public static function ajax_batch() {
		self::ajax_guard();
		BeyondOpt_Batch::start_background();
		$r = BeyondOpt_Batch::run( 15, 10 );
		wp_send_json_success( self::payload( BeyondOpt_Batch::stats(), $r ) );
	}

	/**
	 * One restore batch (~15 s).
	 */
	public static function ajax_restore() {
		self::ajax_guard();
		$r = BeyondOpt_Batch::restore( 15, 25 );
		wp_send_json_success( self::payload( BeyondOpt_Batch::stats(), $r ) );
	}

	/**
	 * Pause: turns the background job off. The running batch finishes normally.
	 */
	public static function ajax_pause() {
		self::ajax_guard();
		BeyondOpt_Batch::stop();
		wp_send_json_success( array( 'paused' => true ) );
	}

	private static function ajax_guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'beyond-optimization' ) ), 403 );
		}
		check_ajax_referer( 'beyondopt', 'nonce' );
	}

	private static function payload( $stats, $r ) {
		unset( $stats['library'], $stats['extras'] );
		return array(
			'processed' => $r['processed'],
			'finished'  => $r['finished'],
			'busy'      => $r['busy'],
			'errors'    => array_map( 'wp_strip_all_tags', array_slice( $r['errors'], 0, 5 ) ),
			'stats'     => $stats,
			'text'      => array(
				'done'   => number_format_i18n( $stats['done'] ),
				'total'  => number_format_i18n( $stats['total'] ),
				'before' => size_format( $stats['before'], 1 ),
				'after'  => size_format( $stats['after'], 1 ),
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Media library column                                                */
	/* ------------------------------------------------------------------ */

	public static function column( $columns ) {
		$columns['beyondopt'] = __( 'Optimization', 'beyond-optimization' );
		return $columns;
	}

	public static function column_content( $column, $id ) {
		if ( 'beyondopt' !== $column ) {
			return;
		}
		if ( ! in_array( get_post_mime_type( $id ), BeyondOpt_Optimizer::$mimes, true ) ) {
			echo '<span class="bo-muted">—</span>';
			return;
		}

		$status = get_post_meta( $id, BeyondOpt_Optimizer::META_STATUS, true );
		$link   = function ( $op, $label ) use ( $id ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=beyondopt_one&op=' . $op . '&id=' . $id ), 'beyondopt_one_' . $id );
			return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		};

		if ( BeyondOpt_Optimizer::STATUS_OPTIMIZED === $status || BeyondOpt_Optimizer::STATUS_UNCHANGED === $status ) {
			$before = (int) get_post_meta( $id, BeyondOpt_Optimizer::META_BEFORE, true );
			$after  = (int) get_post_meta( $id, BeyondOpt_Optimizer::META_AFTER, true );
			$record = get_post_meta( $id, BeyondOpt_Optimizer::META, true );
			$webp   = false;
			if ( is_array( $record ) && ! empty( $record['archivos'] ) ) {
				foreach ( $record['archivos'] as $entry ) {
					if ( ! empty( $entry['webp'] ) ) {
						$webp = true;
						break;
					}
				}
			}
			$pct = $before > 0 ? (int) round( ( 1 - $after / $before ) * 100 ) : 0;
			echo '<strong class="bo-ok">' . ( $pct > 0 ? '−' . (int) $pct . '%' : esc_html__( 'No change', 'beyond-optimization' ) ) . '</strong>';
			echo '<br><span class="bo-muted">' . esc_html( size_format( $before, 1 ) . ' → ' . size_format( $after, 1 ) ) . ( $webp ? ' · WebP' : '' ) . '</span>';
			echo '<br>' . $link( 'restore', __( 'Restore', 'beyond-optimization' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( BeyondOpt_Optimizer::STATUS_ERROR === $status ) {
			$error = (string) get_post_meta( $id, BeyondOpt_Optimizer::META_ERROR, true );
			echo '<span class="bo-bad" title="' . esc_attr( $error ) . '">' . esc_html__( 'Error', 'beyond-optimization' ) . '</span><br>' . $link( 'optimize', __( 'Retry', 'beyond-optimization' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		} else {
			echo $link( 'optimize', __( 'Optimize', 'beyond-optimization' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
}
