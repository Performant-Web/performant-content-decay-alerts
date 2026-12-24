<?php
/**
 * Rest: POST /import and its refusals (SPEC §8 F6, F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Jobs\ImportJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The import route through rest_do_request().
 */
class RestImportTest extends WP_UnitTestCase {

	private const BASE = '/performant-decay/v1/import';

	/**
	 * Temp files made by a test.
	 *
	 * @var string[]
	 */
	private array $temps = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		$this->wipe();
		Lifecycle::install();
		ImportJob::register();
		CheckJob::register();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->wipe();
		Lifecycle::clear_imports();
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
		$path          = wp_tempnam( 'perfdecay-up' );
		$this->temps[] = $path;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	private function fixture( string $name ): string {
		$raw = file_get_contents( dirname( __DIR__ ) . '/fixtures/decay-lab/exports/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return str_replace( '{home}', untrailingslashit( home_url() ), $raw );
	}

	private function upload( ?string $contents, array $params = array( 'compared_with' => 'previous' ), int $error = UPLOAD_ERR_OK ) {
		$request = new WP_REST_Request( 'POST', self::BASE );
		$request->set_body_params( $params );
		if ( null !== $contents ) {
			$path = $this->temp( $contents );
			$request->set_file_params(
				array(
					'file' => array(
						'name'     => 'export.csv',
						'type'     => 'text/csv',
						'tmp_name' => $path,
						'error'    => $error,
						'size'     => strlen( $contents ),
					),
				)
			);
		}
		return rest_do_request( $request );
	}

	private function stored(): int {
		$dir = Lifecycle::uploads_dir();
		return is_string( $dir ) ? count( (array) glob( $dir . 'import-*.csv' ) ) : 0;
	}

	private function rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE gen = 1', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_good_export_starts_the_import() {
		$response = $this->upload( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 'import', Jobs::status()['name'] );
		$this->assertSame( 'import', $response->get_data()['job']['name'] );
		$this->assertSame( 1, $this->stored() );
	}

	public function test_each_refusal_is_400_and_stores_nothing() {
		update_option( Pages::REPORT_OPTION, 'before', false );
		$cases = array(
			'perfdecay_too_large'  => array( str_repeat( 'a', 2097153 ), 'This file is larger than 2 MB.' ),
			'perfdecay_one_period' => array( $this->fixture( 'one-period.csv' ), 'This file has one period. In Search Console, choose Compare in the date filter, then export again.' ),
			'perfdecay_not_export' => array( $this->fixture( 'not-an-export.csv' ), "This doesn't look like the Pages table of a Search Console export." ),
		);
		foreach ( $cases as $code => $case ) {
			$response = $this->upload( $case[0] );
			$this->assertSame( 400, $response->get_status(), $code );
			$this->assertSame( $code, $response->as_error()->get_error_code() );
			$this->assertSame( $case[1], $response->as_error()->get_error_message() );
		}
		$ini = $this->upload( 'x', array( 'compared_with' => 'previous' ), UPLOAD_ERR_INI_SIZE );
		$this->assertSame( 'perfdecay_too_large', $ini->as_error()->get_error_code() );
		$none = $this->upload( null );
		$this->assertSame( 400, $none->get_status() );
		$this->assertSame( 'perfdecay_not_export', $none->as_error()->get_error_code() );

		$this->assertSame( 0, $this->stored() );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 'before', get_option( Pages::REPORT_OPTION ) );
	}

	public function test_a_saved_key_is_409_and_stores_nothing() {
		update_option( Credentials::OPTION, array( 'client_email' => 'a@b.iam.gserviceaccount.com' ), false );
		$response = $this->upload( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdecay_has_key', $response->as_error()->get_error_code() );
		$this->assertSame( 'Disconnect Google first to import a file.', $response->as_error()->get_error_message() );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_a_running_job_is_409_and_stores_nothing() {
		$this->assertNotWPError( Jobs::start( 'check', array() ) );
		$response = $this->upload( $this->fixture( 'export-previous.csv' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdecay_busy', $response->as_error()->get_error_code() );
		$this->assertSame( 0, $this->stored() );
	}

	public function test_compared_with_missing_or_other_is_rest_invalid_param() {
		// Core's own codes: a missing required param is rest_missing_callback_param, a bad value rest_invalid_param.
		$cases = array(
			'rest_missing_callback_param' => array(),
			'rest_invalid_param'          => array( 'compared_with' => 'month' ),
		);
		foreach ( $cases as $code => $params ) {
			$response = $this->upload( $this->fixture( 'export-previous.csv' ), $params );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( $code, $response->as_error()->get_error_code() );
		}
		$this->assertSame( 0, $this->stored() );
	}

	public function test_subscriber_403_and_logged_out_401() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->upload( $this->fixture( 'export-previous.csv' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->upload( $this->fixture( 'export-previous.csv' ) )->get_status() );
		$this->assertSame( 0, $this->stored() );
	}
}
