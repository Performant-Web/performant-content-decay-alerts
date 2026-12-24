<?php
/**
 * The status-header table (SPEC §8 F7).
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Core\Events;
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
		foreach ( array( Pages::REPORT_OPTION, Status::STATE_OPTION, 'perfdecay_weekly', 'perfdecay_email', 'perfdecay_google_key', 'perfdecay_google_property', Events::OPTION ) as $o ) {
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
	 * The condition of one line, as a fragment that show() merges with others. Lines 2 and 3 both
	 * set the failure reason, so they can't hold at once; their pair has its own test.
	 *
	 * @param int $n The line, 1 to 8.
	 * @return array{table:string,state:array<string,mixed>,report:?array<string,mixed>,weekly:bool}
	 */
	private function fragment( int $n ): array {
		$f = array(
			'table'  => '',
			'state'  => array(),
			'report' => null,
			'weekly' => false,
		);
		switch ( $n ) {
			case 1:
				$f['table'] = 'Disk full';
				break;
			case 2:
				$f['state'] = array( 'failure' => array( 'reason' => 'access' ) );
				break;
			case 3:
				$f['state'] = array( 'failure' => array( 'reason' => 'quota' ) );
				break;
			case 4:
				$f['weekly'] = true;
				$f['state']  = array( 'last_tried_at' => time() - 9 * DAY_IN_SECONDS );
				break;
			case 5:
				$f['state'] = array( 'email_failed' => true );
				break;
			case 6:
				$f['report'] = array( 'site_down' => 'previous' );
				break;
			case 7:
				$f['report'] = array( 'cut' => array( 'current' => true ) );
				break;
			case 8:
				$f['report'] = array();
				break;
		}
		return $f;
	}

	/**
	 * Write the merged fragments, each option once, so every condition is stored at the same time.
	 *
	 * @param array<string,mixed> ...$fragments Fragments from fragment().
	 * @return string The table error to pass to Status::header().
	 */
	private function show( array ...$fragments ): string {
		$table  = '';
		$state  = array();
		$report = null;
		$weekly = false;
		foreach ( $fragments as $f ) {
			$table  = '' !== $f['table'] ? $f['table'] : $table;
			$state  = array_merge( $state, $f['state'] );
			$report = null !== $f['report'] ? array_merge( (array) $report, $f['report'] ) : $report;
			$weekly = $weekly || $f['weekly'];
		}
		if ( $weekly ) {
			update_option( 'perfdecay_weekly', 1 );
		}
		if ( $state ) {
			$this->state( $state );
		}
		if ( null !== $report ) {
			$this->report( $report );
		}
		return $table;
	}

	/**
	 * The text each line shows, by line number.
	 *
	 * @return array<int,string>
	 */
	private function expectations(): array {
		return array(
			1 => 'The plugin\'s table could not be created: Disk full',
			2 => 'The key no longer has access to this property',
			3 => 'Google\'s limit for this property is used up for now.',
			4 => 'The weekly check hasn\'t run since',
			5 => 'The weekly email could not be sent.',
			6 => 'Clicks are down across the whole site',
			7 => 'This site has more pages with search data than are read (10,000 per period)',
			8 => 'Report of',
		);
	}

	private function colour( int $n ): string {
		$map = array( 1 => 'red', 2 => 'red', 3 => 'amber', 4 => 'amber', 5 => 'amber', 6 => 'amber', 7 => 'amber', 8 => 'green', 9 => 'grey' );
		return $map[ $n ];
	}

	public function test_each_line_alone(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$expect = $this->expectations();
		for ( $n = 1; $n <= 8; $n++ ) {
			$this->reset_options();
			$err = $this->show( $this->fragment( $n ) );
			$h   = Status::header( $err );
			$this->assertSame( $this->colour( $n ), $h['colour'], "line $n" );
			$this->assertStringContainsString( $expect[ $n ], $h['text'], "line $n" );
		}
		$this->reset_options();
		$this->assertSame( 'grey', Status::header()['colour'] );
	}

	/**
	 * Lines n and n+1 stored together: the header shows line n. Pair 2/3 has its own test.
	 */
	public function test_higher_line_wins_in_each_adjacent_pair(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$expect = $this->expectations();
		foreach ( array( 1, 3, 4, 5, 6, 7 ) as $n ) {
			$this->reset_options();
			$err = $this->show( $this->fragment( $n ), $this->fragment( $n + 1 ) );
			$h   = Status::header( $err );
			$this->assertSame( $this->colour( $n ), $h['colour'], "pair $n/" . ( $n + 1 ) );
			$this->assertStringContainsString( $expect[ $n ], $h['text'], "pair $n/" . ( $n + 1 ) );
		}
	}

	public function test_pair_2_and_3_state_keeps_both_conditions(): void {
		$this->state( array( 'failure' => array( 'reason' => 'access' ), 'last_import_result' => array( 'result' => 'no-pages' ) ) );
		$h = Status::header();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertStringContainsString( 'no longer has access', $h['text'] );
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
		$this->state( array( 'weekly_on_at' => time() - 9 * DAY_IN_SECONDS ) );
		$this->assertStringContainsString( 'hasn\'t run since', Status::header()['text'] );
		$this->state( array( 'weekly_on_at' => time() - 7 * DAY_IN_SECONDS ) );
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

	private function ignore( string $path ): void {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url = %s', Lifecycle::table(), home_url( $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Pages::set_ignored( array( $id ), true, '2026-12-20' );
	}

	public function test_diagnostics_text_has_the_facts_and_nothing_secret(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->key();
		update_option( 'perfdecay_weekly', 1 );
		$text = Status::diagnostics_text();
		$date = wp_date( get_option( 'date_format' ), strtotime( '2026-12-19 12:00' ) );
		foreach ( array( 'Report source: google', "Report date: $date", 'declining 2,', 'Periods cut: none', 'Google: connected', 'Weekly check: on', 'Email: off', 'Log:' ) as $want ) {
			$this->assertStringContainsString( $want, $text );
		}
		$data = require dirname( __DIR__ ) . '/fixtures/decay-lab/sets/basic.php';
		$this->assertNotEmpty( $data['pages'] );
		foreach ( array_merge( array( 'SECRET-PEM', 'bot@proj.iam.gserviceaccount.com', 'sc-domain:example.com', 'example.com' ), array_map( 'home_url', array_keys( $data['pages'] ) ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		$this->ignore( '/gone/' );
		$text = Status::diagnostics_text();
		$this->assertStringContainsString( 'declining 1,', $text );
		$this->assertStringContainsString( 'ignored 1', $text );
	}

	public function test_log_lists_twenty_newest_first_without_urls(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			Events::record( 'check', 'code-' . $i, 'ok', array( 'url' => 'https://example.org/page-' . $i ) );
			$log                  = get_option( Events::OPTION );
			$last                 = array_key_last( $log );
			$log[ $last ]['time'] = time() - 100 + $i;
			update_option( Events::OPTION, $log, false );
		}
		$parts = explode( "Log:\n", Status::diagnostics_text() );
		$lines = explode( "\n", trim( $parts[1] ) );
		$this->assertCount( 20, $lines );
		$this->assertStringContainsString( 'code-24', $lines[0] );
		$this->assertStringContainsString( 'code-5 ', $lines[19] );
		$times = array();
		foreach ( $lines as $line ) {
			$fields = explode( ' ', $line );
			$this->assertCount( 4, $fields );
			$times[] = strtotime( $fields[0] );
			$this->assertStringNotContainsString( 'http', $line );
		}
		$sorted = $times;
		rsort( $sorted );
		$this->assertSame( $sorted, $times );
	}

	public function test_site_health_section_within_budget_and_offline(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->key();
		Events::record( 'check', 'finished', 'ok' );
		set_current_screen( 'site-health' );
		if ( ! has_filter( 'debug_information', array( Status::class, 'site_health' ) ) ) {
			add_filter( 'debug_information', array( Status::class, 'site_health' ) ); // Plugin::boot() ran before this admin screen was set.
		}
		$http = static function () {
			throw new \RuntimeException( 'No HTTP request may be made.' );
		};
		add_filter( 'pre_http_request', $http );
		global $wpdb;
		wp_cache_flush();
		wp_load_alloptions(); // The autoloaded options are not ours to count.
		$before = $wpdb->num_queries;
		$info   = apply_filters( 'debug_information', array() );
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before );
		remove_filter( 'pre_http_request', $http );

		$section = $info['performant-content-decay-alerts'];
		$this->assertSame( 'Performant Content Decay Alerts', $section['label'] );
		foreach ( array( 'plugin_version', 'wp_version', 'php_version', 'db_server', 'web_server', 'site', 'multisite', 'openssl', 'report_source', 'report_date', 'counts', 'periods_cut', 'skipped', 'rules', 'google', 'weekly', 'email', 'keep_data', 'next_run', 'cron_disabled', 'job', 'last_check', 'last_import', 'cant_read_sent', 'email_failed', 'problem', 'log' ) as $field ) {
			$this->assertArrayHasKey( $field, $section['fields'] );
		}
		$this->assertArrayNotHasKey( 'plugins', $section['fields'] );
		$this->assertArrayNotHasKey( 'theme', $section['fields'] );
		$this->assertSame( 'green none', $section['fields']['problem']['value'] );
		$this->assertStringNotContainsString( 'SECRET-PEM', wp_json_encode( $section ) );
		$this->assertStringNotContainsString( 'bot@proj', wp_json_encode( $section ) );
	}

	public function test_no_report_and_no_key(): void {
		$text = Status::diagnostics_text();
		$this->assertStringContainsString( 'Pages: no report', $text );
		$this->assertStringContainsString( 'Google: no key', $text );
		$this->assertStringContainsString( 'Report source: none', $text );
		$this->assertStringContainsString( "Log:\nnone", $text );
		$this->assertStringContainsString( 'Problem: grey none', $text );
	}

	public function test_missing_table_reads_table_error(): void {
		$this->drop();
		$this->report();
		$text = Status::diagnostics_text();
		$this->assertStringContainsString( 'Problem: red table-error', $text );
		$this->assertStringContainsString( 'Pages: no report', $text );
	}
}
