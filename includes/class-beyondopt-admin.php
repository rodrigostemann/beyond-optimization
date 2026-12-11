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
		$s = BeyondOpt_Settings::get();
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
		$excluded = count( BeyondOpt_Settings::exclusions() );

		/* translators: %d: quality from 40 to 100. */
		$summary = array( sprintf( __( 'Quality %d', 'beyond-optimization' ), $s['quality'] ) );
		/* translators: %d: maximum size in pixels. */
		$summary[] = $s['max_size'] ? sprintf( __( 'Max. %d px', 'beyond-optimization' ), $s['max_size'] ) : __( 'No maximum size', 'beyond-optimization' );
		$summary[] = $s['webp'] ? 'WebP' : __( 'No WebP', 'beyond-optimization' );
		if ( $s['lazy'] ) {
			$summary[] = 'Lazy';
		}
		$extras = array_filter(
			array(
				$s['add_dimensions'] ? __( 'dimensions', 'beyond-optimization' ) : '',
				$s['lcp'] ? 'LCP' : '',
				$s['yt_facade'] ? 'YouTube' : '',
				$s['compress_original'] ? __( 'compresses the original', 'beyond-optimization' ) : '',
				/* translators: %d: number of exclusions. */
				$excluded ? sprintf( _n( '%d excluded', '%d excluded', $excluded, 'beyond-optimization' ), $excluded ) : '',
			)
		);
		if ( $extras ) {
			$summary[] = '+ ' . implode( ', ', $extras );
		}
		?>
		<div class="wrap beyondopt">
			<div class="bo-head">
				<h1>Beyond Optimization</h1>
				<span class="bo-chip <?php echo $webp ? '' : 'bo-chip-bad'; ?>">
					<?php echo esc_html( $lib ? ucfirst( $lib ) : __( 'No image library', 'beyond-optimization' ) ); ?> · <?php echo $webp ? 'WebP' : esc_html__( 'no WebP', 'beyond-optimization' ); ?>
				</span>
			</div>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="bo-flash"><?php esc_html_e( 'Settings saved.', 'beyond-optimization' ); ?></div>
			<?php elseif ( 'retry' === $notice ) : ?>
				<div class="bo-flash"><?php esc_html_e( 'The images with errors are pending again.', 'beyond-optimization' ); ?></div>
			<?php endif; ?>

			<?php foreach ( $notes as $note ) : ?>
				<div class="bo-note bo-note-<?php echo esc_attr( $note['level'] ); ?>"><?php echo esc_html( $note['text'] ); ?></div>
			<?php endforeach; ?>

			<section class="bo-card bo-hero">
				<div class="bo-ring" style="--p:<?php echo (int) $st['percent']; ?>">
					<span id="bo-pct"><?php echo (int) $st['percent']; ?>%</span>
				</div>
				<div class="bo-hero-body">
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
						<p class="bo-muted">
							<?php
							/* translators: %s: number of images outside the media library. */
							echo esc_html( sprintf( __( 'Includes %s outside the media library (sliders, theme).', 'beyond-optimization' ), number_format_i18n( $st['extras']['total'] ) ) );
							?>
						</p>
					<?php endif; ?>

					<div class="bo-actions">
						<button type="button" class="button button-primary bo-main" id="bo-start" data-pending="<?php echo (int) $pending; ?>" <?php disabled( 0 === $pending || '' === $lib ); ?>>
							<?php
							echo $pending
								/* translators: %s: number of pending images. */
								? esc_html( sprintf( _n( 'Optimize %s image', 'Optimize %s images', $pending, 'beyond-optimization' ), number_format_i18n( $pending ) ) )
								: esc_html__( 'All optimized', 'beyond-optimization' );
							?>
						</button>
						<button type="button" class="button bo-ghost" id="bo-pause" hidden><?php esc_html_e( 'Pause', 'beyond-optimization' ); ?></button>
					</div>

					<div class="bo-progress" id="bo-progress" hidden>
						<div class="bo-bar"><span id="bo-bar"></span></div>
						<p class="bo-status" id="bo-status"></p>
					</div>

					<?php if ( $st['errors'] ) : ?>
						<p class="bo-muted" id="bo-errors">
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
			</section>

			<details class="bo-card bo-details">
				<summary><span class="bo-summary-title"><?php esc_html_e( 'Settings', 'beyond-optimization' ); ?></span><span class="bo-summary-meta"><?php echo esc_html( implode( ' · ', $summary ) ); ?></span></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bo-form">
					<input type="hidden" name="action" value="beyondopt_save">
					<?php wp_nonce_field( 'beyondopt_save' ); ?>

					<div class="bo-field">
						<label for="bo-quality"><?php esc_html_e( 'Quality', 'beyond-optimization' ); ?> <output id="bo-quality-out"><?php echo (int) $s['quality']; ?></output></label>
						<input type="range" id="bo-quality" name="s[quality]" min="40" max="100" step="1" value="<?php echo (int) $s['quality']; ?>">
						<p class="bo-help"><?php esc_html_e( '75 passes PageSpeed with no visible difference. Higher = heavier files.', 'beyond-optimization' ); ?></p>
					</div>

					<div class="bo-field">
						<label for="bo-max"><?php esc_html_e( 'Maximum size', 'beyond-optimization' ); ?></label>
						<div class="bo-inline"><input type="number" id="bo-max" name="s[max_size]" min="0" step="10" value="<?php echo (int) $s['max_size']; ?>"> <span><?php esc_html_e( 'px per side, without distortion (0 = no limit)', 'beyond-optimization' ); ?></span></div>
					</div>

					<?php
					self::toggle( 'auto_upload', __( 'Optimize new uploads', 'beyond-optimization' ), '', $s );
					self::toggle( 'webp', __( 'Create WebP', 'beyond-optimization' ), __( 'Next to the original, with the same name: photo.jpg → photo.webp.', 'beyond-optimization' ), $s );
					self::toggle( 'serve_webp', __( 'Show WebP on the site', 'beyond-optimization' ), __( 'The HTML points straight to the WebP. No JavaScript: a single download.', 'beyond-optimization' ), $s );
					self::toggle( 'lazy', __( 'Lazy loading', 'beyond-optimization' ), __( 'Images below the fold load as they get close. The ones at the top load right away.', 'beyond-optimization' ), $s );
					?>

					<details class="bo-more">
						<summary><?php esc_html_e( 'More options', 'beyond-optimization' ); ?></summary>
						<div class="bo-field bo-field-inline">
							<label for="bo-lazy-skip"><?php esc_html_e( 'No lazy loading for the first', 'beyond-optimization' ); ?></label>
							<div class="bo-inline"><input type="number" id="bo-lazy-skip" name="s[lazy_skip]" min="0" max="20" value="<?php echo (int) $s['lazy_skip']; ?>"> <span><?php esc_html_e( 'content images (the header never gets lazy loading). Raise it if there is a large slider at the top.', 'beyond-optimization' ); ?></span></div>
						</div>
						<?php
						self::toggle( 'lazy_bg', __( 'Lazy loading for backgrounds', 'beyond-optimization' ), __( 'Section backgrounds (Elementor) and inline backgrounds, with a tiny script. The first sections load right away.', 'beyond-optimization' ), $s );
						?>
						<div class="bo-field bo-field-inline">
							<label for="bo-lazy-bg-skip"><?php esc_html_e( 'No background lazy loading for the first', 'beyond-optimization' ); ?></label>
							<div class="bo-inline"><input type="number" id="bo-lazy-bg-skip" name="s[lazy_bg_skip]" min="0" max="20" value="<?php echo (int) $s['lazy_bg_skip']; ?>"> <span><?php esc_html_e( 'sections (the hero or top slider must be among them).', 'beyond-optimization' ); ?></span></div>
						</div>
						<?php
						self::toggle( 'extras', __( 'Also images outside the media library', 'beyond-optimization' ), __( 'Slider Revolution, sizes created by the theme and similar. Only the WebP is created; the file itself is not touched.', 'beyond-optimization' ), $s );
						self::toggle( 'compress_original', __( 'Also compress and resize the JPG/PNG', 'beyond-optimization' ), __( 'Off, the original is never touched and deactivating the plugin leaves the site as it was. On, the original goes to the backup folder and deactivating offers to put it back.', 'beyond-optimization' ), $s );
						self::toggle( 'png_lossless', __( 'Lossless PNG to WebP', 'beyond-optimization' ), __( 'For logos or graphics with fine edges. Heavier files.', 'beyond-optimization' ), $s );
						self::toggle( 'htaccess', __( '.htaccess fallback', 'beyond-optimization' ), __( 'For backgrounds inside CSS files (Elementor). Only in uploads.', 'beyond-optimization' ) . self::test_text( $test ), $s );
						self::toggle( 'add_dimensions', __( 'Add width and height to images', 'beyond-optimization' ), __( 'Prevents layout shifts while loading (CLS). Check the site after turning it on.', 'beyond-optimization' ), $s );
						self::toggle( 'lcp', __( 'Prioritize the main image', 'beyond-optimization' ), __( 'The first large image loads without lazy loading and with high priority, and the first section background (Elementor) is preloaded. Improves LCP.', 'beyond-optimization' ), $s );
						self::toggle( 'yt_facade', __( 'Lightweight YouTube videos', 'beyond-optimization' ), __( 'Embedded YouTube videos show their thumbnail with a play button; the player (about 1 MB of JavaScript each) loads only on click. Same size and position on the page.', 'beyond-optimization' ), $s );
						?>
						<div class="bo-field">
							<label for="bo-exclude"><?php esc_html_e( 'Exclude', 'beyond-optimization' ); ?></label>
							<textarea id="bo-exclude" name="s[exclude]" rows="3" placeholder="logo.png&#10;my-slider"><?php echo esc_textarea( (string) $s['exclude'] ); ?></textarea>
							<p class="bo-help"><?php esc_html_e( 'One per line: part of a URL, file name or class. Those images stay as JPG/PNG and without lazy loading.', 'beyond-optimization' ); ?></p>
						</div>
						<?php
						self::toggle( 'cache_static', __( 'Long browser caching', 'beyond-optimization' ), __( 'CSS, JS, images and fonts stay in the visitor\'s browser for one year (some hosts send only days). Goes in the root .htaccess and tests itself.', 'beyond-optimization' ) . self::cache_text( $cache ), $s );
						self::toggle( 'css_async', __( 'Load CSS without blocking', 'beyond-optimization' ), __( 'The listed stylesheets do not hold back the page. Only for CSS that is not visible at the top (footer icons, for example): check the site after turning it on.', 'beyond-optimization' ), $s );
						?>
						<div class="bo-field">
							<label for="bo-css-async"><?php esc_html_e( 'Non-blocking CSS', 'beyond-optimization' ); ?></label>
							<textarea id="bo-css-async" name="s[css_async_list]" rows="2" placeholder="font-awesome"><?php echo esc_textarea( (string) $s['css_async_list'] ); ?></textarea>
							<p class="bo-help"><?php esc_html_e( 'One per line: part of the stylesheet URL or id. Only applied with the switch above turned on.', 'beyond-optimization' ); ?></p>
						</div>
					</details>

					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'beyond-optimization' ); ?></button></p>
				</form>
			</details>

			<details class="bo-card bo-details">
				<summary><span class="bo-summary-title"><?php esc_html_e( 'Originals', 'beyond-optimization' ); ?></span><span class="bo-summary-meta">
					<?php
					if ( $modified ) {
						/* translators: %s: number of images. */
						echo esc_html( sprintf( _n( '%s with its original in the backup folder', '%s with their original in the backup folder', $modified, 'beyond-optimization' ), number_format_i18n( $modified ) ) );
					} else {
						esc_html_e( 'Untouched: the plugin has not modified them', 'beyond-optimization' );
					}
					?>
				</span></summary>
				<div class="bo-form">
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
					<p><button type="button" class="button bo-danger" id="bo-restore" data-modified="<?php echo (int) $modified; ?>" <?php disabled( 0 === $st['done'] + $st['errors'] ); ?>><?php echo $modified ? esc_html__( 'Restore the originals of all images', 'beyond-optimization' ) : esc_html__( 'Remove the optimization from all images', 'beyond-optimization' ); ?></button></p>
				</div>
			</details>
		</div>
		<?php
	}

	private static function toggle( $key, $label, $help, $s ) {
		?>
		<label class="bo-toggle">
			<input type="checkbox" name="s[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $s[ $key ] ) ); ?>>
			<span class="bo-switch" aria-hidden="true"></span>
			<span class="bo-toggle-text"><?php echo esc_html( $label ); ?>
				<?php if ( $help ) : ?><small><?php echo esc_html( $help ); ?></small><?php endif; ?>
			</span>
		</label>
		<?php
	}

	private static function cache_text( $test ) {
		if ( ! $test ) {
			return '';
		}
		$map = array(
			'ok'            => __( 'Tested: it works.', 'beyond-optimization' ),
			'no_effect'     => __( 'Tested: the server does not apply it (no effect on the site).', 'beyond-optimization' ),
			'failed'        => __( 'The test failed and the rule removed itself.', 'beyond-optimization' ),
			'untested'      => __( 'It could not be tested.', 'beyond-optimization' ),
			'no_permission' => __( 'The root .htaccess cannot be written.', 'beyond-optimization' ),
		);
		return isset( $map[ $test['status'] ] ) ? ' ' . $map[ $test['status'] ] : '';
	}

	private static function test_text( $test ) {
		if ( ! $test ) {
			return '';
		}
		$map = array(
			'ok'        => __( 'Tested: it works.', 'beyond-optimization' ),
			'no_effect' => __( 'Tested: the server does not apply it (no effect on the site).', 'beyond-optimization' ),
			'failed'    => __( 'The test failed and the rule removed itself.', 'beyond-optimization' ),
			'untested'  => __( 'It will be tested when the first image is optimized.', 'beyond-optimization' ),
		);
		return isset( $map[ $test['status'] ] ) ? ' ' . $map[ $test['status'] ] : '';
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
		wp_safe_redirect( self::page_url( array( 'beyondopt' => 'saved' ) ) );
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
