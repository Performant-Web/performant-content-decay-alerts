<?php
/**
 * Periods: the three 28-day ranges.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use InvalidArgumentException;
use Performant\ContentDecayAlerts\Periods;
use WP_UnitTestCase;

/**
 * Covers Periods::from_end().
 */
class PeriodsTest extends WP_UnitTestCase {

	public function test_ranges_from_the_spec_example() {
		$p = Periods::from_end( '2026-12-17' );
		$this->assertSame( array( '2026-11-20', '2026-12-17' ), $p['current'] );
		$this->assertSame( array( '2026-10-23', '2026-11-19' ), $p['previous'] );
		$this->assertSame( array( '2025-11-21', '2025-12-18' ), $p['year'] );
	}

	public function test_each_range_is_28_days() {
		foreach ( Periods::from_end( '2024-03-01' ) as $range ) {
			$days = ( strtotime( $range[1] . ' UTC' ) - strtotime( $range[0] . ' UTC' ) ) / DAY_IN_SECONDS + 1;
			$this->assertSame( 28, (int) $days );
		}
	}

	/**
	 * Invalid dates throw.
	 *
	 * @dataProvider invalid_ends
	 * @param string $end Bad date.
	 */
	public function test_invalid_end_throws( $end ) {
		$this->expectException( InvalidArgumentException::class );
		Periods::from_end( $end );
	}

	public function invalid_ends() {
		return array(
			array( '' ),
			array( 'tomorrow' ),
			array( '2026-02-30' ),
			array( '2026-1-5' ),
			array( '2026-12-17 ' ),
		);
	}
}
