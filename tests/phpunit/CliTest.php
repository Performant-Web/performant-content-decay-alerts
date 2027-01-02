<?php
/**
 * Cli: wp performant-decay check and list, and their exit codes (SPEC §8 F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Cli;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\History;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_CLI;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';
require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';
require_once dirname( __DIR__ ) . '/fixtures/wp-cli-fake.php';

/**
 * Runs the commands against the seeded basic report and the decay lab, with a stand-in for WP-CLI's output.
 */
class CliTest extends WP_UnitTestCase {

	private const COLUMNS = array( 'url', 'status', 'hint', 'clicks', 'clicks_previous', 'clicks_year_ago', 'clicks_lost', 'impressions', 'position', 'flagged_since' );

	private const HISTORY_COLUMNS = array( 'day', 'source', 'end', 'flagged', 'steady', 'dip', 'low', 'ignored', 'clicks', 'clicks_previous', 'clicks_year_ago', 'site_down', 'cut' );

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Jobs::OPTION );
		delete_option( Events::OPTION );
		delete_option( Status::STATE_OPTION );
		Lifecycle::install();
		$this->set_permalink_structure( '/%postname%/' );
		Client::$sleep = static function () {};
		perfdecay_accessible( new \ReflectionProperty( Client::class, 'last' ) )->setValue( null, 0.0 );
		CheckJob::register();
		CheckJob::$clock = static fn() => new DateTimeImmutable( '2026-12-19 12:00:00', new DateTimeZone( 'UTC' ) );
		WP_CLI::reset();
	}

	public function tear_down() {
		DecayLab::stop();
		CheckJob::$clock = null;
		Client::$sleep   = 'usleep';
		foreach ( array( Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, Pages::REPORT_OPTION, Credentials::OPTION, Credentials::PROPERTY_OPTION, 'perfdecay_weekly', 'perfdecay_email' ) as $option ) {
			delete_option( $option );
		}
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
				'private_key'  => '-----BEGIN PRIVATE KEY-----unused',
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

	/**
	 * Run a command; the exit code, or 0 when it returned.
	 *
	 * @param string $method check or list_.
	 * @param array  $flags  The flags.
	 */
	private function run_cli( string $method, array $flags = array() ): int {
		try {
			( new Cli() )->$method( array(), $flags );
		} catch ( \PerfdecayCliExit $e ) {
			return $e->getCode();
		}
		return 0;
	}

	private function paths(): array {
		return array_map( static fn( $r ) => wp_parse_url( $r['url'], PHP_URL_PATH ), WP_CLI::$printed['items'] );
	}

	private function everything_said(): string {
		return wp_json_encode( array( WP_CLI::$said, WP_CLI::$printed ) );
	}

	public function test_list_csv_has_the_ten_columns_and_the_four_flagged_rows(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->assertSame( 0, $this->run_cli( 'list_', array( 'format' => 'csv' ) ) );

		$this->assertSame( 'csv', WP_CLI::$printed['format'] );
		$this->assertSame( self::COLUMNS, WP_CLI::$printed['fields'] );
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $handle, WP_CLI::$printed['fields'], ',', '"', '' );
		foreach ( WP_CLI::$printed['items'] as $item ) {
			$this->assertSame( self::COLUMNS, array_keys( $item ) );
			fputcsv( $handle, $item, ',', '"', '' );
		}
		rewind( $handle );
		$lines = array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), explode( "\n", trim( (string) stream_get_contents( $handle ) ) ) );
		$this->assertCount( 5, $lines );
		$this->assertCount( 10, $lines[1] );
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), $this->paths() );
	}

	public function test_list_steady_is_in_report_order(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->assertSame( 0, $this->run_cli( 'list_', array( 'status' => 'steady', 'format' => 'json' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertSame( array( '/growing/', '/steady/' ), $this->paths() );
	}

	public function test_list_without_a_report_is_empty_and_succeeds(): void {
		$this->assertSame( 0, $this->run_cli( 'list_' ) );
		$this->assertSame( array(), WP_CLI::$printed['items'] );
	}

	public function test_list_wrong_arguments_exit_2(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$this->assertSame( 2, $this->run_cli( 'list_', array( 'status' => 'nonsense' ) ) );
		$this->assertStringContainsString( 'Unknown status: nonsense', WP_CLI::$said[0][1] );
		WP_CLI::reset();
		$this->assertSame( 2, $this->run_cli( 'list_', array( 'format' => 'xml' ) ) );
		$this->assertNull( WP_CLI::$printed );
	}

	/**
	 * Seeds each set as a report of its own day, and stores their entries newest first, as the swap does.
	 *
	 * @param array<int,array{0:string,1:string}> $sets [set, day] pairs, oldest first.
	 */
	private function store_history( array $sets ): void {
		$entries = array();
		foreach ( $sets as $pair ) {
			perfdecay_test_seed_report( $pair[0], array( 'day' => $pair[1] ) );
			$entries[] = History::entry( Pages::report() );
		}
		$this->write_history( array_reverse( $entries ) );
	}

	/**
	 * Stores the history of the stored report, replacing any earlier one.
	 *
	 * @param array<int,array<string,mixed>> $entries Entries, newest first.
	 */
	private function write_history( array $entries ): void {
		$report            = Pages::report();
		$report['history'] = $entries;
		update_option( Pages::REPORT_OPTION, wp_json_encode( $report ), false );
	}

	public function test_history_csv_lists_the_last_reports_newest_first(): void {
		$this->store_history( array( array( 'basic', '2026-12-12' ), array( 'basic-2', '2026-12-19' ) ) );
		$this->assertSame( 0, $this->run_cli( 'history', array( 'format' => 'csv' ) ) );

		$this->assertSame( 'csv', WP_CLI::$printed['format'] );
		$this->assertSame( self::HISTORY_COLUMNS, WP_CLI::$printed['fields'] );
		$this->assertCount( 2, WP_CLI::$printed['items'] );
		$this->assertSame( '2026-12-19', WP_CLI::$printed['items'][0]['day'] );
		$this->assertSame( 5, WP_CLI::$printed['items'][0]['flagged'] );
		$this->assertSame( 'google', WP_CLI::$printed['items'][0]['source'] );

		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $handle, WP_CLI::$printed['fields'], ',', '"', '' );
		foreach ( WP_CLI::$printed['items'] as $item ) {
			$this->assertSame( self::HISTORY_COLUMNS, array_keys( $item ) );
			fputcsv( $handle, $item, ',', '"', '' );
		}
		rewind( $handle );
		$lines = array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), explode( "\n", trim( (string) stream_get_contents( $handle ) ) ) );
		$this->assertCount( 3, $lines );
		$this->assertCount( 13, $lines[1] );
	}

	public function test_history_without_an_entry_prints_no_rows_and_succeeds(): void {
		foreach ( array( 'csv', 'json' ) as $format ) {
			WP_CLI::reset();
			$this->assertSame( 0, $this->run_cli( 'history', array( 'format' => $format ) ) );
			$this->assertSame( self::HISTORY_COLUMNS, WP_CLI::$printed['fields'] );
			$this->assertSame( array(), WP_CLI::$printed['items'] );
		}
	}

	public function test_history_wrong_format_exits_2(): void {
		$this->store_history( array( array( 'basic', '2026-12-19' ) ) );
		$this->assertSame( 2, $this->run_cli( 'history', array( 'format' => 'nonsense' ) ) );
		$this->assertStringContainsString( 'Unknown format: nonsense', WP_CLI::$said[0][1] );
		$this->assertNull( WP_CLI::$printed );
	}

	public function test_history_import_entry_has_empty_end_and_year_cells(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$entry                   = History::entry( Pages::report() );
		$entry['source']         = 'import';
		$entry['end']            = null;
		$entry['totals']['year'] = null;
		$this->write_history( array( $entry ) );

		$this->assertSame( 0, $this->run_cli( 'history', array( 'format' => 'csv' ) ) );
		$this->assertSame( '', WP_CLI::$printed['items'][0]['end'] );
		$this->assertSame( '', WP_CLI::$printed['items'][0]['clicks_year_ago'] );
	}

	public function test_history_makes_no_request_sends_no_mail_and_no_page_query(): void {
		$this->store_history( array( array( 'basic', '2026-12-19' ) ) );
		$http  = 0;
		$mail  = 0;
		$pages = 0;

		$count_http = static function ( $pre ) use ( &$http ) {
			++$http;
			return $pre;
		};

		$count_mail = static function ( $pre ) use ( &$mail ) {
			++$mail;
			return $pre;
		};

		$count_query = static function ( $sql ) use ( &$pages ) {
			if ( false !== strpos( (string) $sql, 'perfdecay_pages' ) ) {
				++$pages;
			}
			return $sql;
		};
		add_filter( 'pre_http_request', $count_http );
		add_filter( 'pre_wp_mail', $count_mail );
		add_filter( 'query', $count_query );
		try {
			$this->run_cli( 'history', array( 'format' => 'json' ) );
		} finally {
			remove_filter( 'pre_http_request', $count_http );
			remove_filter( 'pre_wp_mail', $count_mail );
			remove_filter( 'query', $count_query );
		}
		$this->assertSame( 0, $http );
		$this->assertSame( 0, $mail );
		$this->assertSame( 0, $pages );
	}

	public function test_check_without_a_key_requests_nothing_and_exits_1(): void {
		DecayLab::start( 'basic' );
		$this->assertSame( 1, $this->run_cli( 'check' ) );
		$this->assertStringContainsString( 'Google is not connected', WP_CLI::$said[0][1] );
		$this->assertSame( array(), DecayLab::requests() );
	}

	public function test_check_connected_finishes_with_the_report_and_four_requests(): void {
		$this->connect();
		DecayLab::start( 'basic' );
		$this->assertSame( 0, $this->run_cli( 'check' ) );
		$this->assertCount( 4, DecayLab::requests() );
		$this->assertSame( '2026-12-17', Pages::report()['end'] );
		$this->assertSame( 'success', WP_CLI::$said[0][0] );
		$this->assertStringContainsString( 'Report of', WP_CLI::$said[0][1] );
		$this->assertTrue( WP_CLI::$finished );
		$this->assertLessThanOrEqual( 5, WP_CLI::$ticks );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $this->everything_said() );
		$this->assertStringNotContainsString( 'lab@example.iam', $this->everything_said() );
	}

	public function test_check_stopped_by_google_exits_1_with_the_headers_words(): void {
		$this->connect();
		DecayLab::start( 'basic' );
		DecayLab::fail( '403' );
		$this->assertSame( 1, $this->run_cli( 'check' ) );
		$this->assertStringContainsString( 'The key no longer has access to this property', WP_CLI::$said[0][1] );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $this->everything_said() );
	}

	public function test_check_while_a_job_runs_exits_1(): void {
		$this->connect();
		DecayLab::start( 'basic' );
		$this->assertIsString( Jobs::start( 'check', array( 'trigger' => 'now' ) ) );
		$this->assertSame( 1, $this->run_cli( 'check' ) );
		$this->assertSame( 'Another check or import is running.', WP_CLI::$said[0][1] );
	}

	public function test_check_sends_no_email_even_with_both_switches_on(): void {
		$this->connect();
		update_option( 'perfdecay_weekly', 1 );
		update_option( 'perfdecay_email', 1 );
		update_option( 'admin_email', 'owner@example.com' );
		reset_phpmailer_instance();
		DecayLab::start( 'basic' );
		$this->assertSame( 0, $this->run_cli( 'check' ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_check_and_list_exit_1_with_the_cleaned_sentence_and_make_no_table(): void {
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		foreach ( array( 'check', 'list_' ) as $method ) {
			WP_CLI::reset();
			$this->assertSame( 1, $this->run_cli( $method ) );
			$this->assertSame( Lifecycle::cleaned_message(), WP_CLI::$said[0][1] );
		}
		delete_site_option( Lifecycle::CLEANED_OPTION );
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Lifecycle::table() ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_cleanup_without_network_exits_2(): void {
		$this->assertSame( 2, $this->run_cli( 'cleanup' ) );
	}

	public function test_cleanup_on_a_single_site_exits_2_and_deletes_nothing(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		update_option( 'perfdecay_google_key', 'k' );
		$this->assertSame( 2, $this->run_cli( 'cleanup', array( 'network' => true ) ) );
		$this->assertSame( 'k', get_option( 'perfdecay_google_key' ) );
		$this->assertFalse( Lifecycle::cleaned() );
	}

	/**
	 * Three sites, one keeping its data: the rest lose theirs.
	 *
	 * @group ms-required
	 */
	public function test_cleanup_network_removes_data_but_keeps_what_a_site_keeps(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$ids = array( self::factory()->blog->create(), self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $ids as $n => $id ) {
			switch_to_blog( $id );
			Lifecycle::install();
			update_option( 'perfdecay_google_key', 'secret' );
			update_option( 'perfdecay_keep_data', 1 === $n ? 1 : 0 );
			update_option( 'perfdecay_report', array( 'day' => '2026-12-19' ) );
			wp_schedule_event( time() + 3600, 'weekly', Lifecycle::CRON_HOOK );
			restore_current_blog();
		}

		$this->assertSame( 0, $this->run_cli( 'cleanup', array( 'network' => true ) ) );
		$this->assertTrue( Lifecycle::cleaned() );
		$this->assertStringContainsString( '(1 kept', WP_CLI::$said[0][1] );

		foreach ( $ids as $n => $id ) {
			switch_to_blog( $id );
			$this->assertFalse( get_option( 'perfdecay_google_key' ) );
			$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
			$table  = $wpdb->prefix . 'perfdecay_pages';
			$exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( 1 === $n, $exists );
			$this->assertSame( 1 === $n, (bool) get_option( 'perfdecay_report' ) );
			restore_current_blog();
		}

		WP_CLI::reset();
		$this->assertSame( 0, $this->run_cli( 'cleanup', array( 'network' => true ) ) );
		delete_site_option( Lifecycle::CLEANED_OPTION );
	}
}
