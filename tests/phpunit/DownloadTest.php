<?php
/**
 * Download CSV: the streamed file, its refusals and its budget (SPEC §8 F9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Admin\Download;
use Performant\ContentDecayAlerts\Cli;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Tests\TestKey;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';
require_once dirname( __DIR__ ) . '/fixtures/CountingStream.php';

/**
 * Runs on the seeded `basic` report.
 */
class DownloadTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::install();
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
	}

	public function tear_down() {
		$this->drop();
		delete_option( Pages::REPORT_OPTION );
		$_GET = array();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Run stream() into memory.
	 *
	 * @param string $query Request arguments as a query string.
	 * @return array{0:int,1:array<int,array<int,string>>} Status and the CSV lines.
	 */
	private function fetch( string $query ): array {
		$args = array();
		wp_parse_str( $query, $args );
		$h      = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$status = Download::stream( $args, $h );
		rewind( $h );
		$text = (string) stream_get_contents( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$text  = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		$lines = '' === $text ? array() : array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), array_filter( explode( "\n", $text ), 'strlen' ) );
		return array( $status, $lines );
	}

	public function test_losing_tab_is_the_flagged_rows_by_loss(): void {
		list( $status, $lines ) = $this->fetch( 'tab=losing&status=dip&orderby=cur_clicks' );
		$this->assertSame( 200, $status );
		$this->assertCount( 5, $lines );
		$this->assertSame( 'url', $lines[0][0] );
		$paths = array();
		$lost  = array();
		foreach ( array_slice( $lines, 1 ) as $line ) {
			$paths[] = wp_parse_url( $line[0], PHP_URL_PATH );
			$lost[]  = $line[6];
		}
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), $paths );
		$this->assertSame( array( '60', '59', '58', '26' ), $lost );
	}

	public function test_all_tab_filters(): void {
		list( , $lines ) = $this->fetch( 'tab=all&status=dip' );
		$this->assertCount( 2, $lines );
		$this->assertSame( '/seasonal/', wp_parse_url( $lines[1][0], PHP_URL_PATH ) );
		list( , $lines ) = $this->fetch( 'tab=all' );
		$this->assertCount( 9, $lines );
		list( $status, $lines ) = $this->fetch( 'tab=all&s=zzz-no-match' );
		$this->assertSame( 200, $status );
		$this->assertCount( 1, $lines );
	}

	public function test_no_report_is_409(): void {
		perfdecay_test_empty_table();
		list( $status, $lines ) = $this->fetch( 'tab=all' );
		$this->assertSame( 409, $status );
		$this->assertSame( array(), $lines );
	}

	public function test_bad_arguments_are_400_and_write_nothing(): void {
		foreach ( array( 'tab=all&status=nonsense', 'tab=history', 'tab=all&orderby=url', 'tab=all&order=sideways' ) as $query ) {
			list( $status, $lines ) = $this->fetch( $query );
			$this->assertSame( 400, $status, $query );
			$this->assertSame( array(), $lines );
		}
	}

	/**
	 * The requests handle() refuses.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function refused(): array {
		return array(
			'subscriber'  => array( 'subscriber' ),
			'logged out'  => array( 'out' ),
			'no nonce'    => array( 'no-nonce' ),
			'wrong nonce' => array( 'wrong-nonce' ),
		);
	}

	/**
	 * Each refusal is a 403 with no page URL in it.
	 *
	 * @dataProvider refused
	 * @param string $kind Which refusal.
	 */
	public function test_handle_answers_403( string $kind ): void {
		$role = 'subscriber' === $kind ? 'subscriber' : 'administrator';
		wp_set_current_user( 'out' === $kind ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		$_GET = array( 'tab' => 'all' );
		if ( 'wrong-nonce' === $kind ) {
			$_GET['_wpnonce'] = wp_create_nonce( 'something_else' );
		} elseif ( 'no-nonce' !== $kind ) {
			$_GET['_wpnonce'] = wp_create_nonce( Download::ACTION );
		}
		add_filter(
			'wp_die_handler',
			static fn() => static function ( $message, $title, $args ) {
				throw new \WPDieException( (string) $message, (int) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
		try {
			Download::handle();
			$this->fail( 'Expected a refusal.' );
		} catch ( \WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
			$this->assertStringNotContainsString( home_url(), $e->getMessage() );
		}
	}

	public function test_31000_rows_in_31_queries(): void {
		global $wpdb;
		perfdecay_test_empty_table();
		perfdecay_test_seed_rows( 31000 );
		$h      = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$before = $wpdb->num_queries;
		$status = Download::stream( array( 'tab' => 'all' ), $h );
		$this->assertSame( 200, $status );
		$this->assertLessThanOrEqual( 31, $wpdb->num_queries - $before );
		rewind( $h );
		$n = 0;
		while ( false !== fgets( $h ) ) {
			++$n;
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->assertSame( 31001, $n );
	}

	public function test_no_side_effects_and_live_rows_only(): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table(),
			array(
				'gen'      => 1,
				'url_hash' => md5( 'staged' ),
				'url'      => home_url( '/staged/' ),
				'status'   => 'steady',
			)
		);
		$http  = 0;
		$mails = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$http ) {
				++$http;
				return new \WP_Error( 'no', 'no' );
			}
		);
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mails ) {
				++$mails;
				return false;
			}
		);
		$report = get_option( Pages::REPORT_OPTION );
		$state  = get_option( 'perfdecay_state' );
		$result = $this->fetch( 'tab=all' );
		$lines  = $result[1];
		$this->assertCount( 9, $lines );
		$this->assertStringNotContainsString( '/staged/', (string) wp_json_encode( $lines ) );
		$this->assertSame( 0, $http );
		$this->assertSame( 0, $mails );
		$this->assertSame( $report, get_option( Pages::REPORT_OPTION ) );
		$this->assertSame( $state, get_option( 'perfdecay_state' ) );
	}

	public function test_memory_stays_flat_across_chunks(): void {
		global $wpdb;
		perfdecay_test_empty_table();
		perfdecay_test_seed_rows( 31000 );
		stream_wrapper_register( 'perfdecaycount', CountingStream::class );
		try {
			CountingStream::reset();
			$h      = fopen( 'perfdecaycount://sink', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$before = $wpdb->num_queries;
			$status = Download::stream( array( 'tab' => 'all' ), $h );
			$used   = $wpdb->num_queries - $before;
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		} finally {
			stream_wrapper_unregister( 'perfdecaycount' );
		}
		$this->assertSame( 200, $status );
		$this->assertLessThanOrEqual( 31, $used );
		$samples = CountingStream::$samples;
		$this->assertGreaterThanOrEqual( 31, count( $samples ) );
		$this->assertLessThan( 1048576, $samples[30] - $samples[4], 'Memory grew by ' . ( $samples[30] - $samples[4] ) . ' bytes with ' . $used . ' queries.' );
	}

	public function test_the_file_holds_neither_the_key_nor_the_address(): void {
		Credentials::store( Credentials::parse( TestKey::json() ) );
		$key = (array) json_decode( TestKey::json(), true );
		$h   = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$this->assertSame( 200, Download::stream( array( 'tab' => 'all' ), $h ) );
		rewind( $h );
		$text = (string) stream_get_contents( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->assertNotSame( '', (string) ( $key['private_key'] ?? '' ) );
		$this->assertNotSame( '', (string) ( $key['client_email'] ?? '' ) );
		$this->assertStringNotContainsString( 'BEGIN PRIVATE KEY', $text );
		$this->assertStringNotContainsString( (string) $key['private_key'], $text );
		$this->assertStringNotContainsString( (string) $key['client_email'], $text );
	}

	public function test_losing_lines_equal_the_cli_items_in_all_ten_columns(): void {
		$items = perfdecay_accessible( new \ReflectionMethod( Cli::class, 'items' ) );
		$want  = $items->invoke( new Cli(), 'flagged' );

		$this->assertNotEmpty( $want );
		list( , $lines ) = $this->fetch( 'tab=losing' );
		$this->assertSame( array_keys( $want[0] ), $lines[0] );
		$lines = array_slice( $lines, 1 );
		$this->assertCount( count( $want ), $lines );
		foreach ( $want as $i => $item ) {
			$this->assertCount( 10, $lines[ $i ] );
			$this->assertSame( array_map( 'strval', array_values( $item ) ), $lines[ $i ], 'Line ' . $i );
		}
	}

	public function test_a_failed_open_has_its_own_text(): void {
		$m = perfdecay_accessible( new \ReflectionMethod( Download::class, 'message' ) );
		$this->assertSame( 'The download could not be started. Please try again.', $m->invoke( null, 500 ) );
	}
}
