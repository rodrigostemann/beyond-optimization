<?php
/**
 * WP-CLI commands: wp beyond-optimization <status|optimize|restore|test>
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_CLI {

	/**
	 * Shows the status: images, savings, image library, conflicts and .htaccess rules.
	 *
	 * ## EXAMPLES
	 *
	 *     wp beyond-optimization status
	 */
	public function status() {
		$st  = BeyondOpt_Optimizer::stats();
		$s   = BeyondOpt_Settings::get();
		$yes = __( 'yes', 'beyond-optimization' );
		$no  = __( 'no', 'beyond-optimization' );

		/* translators: 1: image library name, 2: yes/no. */
		WP_CLI::line( sprintf( __( 'Library: %1$s · WebP: %2$s', 'beyond-optimization' ), BeyondOpt_Engine::library() ? BeyondOpt_Engine::library() : __( 'none', 'beyond-optimization' ), BeyondOpt_Engine::supports_webp() ? $yes : $no ) );
		/* translators: 1: total, 2: reviewed, 3: optimized, 4: unchanged, 5: errors, 6: pending. */
		WP_CLI::line( sprintf( __( 'JPG/PNG images: %1$d · reviewed: %2$d (optimized %3$d, unchanged %4$d) · errors: %5$d · pending: %6$d', 'beyond-optimization' ), $st['total'], $st['done'], $st['optimized'], $st['unchanged'], $st['errors'], $st['pending'] ) );
		/* translators: 1: size before, 2: size now, 3: saving percentage. */
		WP_CLI::line( sprintf( __( 'Size: %1$s → %2$s (−%3$d%%)', 'beyond-optimization' ), size_format( $st['before'], 1 ), size_format( $st['after'], 1 ), $st['saving_pct'] ) );

		$ex = BeyondOpt_Extras::stats();
		/* translators: 1: " [off]" or empty, 2: total, 3: with WebP, 4: unchanged, 5: errors, 6: pending, 7: size before, 8: size now. */
		WP_CLI::line( sprintf( __( 'Outside the media library%1$s: %2$d (with WebP %3$d, unchanged %4$d, errors %5$d, pending %6$d) · %7$s → %8$s', 'beyond-optimization' ), BeyondOpt_Extras::enabled() ? '' : ' [' . __( 'off', 'beyond-optimization' ) . ']', $ex['total'], $ex['webp'], $ex['unchanged'], $ex['errors'], $ex['pending'], size_format( $ex['before'], 1 ), size_format( $ex['after'], 1 ) ) );
		WP_CLI::line( __( 'Background:', 'beyond-optimization' ) . ' ' . ( BeyondOpt_Batch::running() ? __( 'working (WP-Cron every 5 min)', 'beyond-optimization' ) : __( 'stopped', 'beyond-optimization' ) ) );
		/* translators: 1: quality, 2: max size, 3-7: yes/no/active values. */
		WP_CLI::line( sprintf( __( 'Settings: quality %1$d · max. %2$d px · WebP %3$s · serve WebP %4$s · .htaccess %5$s · dimensions %6$s · LCP %7$s', 'beyond-optimization' ), $s['quality'], $s['max_size'], $s['webp'] ? $yes : $no, $s['serve_webp'] ? $yes : $no, BeyondOpt_Htaccess::is_active() ? __( 'active', 'beyond-optimization' ) : $no, $s['add_dimensions'] ? $yes : $no, $s['lcp'] ? $yes : $no ) );

		$test = BeyondOpt_Htaccess::test_result();
		if ( $test ) {
			WP_CLI::line( __( '.htaccess test:', 'beyond-optimization' ) . ' ' . $test['status'] . ( '' === $test['detail'] ? '' : ' (' . $test['detail'] . ')' ) );
		}
		$cache      = BeyondOpt_Htaccess::normalize_test( get_option( BeyondOpt_Cache::TEST_OPTION ) );
		$cache_text = BeyondOpt_Cache::is_active() ? __( 'active', 'beyond-optimization' ) : $no;
		if ( $cache ) {
			$cache_text .= ' (' . __( 'test:', 'beyond-optimization' ) . ' ' . $cache['status'] . ( '' === $cache['detail'] ? '' : ', ' . $cache['detail'] ) . ')';
		}
		/* translators: 1: long cache state, 2: non-blocking stylesheet list or "no". */
		WP_CLI::line( sprintf( __( 'Long cache: %1$s · Non-blocking CSS: %2$s', 'beyond-optimization' ), $cache_text, $s['css_async'] ? str_replace( "\n", ', ', (string) $s['css_async_list'] ) : $no ) );

		foreach ( BeyondOpt_Conflicts::detect() as $note ) {
			WP_CLI::warning( $note['text'] );
		}
	}

	/**
	 * Optimizes images.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : A single attachment (processed again even if it is already done).
	 *
	 * [--limit=<n>]
	 * : How many pending images to process. Default 50.
	 *
	 * [--all]
	 * : Every pending image.
	 *
	 * [--retry]
	 * : Marks the images that failed as pending again before starting.
	 *
	 * [--pause=<ms>]
	 * : Pause between images, to go easy on the server. Default 200.
	 *
	 * [--no-extras]
	 * : Media library only (not the images outside it).
	 *
	 * ## EXAMPLES
	 *
	 *     wp beyond-optimization optimize --id=123
	 *     wp beyond-optimization optimize --limit=3
	 *     wp beyond-optimization optimize --all
	 */
	public function optimize( $args, $assoc ) {
		$pause = isset( $assoc['pause'] ) ? max( 0, (int) $assoc['pause'] ) : 200;

		if ( ! empty( $assoc['id'] ) ) {
			$id = (int) $assoc['id'];
			delete_post_meta( $id, BeyondOpt_Optimizer::META_STATUS );
			$this->report( $id, BeyondOpt_Optimizer::optimize( $id ) );
			BeyondOpt_Optimizer::purge_caches();
			if ( BeyondOpt_Settings::get( 'htaccess' ) ) {
				BeyondOpt_Htaccess::sync(); // Writes the rule and tests it with this image.
			}
			return;
		}

		if ( ! empty( $assoc['retry'] ) ) {
			$n = BeyondOpt_Optimizer::reset_errors() + BeyondOpt_Extras::reset_errors();
			/* translators: %d: number of images. */
			WP_CLI::line( sprintf( _n( '%d image with errors is pending again.', '%d images with errors are pending again.', $n, 'beyond-optimization' ), $n ) );
		}

		// "--no-extras" reaches WP-CLI as extras = false.
		$extras = ! ( isset( $assoc['extras'] ) && false === $assoc['extras'] ) && empty( $assoc['no-extras'] );
		$limit  = ! empty( $assoc['all'] ) ? PHP_INT_MAX : ( isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 50 );
		$seen   = array();
		$count  = 0;

		while ( $count < $limit ) {
			$ids = BeyondOpt_Optimizer::pending_ids( 1, $seen );
			if ( ! $ids ) {
				break;
			}
			$seen[] = $ids[0];
			$this->report( $ids[0], BeyondOpt_Optimizer::optimize( $ids[0] ) );
			$count++;
			if ( $pause ) {
				usleep( $pause * 1000 );
			}
		}

		if ( $count < $limit && $extras && BeyondOpt_Extras::enabled() ) {
			$found = BeyondOpt_Extras::scan( true, 60 );
			/* translators: %d: number of files. */
			WP_CLI::line( sprintf( __( 'Outside the media library: %d new or changed.', 'beyond-optimization' ), $found ) );
			while ( $count < $limit ) {
				$r = BeyondOpt_Extras::process_next();
				if ( null === $r ) {
					break;
				}
				if ( empty( $r['ok'] ) ) {
					WP_CLI::warning( $r['rel'] . ': ' . $r['message'] );
				}
				$count++;
				if ( $pause ) {
					usleep( $pause * 1000 );
				}
			}
		}

		BeyondOpt_Optimizer::purge_caches();
		if ( BeyondOpt_Settings::get( 'htaccess' ) ) {
			BeyondOpt_Htaccess::sync();
		}
		/* translators: %d: number of images. */
		WP_CLI::success( sprintf( _n( '%d processed. Cache cleared.', '%d processed. Cache cleared.', $count, 'beyond-optimization' ), $count ) );
		$this->status();
	}

	/**
	 * Puts images back to their originals.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : A single attachment.
	 *
	 * [--all]
	 * : Every image.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp beyond-optimization restore --id=123
	 *     wp beyond-optimization restore --all
	 */
	public function restore( $args, $assoc ) {
		if ( ! empty( $assoc['id'] ) ) {
			$r = BeyondOpt_Optimizer::restore( (int) $assoc['id'] );
			$r['ok'] ? WP_CLI::success( __( 'Restored.', 'beyond-optimization' ) ) : WP_CLI::warning( $r['message'] );
			BeyondOpt_Optimizer::purge_caches();
			return;
		}
		if ( empty( $assoc['all'] ) ) {
			WP_CLI::error( __( 'Pass --id=<id> or --all.', 'beyond-optimization' ) );
		}
		WP_CLI::confirm( __( 'Restore every image to its original?', 'beyond-optimization' ), $assoc );
		$seen  = array();
		$count = 0;
		while ( $ids = BeyondOpt_Optimizer::processed_ids( 1, $seen ) ) { // phpcs:ignore
			$seen[] = $ids[0];
			$r      = BeyondOpt_Optimizer::restore( $ids[0] );
			if ( ! $r['ok'] ) {
				WP_CLI::warning( '#' . $ids[0] . ': ' . $r['message'] );
			}
			$count++;
		}
		$extra = 0;
		while ( $n = BeyondOpt_Extras::restore_batch( 200 ) ) { // phpcs:ignore
			$extra += $n;
		}
		BeyondOpt_Batch::stop();
		BeyondOpt_Optimizer::purge_caches();
		/* translators: 1: library images restored, 2: files outside the library. */
		WP_CLI::success( sprintf( __( '%1$d restored · %2$d outside the media library.', 'beyond-optimization' ), $count, $extra ) );
	}

	/**
	 * Shows how the plugin would rewrite a saved HTML page (changes nothing).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Local HTML file to process (e.g. saved with curl).
	 *
	 * ## EXAMPLES
	 *
	 *     curl -s https://example.com/ > /tmp/home.html && wp beyond-optimization test /tmp/home.html
	 */
	public function test( $args ) {
		$file = $args[0];
		if ( ! is_readable( $file ) ) {
			/* translators: %s: file path. */
			WP_CLI::error( sprintf( __( 'Cannot read %s', 'beyond-optimization' ), $file ) );
		}
		$html = file_get_contents( $file ); // phpcs:ignore
		$out  = BeyondOpt_Rewriter::process( $html );
		preg_match_all( '~[^\s"\'(]+\.webp~i', $out, $after );
		preg_match_all( '~[^\s"\'(]+\.webp~i', $html, $before );
		/* translators: 1: .webp URLs before, 2: .webp URLs after. */
		WP_CLI::line( sprintf( __( '.webp URLs before: %1$d · after: %2$d', 'beyond-optimization' ), count( $before[0] ), count( $after[0] ) ) );
		foreach ( array_slice( array_unique( array_diff( $after[0], $before[0] ) ), 0, 15 ) as $url ) {
			WP_CLI::line( '  ' . $url );
		}
	}

	private function report( $id, $r ) {
		$title = get_the_title( $id );
		if ( ! empty( $r['ok'] ) ) {
			$pct = $r['before'] > 0 ? (int) round( ( 1 - $r['after'] / $r['before'] ) * 100 ) : 0;
			WP_CLI::line( sprintf( '#%d %s: %s → %s (−%d%%)%s', $id, $title, size_format( $r['before'], 1 ), size_format( $r['after'], 1 ), $pct, $r['message'] ? ' · ' . $r['message'] : '' ) );
		} else {
			WP_CLI::warning( sprintf( '#%d %s: %s', $id, $title, $r['message'] ) );
		}
	}
}
