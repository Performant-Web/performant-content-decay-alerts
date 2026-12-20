<?php
/**
 * Rule: down, status, lost, hint, site_down and the filters.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Rule;
use WP_UnitTestCase;

/**
 * Covers SPEC F1.
 */
class RuleTest extends WP_UnitTestCase {

	/**
	 * Default rule.
	 *
	 * @return Rule
	 */
	private function rule() {
		return Rule::from_filters();
	}

	public function test_table_of_examples() {
		$rule  = $this->rule();
		$cases = array(
			array( 9, null ),
			array( 10, 0 ),
			array( 20, 5 ),
			array( 50, 24 ),
			array( 100, 61 ),
			array( 200, 144 ),
			array( 1000, 800 ),
		);
		foreach ( $cases as $case ) {
			list( $ref, $largest ) = $case;
			if ( null === $largest ) {
				$this->assertFalse( $rule->down( $ref, 0 ) );
				continue;
			}
			$this->assertTrue( $rule->down( $ref, $largest ), "$ref against $largest" );
			$this->assertFalse( $rule->down( $ref, $largest + 1 ), "$ref against " . ( $largest + 1 ) );
		}
	}

	public function test_basic_table() {
		$rule = $this->rule();
		// Page => cur, prev, year, cur impr, impr of the reference period, status, lost, hint.
		$pages = array(
			'/guide-a/'  => array( 61, 100, 120, 1500, 3000, 'declining', 59, 'shown-less' ),
			'/guide-b/'  => array( 62, 100, 120, 2450, 2500, 'slow', 58, 'clicked-less' ),
			'/seasonal/' => array( 45, 180, 50, 900, 1000, 'dip', 0, null ),
			'/new-post/' => array( 24, 50, 0, 400, 1000, 'recent', 26, 'shown-less' ),
			'/tiny/'     => array( 1, 9, 8, 30, 200, 'low', 0, null ),
			'/steady/'   => array( 95, 100, 90, 2000, 2100, 'steady', 0, null ),
			'/gone/'     => array( 0, 40, 60, 0, 1200, 'declining', 60, 'shown-less' ),
			'/growing/'  => array( 500, 200, 100, 9000, 4000, 'steady', 0, null ),
		);
		foreach ( $pages as $page => $p ) {
			$status = $rule->status( $p[0], $p[1], $p[2] );
			$this->assertSame( $p[5], $status, $page );
			$this->assertSame( $p[6], Rule::lost( $status, $p[0], $p[1], $p[2] ), $page );
			$this->assertSame( $p[7], $rule->hint( $status, $p[4], $p[3] ), $page );
		}
		$this->assertSame( 'year', Rule::reference( 'declining' ) );
		$this->assertSame( 'previous', Rule::reference( 'recent' ) );
		$this->assertNull( Rule::reference( 'dip' ) );
		$this->assertNull( $rule->hint( 'declining', 100, null ) );
	}

	public function test_dip_and_recent() {
		$rule = $this->rule();
		$this->assertSame( 'dip', $rule->status( 45, 180, 50 ) );
		$this->assertSame( 'recent', $rule->status( 45, 180, 0 ) );
		$this->assertSame( 'low', $rule->status( 2, 9, 9 ) );
		$this->assertSame( 'dip', $rule->status( 9, 50, 9 ) );
		$this->assertSame( 'dip', $rule->status( 9, 50, 10 ) );
		$this->assertSame( 'recent', $rule->status( 2, 50, 9 ) );
		$this->assertSame( 'Only 9 clicks a year ago, fewer than 10, so this may be seasonal.', $rule->note( 'recent', 9 ) );
		$this->assertSame( 'recent', $rule->status( 9, 50, 0 ) );
		$this->assertSame( 'No year-ago clicks for this page, so this may be seasonal.', $rule->note( 'recent', 0 ) );
		$this->assertSame( 'ignored', $rule->status( 0, 100, 100, true ) );
		$this->assertSame( '', $rule->note( 'steady', 0 ) );
		$this->assertNotSame( '', $rule->label( 'dip' ) );
	}

	public function test_sweep_never_flags_a_dip() {
		$rule = $this->rule();
		for ( $prev = 0; $prev <= 60; $prev++ ) {
			for ( $cur = 0; $cur <= 60; $cur++ ) {
				for ( $year = 0; $year <= 60; $year++ ) {
					$status = $rule->status( $cur, $prev, $year );
					if ( $prev < 10 && $year < 10 ) {
						$this->assertSame( 'low', $status );
					}
					if ( Rule::is_flagged( $status ) ) {
						$this->assertContains( $status, array( 'declining', 'recent', 'slow' ) );
					}
					// Must never 2, written out without status(): down on prev, and level with a year ago.
					$down_prev = $prev >= 10 && $cur < $prev && 5 * ( $prev - $cur ) >= $prev
						&& ( $prev - $cur ) ** 2 >= 9 * ( $prev + $cur );
					$level     = $year >= 10
						? ! ( $cur < $year && 5 * ( $year - $cur ) >= $year && ( $year - $cur ) ** 2 >= 9 * ( $year + $cur ) )
						: ( $year > 0 && $year <= $cur );
					if ( $down_prev && $level && $prev >= 10 ) {
						$this->assertFalse( Rule::is_flagged( $status ), "$cur/$prev/$year" );
					}
				}
			}
		}
	}

	public function test_filters() {
		add_filter( 'perfdecay_min_drop', fn() => 50 );
		$rule = Rule::from_filters();
		$this->assertFalse( $rule->down( 100, 61 ) );
		$this->assertTrue( $rule->down( 100, 50 ) );
		remove_all_filters( 'perfdecay_min_drop' );

		add_filter( 'perfdecay_min_drop', fn() => 0 );
		$rule = Rule::from_filters();
		$this->assertFalse( $rule->down( 100, 120 ) );
		$this->assertFalse( $rule->down( 0, 0 ) );
		remove_all_filters( 'perfdecay_min_drop' );

		add_filter( 'perfdecay_noise', fn() => 2 );
		$this->assertTrue( Rule::from_filters()->down( 100, 66 ) );
		remove_all_filters( 'perfdecay_noise' );
	}

	public function test_bad_values_fall_back_to_defaults() {
		$defaults = array(
			'min_clicks' => 10,
			'min_drop'   => 20,
			'noise'      => 3,
		);
		foreach ( array( 0, 10.5, 'abc', 1001 ) as $bad ) {
			$this->assertSame( 10, Rule::from_numbers( $bad, 20, 3 )->numbers()['min_clicks'] );
		}
		$this->assertSame( 3, Rule::from_numbers( 10, 20, 9 )->numbers()['noise'] );
		$this->assertSame( 20, Rule::from_numbers( 10, 101, 3 )->numbers()['min_drop'] );
		$this->assertSame( 20, Rule::from_numbers( 10, 'x', 3 )->numbers()['min_drop'] );
		$this->assertSame( $defaults, Rule::from_numbers( null, null, null )->numbers() );
		$this->assertSame( 12.5, Rule::from_numbers( 10, 12.5, 2.5 )->numbers()['min_drop'] );
		$this->assertSame( 2.5, Rule::from_numbers( 10, 12.5, 2.5 )->numbers()['noise'] );
	}

	public function test_site_down() {
		$rule = $this->rule();
		$this->assertSame( 'previous', $rule->site_down( 392, 779, 548 ) );
		$this->assertSame( 'none', $rule->site_down( 788, 779, 548 ) );
		$this->assertSame( 'year', $rule->site_down( 400, 400, 800 ) );
	}
}
