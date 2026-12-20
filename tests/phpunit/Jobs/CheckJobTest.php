<?php
/**
 * CheckJob: the dates, the three periods read, judged and swapped (SPEC §8 F3 steps 1 to 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Status;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Tests\DecayLab;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/decay-lab/DecayLab.php';

/**
 * Runs the whole job against the decay lab.
 */
class CheckJobTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Pages::REPORT_OPTION );
		delete_option( Jobs::OPTION );
		delete_option( Events::OPTION );
		delete_option( Status::STATE_OPTION );
		Lifecycle::install();
		$this->set_permalink_structure( '/%postname%/' );
		Client::$sleep = static function () {};
		( new \ReflectionProperty( Client::class, 'last' ) )->setValue( null, 0.0 );
		CheckJob::register();
		CheckJob::$clock = static fn() => new DateTimeImmutable( '2026-12-19 12:00:00', new DateTimeZone( 'UTC' ) );
		$this->connect();
	}

	public function tear_down() {
		DecayLab::stop();
		CheckJob::$clock = null;
		Client::$sleep   = 'usleep';
		delete_option( Jobs::OPTION );
		delete_option( Jobs::LOCK );
		delete_option( Events::OPTION );
		delete_option( Status::STATE_OPTION );
		delete_option( Pages::REPORT_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		delete_transient( Credentials::TOKEN_TRANSIENT );
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function connect(): void {
		update_option(
			Credentials::OPTION,
			array(
				'client_email' => 'lab@example.iam.gserviceaccount.com',
				'private_key'  => 'unused',
			),
			false
		);
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.com', false );
		set_transient(
			Credentials::TOKEN_TRANSIENT,
			array(
				'token' => 'tok',
				'for'   => 'lab@example.iam.gserviceaccount.com',
			),
			3600
		);
	}

	private function run_check( string $set ): array {
		DecayLab::start( $set );
		return Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) );
	}

	/**
	 * The page requests the lab saw, as [ startRow, rowLimit ] per request.
	 *
	 * @return array<int,array<int,mixed>>
	 */
	private function page_requests(): array {
		$out = array();
		foreach ( DecayLab::requests() as $request ) {
			if ( in_array( 'page', $request['body']['dimensions'] ?? array(), true ) ) {
				$out[] = array( $request['body']['startRow'] ?? 0, $request['body']['rowLimit'] ?? null, $request['body']['startDate'] );
			}
		}
		return $out;
	}

	private function live(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 0', Lifecycle::table() ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out[ wp_parse_url( $row['url'], PHP_URL_PATH ) ] = $row;
		}
		return $out;
	}

	private function staged(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE gen = 1', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_basic_runs_from_the_dates_to_a_live_report() {
		$this->assertSame( array( 'result' => 'finished' ), $this->run_check( 'basic' ) );

		$requests = DecayLab::requests();
		$this->assertCount( 4, $requests );
		$this->assertSame( array( 'date' ), $requests[0]['body']['dimensions'] );
		foreach ( $requests as $request ) {
			$this->assertArrayNotHasKey( 'dataState', $request['body'] );
		}
		$this->assertSame( '2026-11-20', $requests[1]['body']['startDate'] );
		$this->assertSame( '2026-12-17', $requests[1]['body']['endDate'] );

		$this->assertSame( '2026-12-17', Pages::report()['end'] );
		$set  = require dirname( __DIR__, 2 ) . '/fixtures/decay-lab/sets/basic.php';
		$live = $this->live();
		$this->assertCount( 8, $live );
		foreach ( $set['expected'] as $path => $want ) {
			$this->assertSame( $want['status'], $live[ $path ]['status'], $path );
			$this->assertSame( $want['lost'], (int) $live[ $path ]['lost'], $path );
			$this->assertSame( $want['hint'], $live[ $path ]['hint'], $path );
		}
		$this->assertSame( 0, $this->staged() );
	}

	public function test_large_reads_500_rows_a_request() {
		$this->assertSame( 'finished', $this->run_check( 'large' )['result'] );
		$current = array_slice( $this->page_requests(), 0, 3 );
		$this->assertSame( array( 0, 500, 1000 ), array_column( $current, 0 ) );
		$this->assertCount( 1200, $this->live() );
	}

	public function test_max_rows_cuts_a_period() {
		add_filter( 'perfdecay_max_rows', static fn() => 1000 );
		$this->run_check( 'large' );
		$this->assertSame( array( 0, 500 ), array_column( array_slice( $this->page_requests(), 0, 2 ), 0 ) );
		$report = Pages::report();
		$this->assertTrue( $report['cut']['current'] );
		$this->assertSame( 1000, $report['max_rows'] );
	}

	public function test_max_rows_asks_only_what_is_left() {
		add_filter( 'perfdecay_max_rows', static fn() => 750 );
		$this->run_check( 'large' );
		$this->assertSame( 250, $this->page_requests()[1][1] );
	}

	public function test_max_rows_cannot_be_raised() {
		add_filter( 'perfdecay_max_rows', static fn() => 20000 );
		$this->assertSame( 10000, Pages::max_rows() );
		add_filter( 'perfdecay_max_rows', static fn() => 499, 11 );
		$this->assertSame( 10000, Pages::max_rows() );
	}

	public function test_another_host_is_skipped_and_counted() {
		$this->run_check( 'subdomain' );
		$this->assertSame( 1, Pages::report()['skipped'] );
		$this->assertCount( 8, $this->live() );
	}

	public function test_a_site_in_a_subdirectory_keeps_its_own_paths_only() {
		add_filter( 'pre_option_home', static fn() => 'https://example.com/blog' );
		$method = new \ReflectionMethod( CheckJob::class, 'on_this_site' );
		$this->assertTrue( $method->invoke( null, 'https://example.com/blog/x' ) );
		$this->assertTrue( $method->invoke( null, 'https://EXAMPLE.com/blog' ) );
		$this->assertFalse( $method->invoke( null, 'https://example.com/blogger/x' ) );
		$this->assertFalse( $method->invoke( null, 'https://www.example.com/blog/x' ) );
	}

	public function test_skip_url_filter_drops_without_counting() {
		add_filter( 'perfdecay_skip_url', static fn( $skip, $url ) => str_contains( $url, '/tiny/' ) ? true : $skip, 10, 2 );
		$this->run_check( 'basic' );
		$this->assertArrayNotHasKey( '/tiny/', $this->live() );
		$this->assertSame( 0, Pages::report()['skipped'] );
	}

	public function test_exactly_500_rows_then_none_takes_two_requests_and_is_not_cut() {
		add_filter( 'perfdecay_max_rows', static fn() => 1000 );
		$zero    = array(
			'current'  => 0,
			'previous' => 0,
			'year'     => 0,
		);
		$cursor  = array(
			'step'       => 'read',
			'period'     => 'current',
			'start_row'  => 0,
			'max_rows'   => 1000,
			'ranges'     => array(
				'current'  => array( '2026-11-20', '2026-12-17' ),
				'previous' => array( '2026-10-23', '2026-11-19' ),
				'year'     => array( '2025-11-21', '2025-12-18' ),
			),
			'read'       => $zero,
			'cut'        => array_map( 'boolval', $zero ),
			'cut_clicks' => $zero,
			'skipped'    => $zero,
			'requests'   => 1,
		);
		$answers = array( 500, 0 );
		$filter  = static function ( $pre, $args, $url ) use ( &$answers ) {
			if ( false === strpos( $url, 'searchAnalytics' ) ) {
				return $pre;
			}
			$rows = array();
			for ( $i = 0, $n = (int) array_shift( $answers ); $i < $n; $i++ ) {
				$rows[] = array(
					'keys'        => array( home_url( "/p$i/" ) ),
					'clicks'      => 1,
					'impressions' => 10,
					'position'    => 3,
				);
			}
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'rows' => $rows ) ),
			);
		};
		add_filter( 'pre_http_request', $filter, 5, 3 );
		$out = CheckJob::batch( $cursor );
		$this->assertSame( 'current', $out['cursor']['period'] );
		$out = CheckJob::batch( $out['cursor'] );
		remove_filter( 'pre_http_request', $filter, 5 );
		$this->assertSame( 'previous', $out['cursor']['period'] );
		$this->assertFalse( $out['cursor']['cut']['current'] );
		$this->assertSame( 500, $this->staged() );
	}

	public function test_not_connected_is_a_409_and_asks_nothing() {
		delete_option( Credentials::PROPERTY_OPTION );
		DecayLab::start( 'basic' );
		$error = CheckJob::start( 'now' );
		$this->assertWPError( $error );
		$this->assertSame( 'perfdecay_not_connected', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertCount( 0, DecayLab::requests() );
	}

	public function test_a_second_start_is_busy() {
		$this->assertIsString( CheckJob::start( 'now' ) );
		$error = CheckJob::start( 'now' );
		$this->assertSame( 'perfdecay_busy', $error->get_error_code() );
	}

	public function test_a_read_batch_costs_at_most_8_queries() {
		global $wpdb;
		DecayLab::start( 'basic' );
		$out    = CheckJob::batch( array() );
		$before = $wpdb->num_queries;
		CheckJob::batch( $out['cursor'] );
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}

	/**
	 * A finished basic report first, then a real key so tokens can be renewed.
	 */
	private function with_report(): array {
		$this->assertSame( array( 'result' => 'finished' ), $this->run_check( 'basic' ) );
		DecayLab::stop();
		Credentials::assume_openssl( null );
		delete_option( Events::OPTION );
		return array( get_option( Pages::REPORT_OPTION ), $this->live() );
	}

	/**
	 * Start the basic lab; the first page request, not the dates one, starts failing.
	 *
	 * @param string $mode  The lab's failure mode.
	 * @param int    $times How many answers fail.
	 */
	private function fail_on_first_read( string $mode, int $times ): void {
		$armed = false;
		DecayLab::start(
			'basic',
			static function ( array $request ) use ( &$armed, $mode, $times ) {
				if ( ! $armed && in_array( 'page', $request['body']['dimensions'] ?? array(), true ) ) {
					$armed = true;
					DecayLab::fail( $mode, $times );
				}
			}
		);
		DecayLab::token();
	}

	private function use_real_key(): void {
		require_once dirname( __DIR__, 2 ) . '/fixtures/google/TestKey.php';
		update_option( Credentials::OPTION, json_decode( \Performant\ContentDecayAlerts\Tests\TestKey::json(), true ), false );
		delete_transient( Credentials::TOKEN_TRANSIENT );
	}

	/**
	 * A failed answer on the first read stops the check with its reason and leaves the report alone.
	 *
	 * @dataProvider stops
	 * @param string $mode   The lab's failure mode.
	 * @param int    $times  How many answers fail.
	 * @param string $reason The stop reason.
	 */
	public function test_every_failed_answer_stops_with_its_reason( string $mode, int $times, string $reason ) {
		list( $report, $live ) = $this->with_report();
		$this->use_real_key();
		$this->fail_on_first_read( $mode, $times );
		$this->assertSame( array( 'result' => $reason ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );

		$this->assertSame( $report, get_option( Pages::REPORT_OPTION ) );
		$this->assertSame( $live, $this->live() );
		$this->assertSame( 0, $this->staged() );
		$state = Status::state();
		$this->assertSame( 'stopped', $state['last_check']['result'] );
		$this->assertSame( $reason, $state['failure']['reason'] );
		$this->assertSame( 'refused' === $reason ? 'Decay lab: bad request' : '', $state['failure']['message'] );
		$this->assertSame( 'access' === $reason ? 'red' : 'amber', Status::header()['colour'] );
		$summary = array_filter( Events::lines( 50 ), static fn( $e ) => 'check' === $e['kind'] );
		$this->assertCount( 1, $summary );
		$this->assertSame( $reason, array_values( $summary )[0]['code'] );
	}

	public static function stops(): array {
		return array(
			'400'        => array( '400', PHP_INT_MAX, 'refused' ),
			'403'        => array( '403', PHP_INT_MAX, 'access' ),
			'403-quota'  => array( '403-quota', PHP_INT_MAX, 'quota' ),
			'429'        => array( '429', PHP_INT_MAX, 'quota' ),
			'500 x3'     => array( '500', PHP_INT_MAX, 'unreachable' ),
			'timeout'    => array( 'timeout', PHP_INT_MAX, 'unreachable' ),
			'401 always' => array( '401', PHP_INT_MAX, 'access' ),
		);
	}

	public function test_three_server_errors_make_exactly_three_requests_for_the_page() {
		$this->fail_on_first_read( '500', 3 );
		$this->assertSame( array( 'result' => 'unreachable' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );
		$this->assertCount( 3, $this->page_requests() );
	}

	public function test_a_single_500_or_401_does_not_stop_the_check() {
		$this->use_real_key();
		$this->fail_on_first_read( '500', 1 );
		$this->assertSame( array( 'result' => 'finished' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );

		DecayLab::stop();
		$this->fail_on_first_read( '401', 1 );
		$this->assertSame( array( 'result' => 'finished' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );
	}

	public function test_a_refused_or_unreachable_token_and_no_openssl() {
		$this->use_real_key();
		DecayLab::start( 'basic' );
		DecayLab::token( 'refused' );
		$this->assertSame( array( 'result' => 'access' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );

		DecayLab::stop();
		delete_transient( Credentials::TOKEN_TRANSIENT );
		DecayLab::start( 'basic' );
		DecayLab::token( 'timeout' );
		$this->assertSame( array( 'result' => 'unreachable' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );

		DecayLab::stop();
		Credentials::assume_openssl( false );
		delete_transient( Credentials::TOKEN_TRANSIENT );
		DecayLab::start( 'basic' );
		$this->assertSame( array( 'result' => 'no-openssl' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );
		Credentials::assume_openssl( null );
	}

	public function test_an_empty_set_stops_as_no_data() {
		$this->assertSame( array( 'result' => 'no-data' ), $this->run_check( 'empty' ) );
		$this->assertSame( 'no-data', Status::state()['failure']['reason'] );
		$this->assertSame( 0, $this->staged() );
	}

	public function test_a_failure_in_the_first_period_read_is_logged_per_call_without_secrets() {
		$this->fail_on_first_read( '500', 3 );
		$this->assertSame( array( 'result' => 'unreachable' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );
		$lines = Events::lines( 50 );
		$this->assertCount( 3, array_filter( $lines, static fn( $e ) => 'google' === $e['kind'] && 'http-500' === $e['code'] && 'failed' === $e['result'] ) );
		$this->assertCount( 1, array_filter( $lines, static fn( $e ) => 'check' === $e['kind'] ) );
		$this->assertStringNotContainsString( '@', wp_json_encode( array_column( $lines, 'data' ) ) );
		$this->assertStringNotContainsString( 'example.com', wp_json_encode( array_column( $lines, 'data' ) ) );
		$this->assertStringNotContainsString( 'http', wp_json_encode( array_column( $lines, 'data' ) ) );
	}

	public function test_a_finished_check_clears_an_earlier_failure() {
		DecayLab::start( 'basic' );
		DecayLab::fail( '403' );
		Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) );
		$this->assertSame( 'access', Status::state()['failure']['reason'] );

		DecayLab::stop();
		$this->assertSame( array( 'result' => 'finished' ), $this->run_check( 'basic' ) );
		$this->assertNull( Status::state()['failure'] );
		$this->assertSame( 'green', Status::header()['colour'] );
		$this->assertCount( 2, array_filter( Events::lines( 50 ), static fn( $e ) => 'check' === $e['kind'] ) );
	}

	public function test_cancel_after_the_dates_batch_cleans_up_and_keeps_the_old_failure() {
		list( $report, $live ) = $this->with_report();
		Status::update_state(
			array(
				'failure' => array(
					'reason'  => 'quota',
					'message' => '',
					'time'    => 1,
				),
			)
		);
		DecayLab::start( 'basic' );
		$id = CheckJob::start( 'now' );
		Jobs::run_batch( $id );
		$this->assertTrue( Jobs::cancel() );
		Jobs::run_batch( $id );

		$this->assertSame( $report, get_option( Pages::REPORT_OPTION ) );
		$this->assertSame( $live, $this->live() );
		$this->assertSame( 0, $this->staged() );
		$state = Status::state();
		$this->assertSame( 'cancelled', $state['last_check']['result'] );
		$this->assertSame( 'quota', $state['failure']['reason'] );
	}
}
