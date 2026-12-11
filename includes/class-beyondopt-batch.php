<?php
/**
 * Optimization batches: media library first, then the images outside it.
 *
 * The browser runs them (plugin screen, one request every 1.5 s) and, if the tab is closed,
 * WP-Cron takes over every 5 minutes until the job is done. A database lock keeps two batches
 * from running at once (tab + cron, or two tabs).
 *
 * Once a day it checks whether new images appeared outside the library (a new slider, for
 * example) and processes them in the background. Only when the library is fully optimized:
 * the plugin never starts a big job on its own that nobody asked for.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Batch {

	const FLAG  = 'beyondopt_background'; // A job was requested and is not finished.
	const LOCK  = 'beyondopt_lock';
	const TICK  = 'beyondopt_tick';
	const DAILY = 'beyondopt_daily';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::TICK, array( __CLASS__, 'tick' ) );
		add_action( self::DAILY, array( __CLASS__, 'daily' ) );
		if ( is_admin() ) {
			self::schedule_daily();
		}
	}

	public static function schedule_daily() {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY );
		}
	}

	public static function schedules( $schedules ) {
		$schedules['beyondopt_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			// Schedules can be read before translations load; translate only once they are available.
			'display'  => did_action( 'init' ) ? __( 'Every 5 minutes (Beyond Optimization)', 'beyond-optimization' ) : 'Every 5 minutes (Beyond Optimization)',
		);
		return $schedules;
	}

	public static function on_deactivate() {
		self::stop();
		wp_clear_scheduled_hook( self::DAILY );
		wp_clear_scheduled_hook( 'beyondopt_optimize_one' );
	}

	/* ------------------------------------------------------------------ */
	/* Background                                                          */
	/* ------------------------------------------------------------------ */

	public static function start_background() {
		update_option( self::FLAG, time(), false );
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'beyondopt_5min', self::TICK );
		}
	}

	public static function stop() {
		delete_option( self::FLAG );
		wp_clear_scheduled_hook( self::TICK );
	}

	public static function running() {
		return (bool) get_option( self::FLAG );
	}

	public static function tick() {
		if ( ! self::running() ) {
			self::stop();
			return;
		}
		self::run( 25, 30 );
	}

	public static function daily() {
		if ( ! BeyondOpt_Settings::get( 'auto_upload' ) || ! BeyondOpt_Extras::enabled() ) {
			return;
		}
		if ( BeyondOpt_Optimizer::stats()['pending'] > 0 ) {
			return; // The library has not been optimized: nothing starts on its own.
		}
		if ( BeyondOpt_Extras::scan( true ) > 0 || BeyondOpt_Extras::stats()['pending'] > 0 ) {
			self::start_background();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Lock                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Atomic lock in wp_options (INSERT IGNORE). Considered abandoned after 3 minutes.
	 */
	private static function lock() {
		global $wpdb;
		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $now ) ) ) {
			return true;
		}
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		if ( $now - $old > 180 ) {
			return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK, $old ) );
		}
		return false;
	}

	private static function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) );
	}

	/* ------------------------------------------------------------------ */
	/* Batches                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * One optimization batch.
	 *
	 * @return array processed, errors, finished, busy.
	 */
	public static function run( $seconds = 15, $max = 10 ) {
		if ( ! self::lock() ) {
			return array( 'processed' => 0, 'errors' => array(), 'finished' => false, 'busy' => true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		ignore_user_abort( true );

		$start  = microtime( true );
		$seen   = array();
		$errors = array();
		$count  = 0;
		$extras = BeyondOpt_Extras::enabled();

		try {
			while ( microtime( true ) - $start < $seconds && $count < $max ) {
				$ids = BeyondOpt_Optimizer::pending_ids( 1, $seen );
				if ( $ids ) {
					$seen[] = $ids[0];
					$r      = BeyondOpt_Optimizer::optimize( $ids[0] );
					$count++;
					if ( empty( $r['ok'] ) && 'busy' !== $r['status'] ) {
						$errors[] = get_the_title( $ids[0] ) . ': ' . $r['message'];
					}
					continue;
				}
				if ( ! $extras ) {
					break;
				}
				// Library done: images outside it.
				BeyondOpt_Extras::scan( false, max( 5, (int) ( $seconds - ( microtime( true ) - $start ) ) ) );
				$r = BeyondOpt_Extras::process_next();
				if ( null === $r ) {
					break;
				}
				$count++;
				if ( empty( $r['ok'] ) ) {
					$errors[] = $r['rel'] . ': ' . $r['message'];
				}
			}
		} finally {
			self::unlock();
		}

		$stats    = self::stats();
		$finished = ( 0 === $stats['pending'] ) || ( 0 === $count );
		if ( $finished ) {
			self::stop();
			BeyondOpt_Optimizer::purge_caches();
			if ( BeyondOpt_Settings::get( 'htaccess' ) && ! BeyondOpt_Htaccess::is_active() ) {
				BeyondOpt_Htaccess::sync();
			} elseif ( BeyondOpt_Htaccess::is_active() ) {
				$test = BeyondOpt_Htaccess::test_result();
				if ( ! $test || 'untested' === $test['status'] ) {
					BeyondOpt_Htaccess::self_test();
				}
			}
		}

		return array( 'processed' => $count, 'errors' => $errors, 'finished' => $finished, 'busy' => false );
	}

	/**
	 * One restore batch: library first, then the files outside it.
	 */
	public static function restore( $seconds = 15, $max = 25 ) {
		self::stop();
		if ( ! self::lock() ) {
			return array( 'processed' => 0, 'errors' => array(), 'finished' => false, 'busy' => true );
		}
		$start  = microtime( true );
		$seen   = array();
		$errors = array();
		$count  = 0;
		$left   = true;

		try {
			while ( microtime( true ) - $start < $seconds && $count < $max ) {
				$ids = BeyondOpt_Optimizer::processed_ids( 1, $seen );
				if ( ! $ids ) {
					break;
				}
				$seen[] = $ids[0];
				$r      = BeyondOpt_Optimizer::restore( $ids[0] );
				$count++;
				if ( empty( $r['ok'] ) ) {
					$errors[] = get_the_title( $ids[0] ) . ': ' . $r['message'];
				}
			}
			$lib_left = (bool) BeyondOpt_Optimizer::processed_ids( 1, $seen );
			if ( ! $lib_left && microtime( true ) - $start < $seconds ) {
				$n      = BeyondOpt_Extras::restore_batch( 200 );
				$count += $n;
				$left   = $n > 0;
			}
			if ( $lib_left ) {
				$left = true;
			}
		} finally {
			self::unlock();
		}

		$finished = ! $left || 0 === $count;
		if ( $finished ) {
			BeyondOpt_Optimizer::purge_caches();
		}
		return array( 'processed' => $count, 'errors' => $errors, 'finished' => $finished, 'busy' => false );
	}

	/**
	 * Totals for the library plus the images outside it.
	 */
	public static function stats() {
		$lib = BeyondOpt_Optimizer::stats();
		$ex  = BeyondOpt_Extras::stats();
		if ( ! BeyondOpt_Extras::enabled() ) {
			$ex['total']  -= $ex['pending'];
			$ex['pending'] = 0;
		}
		$total  = $lib['total'] + $ex['total'];
		$done   = $lib['done'] + $ex['done'];
		$before = $lib['before'] + $ex['before'];
		$after  = $lib['after'] + $ex['after'];
		return array(
			'total'      => $total,
			'done'       => $done,
			'optimized'  => $lib['optimized'] + $ex['webp'],
			'errors'     => $lib['errors'] + $ex['errors'],
			'pending'    => $lib['pending'] + $ex['pending'],
			'before'     => $before,
			'after'      => $after,
			'saving_pct' => $before > 0 ? (int) round( ( 1 - $after / $before ) * 100 ) : 0,
			'percent'    => $total > 0 ? (int) floor( $done * 100 / $total ) : 0,
			'library'    => $lib,
			'extras'     => $ex,
		);
	}
}
