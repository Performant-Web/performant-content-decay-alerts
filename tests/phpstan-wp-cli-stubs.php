<?php
/**
 * The parts of WP-CLI the plugin calls, for PHPStan only (never loaded at runtime).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace WP_CLI\Utils {
	/**
	 * @param string                         $format Format.
	 * @param array<int,array<string,mixed>> $items  Rows.
	 * @param array<int,string>              $fields Columns.
	 */
	function format_items( $format, $items, $fields ): void {}

	/**
	 * @param string $label Label.
	 * @param int    $count Total.
	 * @return \cli\progress\Bar
	 */
	function make_progress_bar( $label, $count ) {}
}

namespace cli\progress {
	/** A progress bar. */
	class Bar {
		public function tick(): void {}
		public function finish(): void {}
	}
}

namespace {
	/** WP-CLI. */
	class WP_CLI {
		/** @param string $message Message. */
		public static function success( $message ): void {}
		/**
		 * @param string $message Message.
		 * @param bool   $exit    Whether to exit 1.
		 */
		public static function error( $message, $exit = true ): void {}
		/** @param int $code Exit code. */
		public static function halt( $code ): void {}
		/**
		 * @param string              $name     Command.
		 * @param string              $callable Class.
		 * @param array<string,mixed> $args     Options.
		 */
		public static function add_command( $name, $callable, $args = array() ): void {}
	}
}
