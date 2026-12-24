<?php
/**
 * Cli: wp performant-decay import <file> --compared-with, and its exit codes (SPEC §8 F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Cli;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_CLI;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/wp-cli-fake.php';

/**
 * Runs `import` on the decay lab's export files, with a stand-in for WP-CLI's output.
 */
class CliImportTest extends WP_UnitTestCase {

	/**
	 * Temp files made by a test.
	 *
	 * @var string[]
	 */
	private array $temps = array();

	/**
	 * Outbound calls seen (HTTP or mail); the import must make none.
	 *
	 * @var int
	 */
	private int $outbound = 0;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		$this->wipe();
		Lifecycle::install();
		ImportJob::register();
		CheckJob::register();
		WP_CLI::reset();
		$this->outbound = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->outbound;
				return new \WP_Error( 'blocked', 'The import makes no request.' );
			}
		);
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->outbound;
				return true;
			}
		);
	}

	public function tear_down() {
		Lifecycle::clear_imports();
		$this->wipe();
		foreach ( $this->temps as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->drop();
		parent::tear_down();
	}

	private function wipe(): void {
		foreach ( array( Lifecycle::VERSION_OPTION, Pages::REPORT_OPTION, Jobs::OPTION, Jobs::CANCEL, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, Credentials::OPTION, Credentials::PROPERTY_OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function temp( string $contents ): string {
		$path          = wp_tempnam( 'perfdecay-cli' );
		$this->temps[] = $path;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	private function fixture( string $name, string $home = '' ): string {
		$raw = file_get_contents( dirname( __DIR__ ) . '/fixtures/decay-lab/exports/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return str_replace( '{home}', '' !== $home ? $home : untrailingslashit( home_url() ), $raw );
	}

	/**
	 * Run the import; the exit code, or 0 when it returned.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $flags Flags.
	 */
	private function run_import( array $args, array $flags = array( 'compared-with' => 'previous' ) ): int {
		try {
			( new Cli() )->import( $args, $flags );
		} catch ( \PerfdecayCliExit $e ) {
			return $e->getCode();
		}
		return 0;
	}

	private function stored(): int {
		$dir = Lifecycle::uploads_dir();
		return is_string( $dir ) ? count( (array) glob( $dir . 'import-*.csv' ) ) : 0;
	}

	private function said(): string {
		return (string) ( WP_CLI::$said[0][1] ?? '' );
	}

	public function test_a_good_export_makes_an_import_report_and_leaves_the_file_alone(): void {
		$file = $this->temp( $this->fixture( 'export-previous.csv' ) );
		touch( $file, 1000000000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		$md5   = md5_file( $file );
		$mtime = filemtime( $file );

		$this->assertSame( 0, $this->run_import( array( $file ) ) );

		$this->assertSame( 'import', Pages::report()['source'] );
		$this->assertSame( 4, Pages::count_by_status()['recent'] );
		$this->assertSame( $md5, md5_file( $file ) );
		$this->assertSame( $mtime, filemtime( $file ) );
		$this->assertSame( 0, $this->stored() );
		$this->assertSame( 'success', WP_CLI::$said[0][0] );
		$this->assertStringContainsString( 'Report made:', $this->said() );
		$this->assertSame( 0, $this->outbound );
	}

	public function test_a_missing_file_or_no_file_exits_2(): void {
		$this->assertSame( 2, $this->run_import( array() ) );
		WP_CLI::reset();
		$this->assertSame( 2, $this->run_import( array( '/no/such/dir/export.csv' ) ) );
		$this->assertStringContainsString( "can't be opened", $this->said() );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_wrong_compared_with_exits_2(): void {
		$file = $this->temp( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 2, $this->run_import( array( $file ), array( 'compared-with' => 'month' ) ) );
		$this->assertSame( 2, $this->run_import( array( $file ), array() ) );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_one_period_file_exits_1_with_the_refusal(): void {
		$file = $this->temp( $this->fixture( 'one-period.csv' ) );
		$this->assertSame( 1, $this->run_import( array( $file ) ) );
		$this->assertSame( 'This file has one period. In Search Console, choose Compare in the date filter, then export again.', $this->said() );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_saved_key_exits_1_and_stores_nothing(): void {
		update_option( Credentials::OPTION, array( 'client_email' => 'a@b.iam.gserviceaccount.com' ), false );
		$file = $this->temp( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 1, $this->run_import( array( $file ) ) );
		$this->assertSame( 'Disconnect Google first to import a file.', $this->said() );
		$this->assertSame( 0, $this->stored() );
		$this->assertFalse( get_option( Pages::REPORT_OPTION ) );
	}

	public function test_a_running_job_exits_1_and_stores_nothing(): void {
		$this->assertNotWPError( Jobs::start( 'check', array() ) );
		$file = $this->temp( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 1, $this->run_import( array( $file ) ) );
		$this->assertSame( 'Another check or import is running.', $this->said() );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_file_on_another_host_exits_1_and_keeps_the_last_report(): void {
		update_option( Pages::REPORT_OPTION, 'before', false );
		$file = $this->temp( $this->fixture( 'export-previous.csv', 'https://elsewhere.example' ) );
		$this->assertSame( 1, $this->run_import( array( $file ) ) );
		$this->assertSame( 'No page in the uploaded file belongs to ' . home_url() . '.', $this->said() );
		$this->assertSame( 'before', get_option( Pages::REPORT_OPTION ) );
		$this->assertSame( 0, $this->stored() );
		$this->assertSame( 0, $this->outbound );
	}
}
