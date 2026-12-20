<?php
/**
 * A stand-in for WP-CLI's output and exit functions, so CliTest can run inside PHPUnit.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace WP_CLI\Utils {
	/**
	 * Records the table, as format_items() would print it.
	 *
	 * @param string $format Format.
	 * @param array  $items  Rows.
	 * @param array  $fields Columns.
	 */
	function format_items( $format, $items, $fields ) { // phpcs:ignore
		\WP_CLI::$printed = compact( 'format', 'items', 'fields' );
	}

	/**
	 * A progress bar that counts its ticks.
	 *
	 * @param string $label Label.
	 * @param int    $count Total.
	 */
	function make_progress_bar( $label, $count ) { // phpcs:ignore
		return new \PerfdecayFakeBar();
	}
}

namespace {
	// phpcs:disable
	/** Counts ticks. */
	class PerfdecayFakeBar {
		public function tick() {
			WP_CLI::$ticks++;
		}
		public function finish() {
			WP_CLI::$finished = true;
		}
	}

	/** Thrown where WP-CLI would exit. */
	class PerfdecayCliExit extends Exception {
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		/** The bits of WP_CLI the commands use. */
		class WP_CLI {
			public static $printed  = null;
			public static $ticks    = 0;
			public static $finished = false;
			public static $said     = array();

			public static function reset() {
				self::$printed  = null;
				self::$ticks    = 0;
				self::$finished = false;
				self::$said     = array();
			}
			public static function success( $message ) {
				self::$said[] = array( 'success', $message );
			}
			public static function error( $message, $exit = true ) {
				self::$said[] = array( 'error', $message );
				if ( $exit ) {
					throw new PerfdecayCliExit( $message, 1 );
				}
			}
			public static function halt( $code ) {
				throw new PerfdecayCliExit( 'halt', $code );
			}
			public static function add_command( $name, $callable, $args = array() ) {}
		}
	}
}
