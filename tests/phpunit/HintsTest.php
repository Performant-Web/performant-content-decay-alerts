<?php
/**
 * Hints: the label, fix line and guide link of the two hints (SPEC F4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Hints;
use WP_UnitTestCase;

/**
 * Covers Hints. Must never 4: no "will" or "guarantee" in a label or fix line, and every fix line says "may".
 */
class HintsTest extends WP_UnitTestCase {

	public function test_there_are_exactly_the_two_hints() {
		$this->assertSame( array( 'shown-less', 'clicked-less' ), Hints::KEYS );
	}

	/**
	 * Each hint has a label and a fix line.
	 *
	 * @dataProvider hint_keys
	 * @param string $key Hint key.
	 */
	public function test_each_hint_has_a_label_and_a_fix_line( $key ) {
		$this->assertNotSame( '', Hints::label( $key ) );
		$this->assertNotSame( '', Hints::fix( $key ) );
	}

	/**
	 * Neither a label nor a fix line promises an outcome.
	 *
	 * @dataProvider hint_keys
	 * @param string $key Hint key.
	 */
	public function test_labels_and_fixes_never_say_will_or_guarantee( $key ) {
		foreach ( array( Hints::label( $key ), Hints::fix( $key ) ) as $text ) {
			$this->assertDoesNotMatchRegularExpression( '/\bwill\b/i', $text );
			$this->assertDoesNotMatchRegularExpression( '/guarantee/i', $text );
		}
	}

	/**
	 * Each fix line says what may be true, not what is certain.
	 *
	 * @dataProvider hint_keys
	 * @param string $key Hint key.
	 */
	public function test_each_fix_line_says_may( $key ) {
		$this->assertMatchesRegularExpression( '/\bmay\b/i', Hints::fix( $key ) );
	}

	public function test_no_hint_has_a_guide_yet() {
		foreach ( Hints::KEYS as $key ) {
			$this->assertNull( Hints::guide( $key ) );
		}
	}

	public function test_every_guide_link_is_on_performantweb() {
		// Asserts on the list of strays, so the test still counts as a check while no hint has a guide.
		$elsewhere = array_filter(
			Hints::GUIDES,
			static function ( $url ) {
				return 0 !== strpos( $url, 'https://performantweb.com/' );
			}
		);
		$this->assertSame( array(), $elsewhere );
	}

	public function test_an_unknown_key_gives_nothing() {
		$this->assertSame( '', Hints::label( 'nope' ) );
		$this->assertSame( '', Hints::fix( 'nope' ) );
		$this->assertNull( Hints::guide( 'nope' ) );
	}

	/**
	 * The two hints, as data.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function hint_keys() {
		return array(
			'shown-less'   => array( 'shown-less' ),
			'clicked-less' => array( 'clicked-less' ),
		);
	}
}
