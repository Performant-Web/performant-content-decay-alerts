<?php
/**
 * The History tab (SPEC §8 F8).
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
use Performant\ContentDecayAlerts\Admin\HistoryTab;
use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_UnitTestCase;

require_once __DIR__ . '/../fixtures/decay-lab/DecayLab.php';

/**
 * Renders the tab after checks and imports.
 */
class HistoryTabTest extends WP_UnitTestCase {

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

	private function tab(): string {
		ob_start();
		HistoryTab::render();
		return (string) ob_get_clean();
	}

	private function cells( string $row ): array {
		preg_match_all( '#<td>(.*?)</td>#s', $row, $m );
		return array_map( 'html_entity_decode', $m[1] );
	}

	private function data_rows( string $html ): array {
		preg_match_all( '#<tr><td>.*?</tr>#s', $html, $m );
		return array_map( array( $this, 'cells' ), $m[0] );
	}

	public function test_two_checks_two_rows_newest_first() {
		$this->check( 'basic' );
		$this->check( 'basic-2' );
		$rows = $this->data_rows( $this->tab() );
		$this->assertCount( 2, $rows );
		$this->assertSame( '5', $rows[0][3] );
		$this->assertSame( '+1', $rows[0][4] );
		$this->assertSame( '4', $rows[1][3] );
		$this->assertSame( '—', $rows[1][4] );
		$this->assertSame( '', $rows[0][10] );
		$this->assertSame( '', $rows[1][10] );
		$this->assertSame( 'Search Console check', $rows[0][1] );
	}

	public function test_an_import_after_a_check_is_not_comparable() {
		$this->check( 'basic' );
		$this->import();
		$rows = $this->data_rows( $this->tab() );
		$this->assertSame( 'Uploaded export', $rows[0][1] );
		$this->assertSame( '—', $rows[0][2] );
		$this->assertStringStartsWith( '— Not comparable', $rows[0][4] );
	}

	public function test_a_changed_rule_is_not_comparable() {
		$this->check( 'basic' );
		add_filter( 'perfdecay_min_drop', static fn() => 30 );
		$this->check( 'basic-2' );
		$rows = $this->data_rows( $this->tab() );
		$this->assertStringStartsWith( '— Not comparable', $rows[0][4] );
	}

	public function test_notes() {
		$this->check( 'site-wide' );
		$this->assertStringContainsString( 'Clicks down across the whole site', $this->tab() );
		add_filter( 'perfdecay_max_rows', static fn() => 1000 );
		$this->check( 'large' );
		$this->assertStringContainsString( 'Some pages with few clicks may be missing', $this->tab() );
	}

	public function test_empty_states() {
		$this->assertStringContainsString( 'No history yet.', $this->tab() );
		$this->assertStringNotContainsString( 'before history was kept', $this->tab() );
		update_option( Pages::REPORT_OPTION, wp_json_encode( array( 'day' => '2026-12-19' ) ), false );
		$html = $this->tab();
		$this->assertStringContainsString( 'No history yet.', $html );
		$this->assertStringContainsString( 'The report on the Losing clicks tab was made before history was kept.', $html );
	}

	public function test_an_unreadable_entry_is_skipped_and_logged() {
		$this->check( 'basic' );
		$this->check( 'basic-2' );
		$report            = Pages::report();
		$report['history'] = array( $report['history'][0], $report['history'][1], 'junk' );
		update_option( Pages::REPORT_OPTION, wp_json_encode( $report ), false );
		$this->assertCount( 2, $this->data_rows( $this->tab() ) );
		$codes = array_column( Events::lines( 50 ), 'code' );
		$this->assertContains( 'history-unreadable', $codes );
	}

	public function test_no_page_query_no_request_and_no_urls_or_key() {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->check( 0 === $i % 2 ? 'basic' : 'basic-2' );
		}
		$queries  = array();
		$requests = 0;
		$q        = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		$h        = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'query', $q );
		add_filter( 'pre_http_request', $h );
		$html = $this->tab();
		remove_filter( 'query', $q );
		remove_filter( 'pre_http_request', $h );
		foreach ( $queries as $sql ) {
			$this->assertStringNotContainsString( 'perfdecay_pages', $sql );
		}
		$this->assertSame( 0, $requests );
		$this->assertStringNotContainsString( '/guide-a/', $html );
		$this->assertStringNotContainsString( 'lab@example.iam.gserviceaccount.com', $html );
		$this->assertStringNotContainsString( 'private_key', $html );
	}

	public function test_a_subscriber_lacks_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( current_user_can( Screen::capability() ) );
	}
}
