<?php
/**
 * ImportJob: a stored export read into staging rows, judged and swapped (SPEC §8 F6).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Jobs;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_UnitTestCase;

/**
 * Runs the whole job on the fixture exports.
 */
class ImportJobTest extends WP_UnitTestCase {

	/**
	 * Outbound requests and emails seen.
	 *
	 * @var array<int,string>
	 */
	private array $calls = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		foreach ( array( Lifecycle::VERSION_OPTION, Pages::REPORT_OPTION, Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, Credentials::OPTION ) as $option ) {
			delete_option( $option );
		}
		Lifecycle::install();
		$this->set_permalink_structure( '/%postname%/' );
		ImportJob::register();
		$this->calls = array();
		add_filter( 'pre_http_request', array( $this, 'record_http' ), 1, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'record_mail' ), 1 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'record_http' ), 1 );
		remove_filter( 'pre_wp_mail', array( $this, 'record_mail' ), 1 );
		foreach ( array( Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, Pages::REPORT_OPTION, Credentials::OPTION ) as $option ) {
			delete_option( $option );
		}
		Lifecycle::clear_imports();
		$this->drop();
		parent::tear_down();
	}

	public function record_http( $pre, $args, $url ) {
		$this->calls[] = $url;
		return new \WP_Error( 'blocked', 'No requests in this test.' );
	}

	public function record_mail( $pre ) {
		$this->calls[] = 'mail';
		return false;
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Store a file the way the callers do.
	 *
	 * @param string $contents File contents, with {home} replaced.
	 */
	private function stored( string $contents ): string {
		$tmp = wp_tempnam( 'perfdecay-import' );
		file_put_contents( $tmp, str_replace( '{home}', untrailingslashit( home_url() ), $contents ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$path = Lifecycle::store_import( $tmp, true );
		$this->assertIsString( $path );
		return $path;
	}

	private function fixture( string $name ): string {
		return $this->stored( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/decay-lab/exports/' . $name ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	private function run_import( string $path, string $with, ?callable $tick = null ) {
		return Jobs::run_to_end(
			'import',
			array(
				'path'          => $path,
				'compared_with' => $with,
			),
			$tick
		);
	}

	/**
	 * A generated export of N lines with distinct pages.
	 *
	 * @param int $lines Data lines.
	 */
	private function big( int $lines ): string {
		$out = "Top pages,a,b,c,d,e,f,g,h\n";
		for ( $i = 1; $i <= $lines; $i++ ) {
			$out .= "{home}/p$i/,10,20,100,200,1%,1%,3,3\n";
		}
		return $this->stored( $out );
	}

	/**
	 * Flagged live rows as [ path => [ status, lost ] ], in report order.
	 */
	private function flagged(): array {
		$out = array();
		foreach ( Pages::flagged( 1, 100 )['rows'] as $row ) {
			$out[ wp_parse_url( $row['url'], PHP_URL_PATH ) ] = array( $row['status'], (int) $row['lost'] );
		}
		return $out;
	}

	private function live_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE gen = 0', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function staged(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE gen = 1', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function seed_report(): array {
		$this->run_import( $this->fixture( 'export-previous.csv' ), 'previous' );
		return array( Pages::report(), get_option( Pages::REPORT_OPTION ), $this->flagged() );
	}

	public function test_previous_export_gives_the_flagged_pages_in_order() {
		$path = $this->fixture( 'export-previous.csv' );
		$this->assertSame( array( 'result' => 'finished' ), $this->run_import( $path, 'previous' ) );

		$this->assertSame(
			array(
				'/seasonal/' => array( 'recent', 135 ),
				'/gone/'     => array( 'recent', 40 ),
				'/guide-a/'  => array( 'recent', 39 ),
				'/new-post/' => array( 'recent', 26 ),
			),
			$this->flagged()
		);
		$this->assertSame( array_keys( $this->flagged() ), array( '/seasonal/', '/gone/', '/guide-a/', '/new-post/' ) );
		$report = Pages::report();
		$this->assertSame( 'import', $report['source'] );
		$this->assertNull( $report['end'] );
		$this->assertSame( 'previous', $report['compared_with'] );
		$this->assertFileDoesNotExist( $path );
		$this->assertSame( 0, $this->staged() );
		$this->assertSame( 'finished', Status::state()['last_import_result']['result'] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_year_export_gives_slow_pages_and_a_low_one() {
		$this->assertSame( 'finished', $this->run_import( $this->fixture( 'export-year.csv' ), 'year' )['result'] );
		$this->assertSame(
			array(
				'/gone/'    => array( 'slow', 60 ),
				'/guide-a/' => array( 'slow', 59 ),
				'/guide-b/' => array( 'slow', 58 ),
			),
			$this->flagged()
		);
		$low = Pages::all(
			array(
				'status'   => 'low',
				'per_page' => 50,
			)
		)['rows'];
		$this->assertContains( '/new-post/', array_map( static fn( $r ) => wp_parse_url( $r['url'], PHP_URL_PATH ), $low ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_no_pages_on_this_host_changes_nothing() {
		$before = $this->seed_report();
		$path   = $this->stored( "Top pages,a,b,c,d,e,f,g,h\nhttps://other.example/x/,1,1,1,1,1%,1%,1,1\n" );
		$this->assertSame( 'no-pages', $this->run_import( $path, 'previous' )['result'] );

		$this->assertSame( 'no-pages', Status::state()['last_import_result']['result'] );
		$this->assertSame( $before, array( Pages::report(), get_option( Pages::REPORT_OPTION ), $this->flagged() ) );
		$this->assertSame( 0, $this->staged() );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_a_file_deleted_between_batches_is_file_lost() {
		$before = $this->seed_report();
		$path   = $this->big( 700 );
		$result = $this->run_import(
			$path,
			'previous',
			static function () use ( $path ) {
				wp_delete_file( $path );
			}
		);
		$this->assertSame( 'file-lost', $result['result'] );
		$this->assertSame( 'file-lost', Status::state()['last_import_result']['result'] );
		$this->assertSame( $before, array( Pages::report(), get_option( Pages::REPORT_OPTION ), $this->flagged() ) );
		$this->assertSame( 0, $this->staged() );
	}

	public function test_max_rows_cuts_both_periods() {
		add_filter( 'perfdecay_max_rows', static fn() => 500 );
		$path = $this->big( 600 );
		$this->assertSame( 'finished', $this->run_import( $path, 'previous' )['result'] );
		$report = Pages::report();
		$this->assertSame( 500, $this->live_count() );
		$this->assertSame(
			array(
				'current'  => true,
				'previous' => true,
			),
			$report['cut']
		);
		$this->assertSame( 500, $report['max_rows'] );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_bad_lines_are_counted() {
		$path = $this->stored( "Top pages,a,b,c,d,e,f,g,h\n{home}/a/,1,1,10,10,1%,1%,3,3\nbroken line\n{home}/b/,x,1,10,10,1%,1%,3,3\n" );
		$this->run_import( $path, 'previous' );
		$this->assertSame( 2, Pages::report()['bad_lines'] );
	}

	public function test_a_batch_reads_at_most_500_lines() {
		$path    = $this->big( 1200 );
		$offsets = array();
		$this->run_import(
			$path,
			'previous',
			static function ( $progress ) use ( &$offsets ) {
				$offsets[] = $progress['rows_read'];
			}
		);
		$this->assertSame( array( 0, 500, 1000, 1200 ), array_slice( $offsets, 0, 4 ) );
		$this->assertSame( 1200, $this->live_count() );
	}

	public function test_cancel_leaves_the_report_and_no_file() {
		$before = $this->seed_report();
		$line   = Status::state()['last_import_result'];
		$path   = $this->big( 1200 );
		$result = $this->run_import(
			$path,
			'previous',
			static function ( $progress ) {
				if ( 500 === $progress['rows_read'] ) {
					Jobs::cancel();
				}
			}
		);
		$this->assertSame( 'cancelled', $result['result'] );
		$this->assertSame( $before, array( Pages::report(), get_option( Pages::REPORT_OPTION ), $this->flagged() ) );
		$this->assertSame( 0, $this->staged() );
		$this->assertFileDoesNotExist( $path );
		$this->assertSame( $line, Status::state()['last_import_result'] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_saved_key_refuses_and_deletes_the_file() {
		update_option(
			Credentials::OPTION,
			array(
				'client_email' => 'lab@example.iam.gserviceaccount.com',
				'private_key'  => 'unused',
			),
			false
		);
		$path  = $this->fixture( 'export-previous.csv' );
		$error = ImportJob::start( $path, 'previous' );
		$this->assertWPError( $error );
		$this->assertSame( 'perfdecay_has_key', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_a_bad_comparison_is_a_400_and_deletes_the_file() {
		$path  = $this->fixture( 'export-previous.csv' );
		$error = ImportJob::start( $path, 'nonsense' );
		$this->assertSame( 'rest_invalid_param', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertFileDoesNotExist( $path );
	}
}
