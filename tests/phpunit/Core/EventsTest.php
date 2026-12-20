<?php
/**
 * Core\Events: the event log, its 30 days and its 1,000-entry cap (CORE C6, SPEC §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Core;

use Performant\ContentDecayAlerts\Core\Events;
use WP_UnitTestCase;

/**
 * Covers the cap, the retention, the order of lines, the diagnostics view and a broken option.
 */
class EventsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Events::OPTION );
	}

	public function tear_down() {
		delete_option( Events::OPTION );
		parent::tear_down();
	}

	public function test_keeps_only_the_newest_1000_entries() {
		for ( $i = 0; $i < 1005; $i++ ) {
			Events::record( 'check', 'n' . $i, 'ok' );
		}

		$this->assertCount( 1000, get_option( Events::OPTION ) );
		$lines = Events::lines( 1000 );
		$this->assertCount( 1000, $lines );
		$this->assertSame( 'n1004', $lines[0]['code'] );
		$this->assertSame( 'n5', $lines[999]['code'] );
	}

	public function test_drops_entries_older_than_30_days_on_the_next_record() {
		$now = time();
		update_option(
			Events::OPTION,
			array(
				array(
					'time'   => $now - 31 * DAY_IN_SECONDS,
					'kind'   => 'check',
					'code'   => 'old',
					'result' => 'ok',
					'data'   => array(),
				),
				array(
					'time'   => $now - 29 * DAY_IN_SECONDS,
					'kind'   => 'check',
					'code'   => 'kept',
					'result' => 'ok',
					'data'   => array(),
				),
			),
			false
		);

		Events::record( 'check', 'new', 'ok' );

		$this->assertSame( array( 'new', 'kept' ), array_column( Events::lines( 10 ), 'code' ) );
	}

	public function test_lines_are_newest_first_with_their_data() {
		Events::record( 'import', 'a', 'ok', array( 'rows' => 3 ) );
		Events::record( 'check', 'b', 'failed', array( 'status' => 403 ) );
		Events::record( 'check', 'c', 'ok' );

		$lines = Events::lines( 3 );

		$this->assertSame( array( 'c', 'b', 'a' ), array_column( $lines, 'code' ) );
		$this->assertSame( array( 'rows' => 3 ), $lines[2]['data'] );
		$this->assertSame( 403, $lines[1]['data']['status'] );
	}

	public function test_for_diagnostics_has_exactly_four_keys_and_no_data() {
		Events::record( 'check', 'b', 'failed', array( 'status' => 403 ) );
		Events::record( 'check', 'c', 'ok', array( 'pages' => 9 ) );

		$diagnostics = Events::for_diagnostics( 3 );

		$this->assertSame( array( 'c', 'b' ), array_column( $diagnostics, 'code' ) );
		foreach ( $diagnostics as $entry ) {
			$this->assertSame( array( 'time', 'kind', 'code', 'result' ), array_keys( $entry ) );
		}
	}

	public function test_a_broken_option_reads_as_empty_and_is_replaced_on_write() {
		update_option( Events::OPTION, 'oops', false );
		$this->assertSame( array(), Events::lines() );

		Events::record( 'check', 'fresh', 'ok' );

		$this->assertCount( 1, get_option( Events::OPTION ) );
	}

	public function test_an_entry_missing_a_field_is_skipped_on_read() {
		update_option(
			Events::OPTION,
			array(
				array(
					'time'   => time(),
					'kind'   => 'check',
					'result' => 'ok',
				),
				array(
					'time'   => time(),
					'kind'   => 'check',
					'code'   => 'whole',
					'result' => 'ok',
				),
			),
			false
		);

		$this->assertSame( array( 'whole' ), array_column( Events::lines( 10 ), 'code' ) );
	}

	public function test_the_option_is_not_autoloaded() {
		Events::record( 'check', 'x', 'ok' );

		$this->assertArrayNotHasKey( Events::OPTION, wp_load_alloptions() );
	}
}
