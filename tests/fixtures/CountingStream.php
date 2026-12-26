<?php
/**
 * Test helper: a stream that samples memory use for every 1,000 lines written.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

/**
 * Records memory use each time another 1,000 lines have been written.
 */
final class CountingStream {

	/**
	 * Memory samples, one per 1,000 lines.
	 *
	 * @var int[]
	 */
	public static array $samples = array();

	/**
	 * Lines seen so far.
	 *
	 * @var int
	 */
	private static int $lines = 0;

	/**
	 * Stream context, set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	public static function reset(): void {
		self::$samples = array();
		self::$lines   = 0;
	}

	public function stream_open(): bool {
		return true;
	}

	public function stream_write( string $data ): int {
		$before       = intdiv( self::$lines, 1000 );
		self::$lines += substr_count( $data, "\n" );
		if ( intdiv( self::$lines, 1000 ) > $before ) {
			self::$samples[] = memory_get_usage();
		}
		return strlen( $data );
	}

	/**
	 * What fstat() answers.
	 *
	 * @return array<int,mixed>
	 */
	public function stream_stat(): array {
		return array();
	}
}

