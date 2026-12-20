<?php
/**
 * The status-header table (SPEC §8 F7).
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short fixtures read better on one line.

/**
 * Every line of the header table, alone and in adjacent pairs.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::install();
		$this->reset_options();
	}

	public function tear_down() {
		$this->reset_options();
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function reset_options(): void {
		foreach ( array( Pages::REPORT_OPTION, Status::STATE_OPTION, 'perfdecay_weekly', 'perfdecay_email', 'perfdecay_google_key', 'perfdecay_google_property' ) as $o ) {
			delete_option( $o );
		}
	}

	private function state( array $state ): void {
		update_option( Status::STATE_OPTION, wp_json_encode( $state ), false );
	}

	private function report( array $over = array() ): void {
		update_option(
			Pages::REPORT_OPTION,
			wp_json_encode(
				array_merge(
					array(
						'day'       => '2026-12-19',
						'has_year'  => true,
						'site_down' => 'none',
						'cut'       => array(),
						'max_rows'  => 10000,
						'totals'    => array( 'current' => 392, 'previous' => 779, 'year' => 900 ),
					),
					$over
				)
			),
			false
		);
	}

	private function key(): void {
		update_option( 'perfdecay_google_key', array( 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => 'SECRET-PEM' ), false );
		update_option( 'perfdecay_google_property', 'sc-domain:example.com', false );
	}

	/**
	 * Set the condition of one line, and nothing else.
	 *
	 * @param int $n The line, 1 to 8.
	 */
	private function set_line( int $n ): string {
		$table = '';
		switch ( $n ) {
			case 1:
				$table = 'Disk full';
				break;
			case 2:
				$this->state( array( 'failure' => array( 'reason' => 'access' ) ) );
				break;
			case 3:
				$this->state( array( 'failure' => array( 'reason' => 'quota' ) ) );
				break;
			case 4:
				update_option( 'perfdecay_weekly', 1 );
				$this->state( array( 'last_tried_at' => time() - 9 * DAY_IN_SECONDS ) );
				break;
			case 5:
				$this->state( array( 'email_failed' => true ) );
				break;
			case 6:
				$this->report( array( 'site_down' => 'previous' ) );
				break;
			case 7:
				$this->report( array( 'cut' => array( 'current' => true ) ) );
				break;
			case 8:
				$this->report();
				break;
		}
		return $table;
	}

	private function colour( int $n ): string {
		$map = array( 1 => 'red', 2 => 'red', 3 => 'amber', 4 => 'amber', 5 => 'amber', 6 => 'amber', 7 => 'amber', 8 => 'green', 9 => 'grey' );
		return $map[ $n ];
	}

	public function test_each_line_alone(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$expect = array(
			1 => 'The plugin\'s table could not be created: Disk full',
			2 => 'The key no longer has access to this property',
			3 => 'Google\'s limit for this property is used up for now.',
			4 => 'The weekly check hasn\'t run since',
			5 => 'The weekly email could not be sent.',
			6 => 'Clicks are down across the whole site',
			7 => 'This site has more pages with search data than are read (10,000 per period)',
			8 => 'Report of',
		);
		for ( $n = 1; $n <= 8; $n++ ) {
			$this->reset_options();
			$err = $this->set_line( $n );
			$h   = Status::header( $err );
			$this->assertSame( $this->colour( $n ), $h['colour'], "line $n" );
			$this->assertStringContainsString( $expect[ $n ], $h['text'], "line $n" );
		}
		$this->reset_options();
		$this->assertSame( 'grey', Status::header()['colour'] );
	}

	public function test_higher_line_wins_in_each_adjacent_pair(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		for ( $n = 1; $n <= 8; $n++ ) {
			$this->reset_options();
			$err = $this->set_line( $n + 1 ) . $this->set_line( $n );
			$a   = Status::header( $err );
			$this->reset_options();
			$err = $this->set_line( $n );
			$this->assertSame( Status::header( $err ), $a, "pair $n" );
		}
	}

	public function test_pair_2_and_3_state_keeps_both_conditions(): void {
		$this->state( array( 'failure' => array( 'reason' => 'access' ), 'last_import_result' => array( 'result' => 'no-pages' ) ) );
		$this->assertSame( 'red', Status::header()['colour'] );
	}

	public function test_basic_report_green_and_ignore(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->report();
		$date = wp_date( get_option( 'date_format' ), strtotime( '2026-12-19 12:00' ) );
		$this->assertSame( "Report of $date: 4 pages losing clicks, 3 steady, 1 too few clicks to judge.", Status::header()['text'] );
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url = %s', Lifecycle::table(), home_url( '/gone/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Pages::set_ignored( array( $id ), true, '2026-12-20' );
		$this->assertStringContainsString( ': 3 pages losing clicks', Status::header()['text'] );
	}

	public function test_site_down_and_year_sentence(): void {
		$this->report( array( 'site_down' => 'previous' ) );
		$text = Status::header()['text'];
		$this->assertStringContainsString( '392', $text );
		$this->assertStringContainsString( '779 in the 28 days before', $text );
		$this->report( array( 'site_down' => 'year' ) );
		$this->assertStringContainsString( '900 a year ago', Status::header()['text'] );
		$this->report( array( 'has_year' => false ) );
		$this->assertStringContainsString( 'No data from a year ago', Status::header()['text'] );
	}

	public function test_weekly_line_window(): void {
		update_option( 'perfdecay_weekly', 1 );
		$this->state( array( 'last_tried_at' => time() - 7 * DAY_IN_SECONDS ) );
		$this->assertSame( 'grey', Status::header()['colour'] );
		$this->state( array( 'last_tried_at' => time() - 9 * DAY_IN_SECONDS ) );
		$h = Status::header();
		$this->assertStringContainsString( wp_date( get_option( 'date_format' ), time() - 9 * DAY_IN_SECONDS ), $h['text'] );
		$this->assertNotSame( '', $h['fix'] );
		$this->state( array( 'weekly_on_at' => time() - 9 * DAY_IN_SECONDS, 'last_tried_at' => time() - DAY_IN_SECONDS ) );
		$this->assertSame( 'grey', Status::header()['colour'] );
		update_option( 'perfdecay_weekly', 0 );
		$this->state( array( 'last_tried_at' => time() - 30 * DAY_IN_SECONDS ) );
		$this->assertSame( 'grey', Status::header()['colour'] );
	}

	public function test_grey_texts_and_key_never_shown(): void {
		$this->assertSame( 'none', Status::connection() );
		$this->assertStringContainsString( 'No report yet.', Status::header()['text'] );
		update_option( 'perfdecay_google_key', array( 'client_email' => 'bot@x.com', 'private_key' => 'SECRET-PEM' ), false );
		$this->assertSame( 'key', Status::connection() );
		$this->assertStringContainsString( 'Finish connecting', Status::header()['text'] );
		update_option( 'perfdecay_google_property', 'sc-domain:example.com', false );
		$this->assertSame( 'connected', Status::connection() );
		$this->assertStringContainsString( 'Connected. Press Check now', Status::header()['text'] );
		$this->state( array( 'failure' => array( 'reason' => 'access' ) ) );
		$h = Status::header();
		$this->assertStringContainsString( 'bot@x.com', $h['fix'] );
		$this->assertStringNotContainsString( 'SECRET-PEM', wp_json_encode( $h ) );
	}

	public function test_refused_message_is_cut(): void {
		$this->state( array( 'failure' => array( 'reason' => 'refused', 'message' => str_repeat( 'x', 300 ) ) ) );
		$this->assertSame( 'Google refused the request: ' . str_repeat( 'x', 200 ), Status::header()['text'] );
	}

	public function test_header_after_prime_runs_two_queries(): void {
		global $wpdb;
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->report();
		wp_cache_flush();
		wp_load_alloptions(); // The autoloaded options are not ours to count.
		$before = $wpdb->num_queries;
		Status::prime();
		Status::header();
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
	}

	public function test_update_state_merges_and_does_not_autoload() {
		global $wpdb;
		Status::update_state( array( 'last_tried_at' => 5 ) );
		Status::update_state( array( 'email_failed' => true ) );
		$state = Status::state();
		$this->assertTrue( $state['email_failed'] );
		$this->assertSame( 5, $state['last_tried_at'] );
		$this->assertContains(
			$wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Status::STATE_OPTION ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			array( 'off', 'no', 'auto-off' )
		);
	}
}
