<?php
/**
 * History: the last report summaries, written at each swap (SPEC §8 F8).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\History;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_UnitTestCase;

require_once __DIR__ . '/../fixtures/decay-lab/DecayLab.php';

/**
 * Runs checks and imports and reads the history they leave.
 */
class HistoryTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->clean();
		Lifecycle::install();
		$this->set_permalink_structure( '/%postname%/' );
		Client::$sleep = static function () {};
		perfdecay_accessible( new \ReflectionProperty( Client::class, 'last' ) )->setValue( null, 0.0 );
		CheckJob::register();
		ImportJob::register();
		CheckJob::$clock = static fn() => new DateTimeImmutable( '2026-12-19 12:00:00', new DateTimeZone( 'UTC' ) );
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

	public function tear_down() {
		DecayLab::stop();
		CheckJob::$clock = null;
		Client::$sleep   = 'usleep';
		delete_transient( Credentials::TOKEN_TRANSIENT );
		Lifecycle::clear_imports();
		$this->clean();
		parent::tear_down();
	}

	private function clean(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		foreach ( array( Lifecycle::VERSION_OPTION, Pages::REPORT_OPTION, Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, Credentials::OPTION, Credentials::PROPERTY_OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	private function check( string $set ): array {
		DecayLab::stop();
		DecayLab::start( $set );
		return Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) );
	}

	private function import(): array {
		$tmp = wp_tempnam( 'perfdecay-import' );
		$raw = (string) file_get_contents( __DIR__ . '/../fixtures/decay-lab/exports/export-previous.csv' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		file_put_contents( $tmp, str_replace( '{home}', untrailingslashit( home_url() ), $raw ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$path = Lifecycle::store_import( $tmp, true );
		$this->assertIsString( $path );
		return Jobs::run_to_end(
			'import',
			array(
				'path'          => $path,
				'compared_with' => 'previous',
			)
		);
	}

	private function entries(): array {
		return History::entries( Pages::report() )['entries'];
	}

	public function test_two_checks_keep_two_entries_and_the_change() {
		$this->check( 'basic' );
		$this->check( 'basic-2' );
		$entries = $this->entries();
		$this->assertCount( 2, $entries );
		$this->assertSame( 5, History::flagged( $entries[0] ) );
		$this->assertSame( 3, $entries[0]['counts']['declining'] );
		$this->assertSame( 1, $entries[0]['counts']['slow'] );
		$this->assertSame( 1, $entries[0]['counts']['recent'] );
		$this->assertSame( 4, History::flagged( $entries[1] ) );
		$this->assertSame( 1, History::change( $entries[0], $entries[1] ) );
		$this->assertNull( History::change( $entries[1], null ) );
		$this->assertTrue( History::comparable( $entries[1], null ) );
	}

	public function test_eleven_swaps_keep_ten() {
		for ( $i = 1; $i <= 11; $i++ ) {
			$report = array(
				'source' => 'google',
				'day'    => 'day-' . $i,
			);
			$this->assertTrue( Pages::swap( $report ) );
		}
		$entries = $this->entries();
		$this->assertCount( History::MAX, $entries );
		$this->assertSame( 'day-11', $entries[0]['day'] );
		$this->assertSame( 'day-2', $entries[9]['day'] );
		$this->assertStringNotContainsString( 'day-1"', (string) get_option( Pages::REPORT_OPTION ) );
	}

	public function test_a_stopped_or_cancelled_check_adds_nothing() {
		$this->check( 'basic' );
		$before = get_option( Pages::REPORT_OPTION );
		DecayLab::stop();
		DecayLab::start( 'basic' );
		DecayLab::fail( '429' );
		$this->assertSame( array( 'result' => 'quota' ), Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ) ) );
		$this->assertSame( $before, get_option( Pages::REPORT_OPTION ) );

		DecayLab::stop();
		DecayLab::start( 'basic' );
		$id = CheckJob::start( 'now' );
		Jobs::run_batch( $id );
		$this->assertTrue( Jobs::cancel() );
		Jobs::run_batch( $id );
		$this->assertSame( $before, get_option( Pages::REPORT_OPTION ) );
	}

	public function test_an_import_is_not_comparable_with_a_check() {
		$this->check( 'basic' );
		$this->import();
		$entries = $this->entries();
		$this->assertCount( 2, $entries );
		$this->assertSame( 'import', $entries[0]['source'] );
		$this->assertNull( $entries[0]['end'] );
		$this->assertNull( History::change( $entries[0], $entries[1] ) );
		$this->assertFalse( History::comparable( $entries[0], $entries[1] ) );

		$this->check( 'basic' );
		$entries = $this->entries();
		$this->assertCount( 3, $entries );
		$this->assertNull( History::change( $entries[0], $entries[1] ) );
	}

	public function test_a_changed_rule_is_not_comparable() {
		$this->check( 'basic' );
		add_filter( 'perfdecay_min_drop', static fn() => 30 );
		$this->check( 'basic' );
		$entries = $this->entries();
		$this->assertNull( History::change( $entries[0], $entries[1] ) );
		$this->assertFalse( History::comparable( $entries[0], $entries[1] ) );
	}

	public function test_site_down_and_cut_are_kept() {
		$this->check( 'site-wide' );
		$this->assertNotSame( 'none', $this->entries()[0]['site_down'] );

		add_filter( 'perfdecay_max_rows', static fn() => 1000 );
		$this->check( 'large' );
		$this->assertContains( 'current', $this->entries()[0]['cut'] );
	}

	public function test_a_v01_report_has_no_entries_and_the_next_swap_writes_one() {
		update_option( Pages::REPORT_OPTION, wp_json_encode( array( 'source' => 'google' ) ), false );
		$this->assertSame(
			array(
				'entries' => array(),
				'bad'     => 0,
			),
			History::entries( Pages::report() )
		);
		$this->check( 'basic' );
		$this->assertCount( 1, $this->entries() );
	}

	public function test_an_unreadable_entry_is_skipped_and_logged_once() {
		$this->check( 'basic' );
		$this->check( 'basic-2' );
		$report            = Pages::report();
		$report['history'] = array( $report['history'][0], $report['history'][1], 'broken' );
		update_option( Pages::REPORT_OPTION, wp_json_encode( $report ), false );
		$stored = get_option( Pages::REPORT_OPTION );
		delete_option( Events::OPTION );

		$read = History::read();
		$this->assertSame( 1, $read['bad'] );
		$this->assertSame( $report['history'][0], $read['entries'][0] );
		$this->assertCount( 2, $read['entries'] );
		$lines = array_filter( Events::lines( 50 ), static fn( $e ) => 'history-unreadable' === $e['code'] );
		$this->assertCount( 1, $lines );
		$this->assertSame( $stored, get_option( Pages::REPORT_OPTION ) );
	}

	public function test_an_entry_holds_no_page_and_stays_small() {
		for ( $i = 0; $i < 11; $i++ ) {
			$this->check( 'basic' );
		}
		$entries = $this->entries();
		$json    = (string) wp_json_encode( $entries[0] );
		$this->assertStringNotContainsString( 'http', $json );
		$this->assertStringNotContainsString( '/guide-a/', $json );
		foreach ( array( 'url', 'title', 'object_id' ) as $key ) {
			$this->assertStringNotContainsString( '"' . $key . '"', $json );
		}
		$this->assertLessThan( 1024, strlen( $json ) );
		$this->assertLessThan( 10240, strlen( (string) wp_json_encode( $entries ) ) );
	}
}
