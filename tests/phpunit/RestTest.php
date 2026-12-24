<?php
/**
 * Rest: the Google connection routes (SPEC §8 F2, F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Status;
use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';
require_once dirname( __DIR__ ) . '/fixtures/google/TestKey.php';

/**
 * Covers the four routes through rest_do_request() with the lab.
 */
class RestTest extends WP_UnitTestCase {

	private const BASE = '/performant-decay/v1/google';

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->wipe();
		DecayLab::token();
		DecayLab::sites();
	}

	public function tear_down() {
		DecayLab::stop();
		$this->wipe();
		parent::tear_down();
	}

	private function wipe(): void {
		Credentials::forget();
		delete_option( Jobs::CANCEL );
		delete_option( Jobs::OPTION );
		delete_option( Status::STATE_OPTION );
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, self::BASE . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function save( array $override = array() ) {
		return $this->call( 'POST', '/key', array( 'key' => TestKey::json( $override ) ) );
	}

	private function autoload( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_save_key_connects_with_the_domain_property() {
		$response = $this->save();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'connected', $data['state'] );
		$this->assertSame( 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ), $data['property'] );
		$this->assertSame( $data['property'], get_option( 'perfdecay_google_property' ) );
		$this->assertNotNull( get_option( 'perfdecay_google_key' ) );
		$this->assertContains( $this->autoload( 'perfdecay_google_key' ), array( 'off', 'no', 'auto-off' ) );
		$this->assertContains( $this->autoload( 'perfdecay_google_property' ), array( 'off', 'no', 'auto-off' ) );

		$body = wp_json_encode( $data );
		$this->assertStringContainsString( TestKey::CLIENT_EMAIL, $body );
		$this->assertStringNotContainsString( 'private_key', $body );
		$this->assertStringNotContainsString( strtok( TestKey::private_key(), "\n" ), $body );
	}

	public function test_another_token_host_is_refused_without_a_request() {
		$response = $this->save( array( 'token_uri' => 'https://evil.example/token' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array(), DecayLab::requests() );
		$this->assertFalse( get_option( 'perfdecay_google_key' ) );
	}

	public function test_refused_key_stores_nothing() {
		DecayLab::token( 'refused' );
		$response = $this->save();
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Google rejected this key (it may have been deleted or disabled)', $response->get_data()['message'] );
		$this->assertFalse( get_option( 'perfdecay_google_key' ) );
		$this->assertFalse( get_transient( Credentials::TOKEN_TRANSIENT ) );
	}

	public function test_save_asks_google_for_a_token_even_when_one_is_cached() {
		set_transient(
			Credentials::TOKEN_TRANSIENT,
			array(
				'token' => 'cached-token',
				'for'   => TestKey::CLIENT_EMAIL,
			),
			HOUR_IN_SECONDS
		);
		$response = $this->save();
		$this->assertSame( 200, $response->get_status() );

		$token_requests = array_filter(
			DecayLab::requests(),
			static fn( array $request ): bool => 'https://oauth2.googleapis.com/token' === $request['url']
		);
		$this->assertCount( 1, $token_requests );
	}

	public function test_unreachable_google_stores_nothing() {
		DecayLab::token( 'timeout' );
		$response = $this->save();
		$this->assertSame( 502, $response->get_status() );
		$this->assertStringStartsWith( 'Could not reach Google: ', $response->get_data()['message'] );
		$this->assertFalse( get_option( 'perfdecay_google_key' ) );
	}

	public function test_no_visible_property_keeps_the_key_and_a_second_save_is_refused() {
		DecayLab::sites( 'none' );
		$response = $this->save();
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'key', $data['state'] );
		$this->assertStringContainsString( "can't see", $data['message'] );
		$this->assertNotFalse( get_option( 'perfdecay_google_key' ) );

		$again = $this->save();
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfdecay_has_key', $again->get_data()['code'] );
	}

	public function test_two_prefixes_then_choose() {
		update_option( 'home', 'http://example.org/blog' );
		DecayLab::sites( 'two-prefixes' );
		$data = $this->save()->get_data();
		$this->assertSame( 'key', $data['state'] );
		$this->assertCount( 2, $data['candidates'] );

		$bad = $this->call( 'POST', '/property', array( 'siteUrl' => 'https://other.example/' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertFalse( get_option( 'perfdecay_google_property' ) );

		$ok = $this->call( 'POST', '/property', array( 'siteUrl' => $data['candidates'][0] ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'connected', $ok->get_data()['state'] );
		$this->assertSame( $data['candidates'][0], get_option( 'perfdecay_google_property' ) );
	}

	public function test_properties_without_a_key_and_with_the_api_off() {
		$none = $this->call( 'GET', '/properties' );
		$this->assertSame( 409, $none->get_status() );
		$this->assertSame( 'perfdecay_no_key', $none->get_data()['code'] );

		DecayLab::sites( 'none' );
		$this->save();
		DecayLab::sites( 'api-disabled' );
		$off = $this->call( 'GET', '/properties' );
		$this->assertSame( 502, $off->get_status() );
		$this->assertSame( 'The Search Console API is not switched on in your Google project', $off->get_data()['message'] );
	}

	public function test_property_without_a_key_is_409() {
		$this->assertSame( 409, $this->call( 'POST', '/property', array( 'siteUrl' => 'x' ) )->get_status() );
	}

	public function test_disconnect_clears_the_connection_and_keeps_the_report() {
		$this->save();
		update_option( 'perfdecay_weekly', 1, false );
		update_option( 'perfdecay_email', 1, false );
		update_option( 'perfdecay_report', '{"day":"2026-12-17"}', false );
		wp_schedule_event( time() + 3600, 'weekly', Lifecycle::CRON_HOOK );
		wp_schedule_single_event( time() + 7200, Lifecycle::CRON_HOOK );
		Status::update_state(
			array(
				'failure'      => array( 'reason' => 'access' ),
				'email_failed' => true,
			)
		);

		$response = $this->call( 'DELETE', '/key' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'state' => 'none' ), $response->get_data() );
		$this->assertFalse( get_option( 'perfdecay_google_key' ) );
		$this->assertFalse( get_option( 'perfdecay_google_property' ) );
		$this->assertFalse( get_transient( Credentials::TOKEN_TRANSIENT ) );
		$this->assertSame( 0, (int) get_option( 'perfdecay_weekly' ) );
		$this->assertSame( 0, (int) get_option( 'perfdecay_email' ) );
		$this->assertArrayNotHasKey( Lifecycle::CRON_HOOK, array_merge( ...array_values( array_filter( _get_cron_array() ) ) ) );
		$this->assertNull( Status::state()['failure'] );
		$this->assertFalse( Status::state()['email_failed'] );
		$this->assertSame( '{"day":"2026-12-17"}', get_option( 'perfdecay_report' ) );
	}

	public function test_disconnect_cancels_a_running_job() {
		Jobs::register(
			'rest-test',
			array(
				'batch'   => fn() => array(
					'done'     => false,
					'cursor'   => array(),
					'progress' => array(),
				),
				'cleanup' => fn() => null,
			)
		);
		Jobs::start( 'rest-test' );
		$this->call( 'DELETE', '/key' );
		$this->assertNotFalse( get_option( Jobs::CANCEL ) );
	}

	public function test_roles_and_logged_out() {
		$routes = array(
			array( 'POST', '/key' ),
			array( 'DELETE', '/key' ),
			array( 'GET', '/properties' ),
			array( 'POST', '/property' ),
		);
		$junk   = array(
			'key'     => 'x',
			'siteUrl' => 'x',
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $routes as $r ) {
			$this->assertSame( 403, $this->call( $r[0], $r[1], $junk )->get_status(), implode( ' ', $r ) );
		}
		wp_set_current_user( 0 );
		foreach ( $routes as $r ) {
			$this->assertSame( 401, $this->call( $r[0], $r[1], $junk )->get_status(), implode( ' ', $r ) );
		}
	}

	private function settings( array $params ) {
		$request = new WP_REST_Request( 'POST', '/performant-decay/v1/settings' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function connect(): void {
		Credentials::store( Credentials::parse( TestKey::json() ) );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
	}

	public function test_settings_refuse_the_switches_when_not_connected() {
		$this->assertSame( 409, $this->settings( array( 'weekly' => true ) )->get_status() );
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertSame( 200, $this->settings( array( 'keep_data' => true ) )->get_status() );
		$this->assertSame( '1', (string) get_option( 'perfdecay_keep_data' ) );
		$this->assertSame( 'off', $this->autoload( 'perfdecay_keep_data' ) );
		$this->assertSame( 400, $this->settings( array() )->get_status() );
	}

	public function test_settings_weekly_and_email() {
		$this->connect();
		update_option( 'perfdecay_email', 0, false );
		$this->assertSame( 400, $this->settings( array( 'email' => true ) )->get_status() );
		$this->assertSame( '0', (string) get_option( 'perfdecay_email' ) );
		$this->assertSame( 200, $this->settings( array( 'weekly' => true ) )->get_status() );
		$this->assertNotFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertSame( 200, $this->settings( array( 'email' => true ) )->get_status() );
		$this->assertSame( '1', (string) get_option( 'perfdecay_email' ) );
		Status::update_state( array( 'email_failed' => true ) );
		$this->settings( array( 'email' => false ) );
		$this->assertFalse( Status::state()['email_failed'] );
		$this->settings( array( 'email' => true ) );
		$answer = $this->settings( array( 'weekly' => false ) );
		$this->assertSame(
			array(
				'weekly'    => false,
				'email'     => false,
				'keep_data' => false,
			),
			$answer->get_data()
		);
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->settings( array( 'weekly' => true ) );
		$this->assertSame( '0', (string) get_option( 'perfdecay_email' ) );
	}

	public function test_settings_roles_and_logged_out() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->settings( array( 'keep_data' => true ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->settings( array( 'keep_data' => true ) )->get_status() );
	}
}
