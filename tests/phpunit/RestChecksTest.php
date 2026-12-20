<?php
/**
 * Rest: Check now, Cancel, status and Ignore (SPEC §8 F7, F4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;
use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';
require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';

/**
 * The check and list routes through rest_do_request(), connected to the lab.
 */
class RestChecksTest extends WP_UnitTestCase {

	private const BASE = '/performant-decay/v1';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::install();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->wipe();
		Client::$sleep = static function () {};
		CheckJob::register();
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
		DecayLab::start( 'basic' );
	}

	public function tear_down() {
		DecayLab::stop();
		Client::$sleep = 'usleep';
		$this->wipe();
		delete_option( Pages::REPORT_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		delete_transient( Credentials::TOKEN_TRANSIENT );
		remove_all_filters( 'perfdecay_max_ignored' );
		$this->drop();
		parent::tear_down();
	}

	private function wipe(): void {
		delete_option( Jobs::OPTION );
		delete_option( Jobs::CANCEL );
		delete_option( Jobs::LOCK );
		delete_option( Events::OPTION );
		delete_option( Status::STATE_OPTION );
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, self::BASE . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function id_of( string $path ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE gen = 0 AND url LIKE %s', Lifecycle::table(), '%' . $wpdb->esc_like( $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function status_of( string $path ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE gen = 0 AND url LIKE %s', Lifecycle::table(), '%' . $wpdb->esc_like( $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_check_starts_then_is_busy_then_cancels() {
		$response = $this->call( 'POST', '/check' );
		$this->assertSame( 202, $response->get_status() );
		$this->assertIsString( $response->get_data()['job'] );
		$this->assertSame( 'check', Jobs::status()['name'] );

		$busy = $this->call( 'POST', '/check' );
		$this->assertSame( 409, $busy->get_status() );
		$this->assertSame( 'perfdecay_busy', $busy->as_error()->get_error_code() );

		$cancel = $this->call( 'POST', '/check/cancel' );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertTrue( $cancel->get_data()['cancelling'] );
		Jobs::run_batch( $response->get_data()['job'], 0 );
		$this->assertNull( Jobs::status() );
	}

	public function test_cancel_with_nothing_running_is_200() {
		$response = $this->call( 'POST', '/check/cancel' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['cancelling'] );
	}

	public function test_check_after_disconnect_is_409_and_asks_nothing() {
		$this->call( 'DELETE', '/google/key' );
		$response = $this->call( 'POST', '/check' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdecay_not_connected', $response->as_error()->get_error_code() );
		$this->assertCount( 0, DecayLab::requests() );
	}

	public function test_status_with_and_without_a_job() {
		$idle = $this->call( 'GET', '/status' )->get_data();
		$this->assertNull( $idle['job'] );
		$this->assertSame( Status::header( Lifecycle::ensure() )['colour'], $idle['header']['colour'] );

		$job = $this->call( 'POST', '/check' )->get_data()['job'];
		Jobs::run_batch( $job, 0 );
		$running = $this->call( 'GET', '/status' )->get_data();
		$this->assertSame( 'check', $running['job']['name'] );
		$this->assertArrayHasKey( 'step', $running['job']['progress'] );
		$this->assertArrayNotHasKey( 'id', $running['job'] );
		$this->assertArrayNotHasKey( 'args', $running['job'] );
	}

	public function test_ignore_and_stop_ignoring() {
		perfdecay_test_seed_report( 'basic' );
		$id = $this->id_of( '/gone/' );

		$response = $this->call(
			'POST',
			'/pages/ignore',
			array(
				'ids'     => array( $id ),
				'ignored' => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'ignored', $this->status_of( '/gone/' ) );
		$this->assertSame( 1, $response->get_data()['counts']['ignored'] );
		$this->assertSame( Pages::count_by_status(), $response->get_data()['counts'] );

		$requests = count( DecayLab::requests() );
		$this->call(
			'POST',
			'/pages/ignore',
			array(
				'ids'     => array( $id ),
				'ignored' => false,
			)
		);
		$this->assertSame( 'declining', $this->status_of( '/gone/' ) );
		$this->assertCount( $requests, DecayLab::requests() );
	}

	public function test_ignore_refuses_bad_ids() {
		perfdecay_test_seed_report( 'basic' );
		$post = fn( array $ids ) => $this->call(
			'POST',
			'/pages/ignore',
			array(
				'ids'     => $ids,
				'ignored' => true,
			)
		)->get_status();
		$this->assertSame( 400, $post( array( 999999 ) ) );
		$this->assertSame( 400, $post( range( 1, 51 ) ) );
	}

	public function test_ignore_is_busy_while_a_job_runs() {
		perfdecay_test_seed_report( 'basic' );
		$this->call( 'POST', '/check' );
		$response = $this->call(
			'POST',
			'/pages/ignore',
			array(
				'ids'     => array( $this->id_of( '/gone/' ) ),
				'ignored' => true,
			)
		);
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfdecay_busy', $response->as_error()->get_error_code() );
		$this->assertSame( 'declining', $this->status_of( '/gone/' ) );
	}

	public function test_ignore_cap() {
		perfdecay_test_seed_report( 'basic' );
		add_filter( 'perfdecay_max_ignored', static fn() => 1 );
		$ignore = fn( string $path ) => $this->call(
			'POST',
			'/pages/ignore',
			array(
				'ids'     => array( $this->id_of( $path ) ),
				'ignored' => true,
			)
		);
		$this->assertSame( 200, $ignore( '/gone/' )->get_status() );
		$second = $ignore( '/guide-a/' );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perfdecay_ignore_cap', $second->as_error()->get_error_code() );
		$this->assertSame( 'declining', $this->status_of( '/guide-a/' ) );
	}

	public function test_roles_and_logged_out() {
		$routes = array(
			array( 'POST', '/check' ),
			array( 'POST', '/check/cancel' ),
			array( 'GET', '/status' ),
			array( 'POST', '/pages/ignore' ),
		);
		$body   = array(
			'ids'     => array( 1 ),
			'ignored' => true,
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $routes as $r ) {
			$this->assertSame( 403, $this->call( $r[0], $r[1], $body )->get_status(), implode( ' ', $r ) );
		}
		wp_set_current_user( 0 );
		foreach ( $routes as $r ) {
			$this->assertSame( 401, $this->call( $r[0], $r[1], $body )->get_status(), implode( ' ', $r ) );
		}
		$this->assertNull( Jobs::status() );
	}
}
