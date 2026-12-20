<?php
/**
 * Google\Credentials: check, store, describe and forget the service-account key (SPEC F2 step 1 and 3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Google;

use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Tests\TestKey;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/google/TestKey.php';

/**
 * Covers the refusals of step 1, the stored shape, the masked view and forget().
 */
class CredentialsTest extends WP_UnitTestCase {

	private const NOT_SERVICE_ACCOUNT = 'This isn\'t a Google service-account key: the file\'s "type" must be "service_account".';

	public function tear_down() {
		Credentials::assume_openssl( null );
		Credentials::forget();
		parent::tear_down();
	}

	public function test_parse_keeps_only_the_address_and_the_key() {
		$key = Credentials::parse( TestKey::json() );

		$this->assertSame(
			array(
				'client_email' => TestKey::CLIENT_EMAIL,
				'private_key'  => TestKey::private_key(),
			),
			$key
		);
	}

	public function test_openssl_is_available_in_the_sandbox() {
		$this->assertTrue( Credentials::openssl_available() );
	}

	/**
	 * Each refusal gives the error code, status 400 and its text, and never the key.
	 *
	 * @dataProvider refusals
	 *
	 * @param string $json     The file's contents.
	 * @param string $message  The text the owner sees.
	 */
	public function test_refuses_a_bad_key_with_its_reason( $json, $message ) {
		$result = Credentials::parse( $json );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfdecay_bad_key', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
		$this->assertSame( $message, $result->get_error_message() );
		$this->assertStringNotContainsString( $this->pem_body(), $result->get_error_message() );
	}

	/**
	 * The bad key files of step 1, with the text each one gets.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function refusals() {
		return array(
			'larger than 16 KB'      => array( str_repeat( 'a', 16385 ), 'This file is larger than 16 KB.' ),
			'another account type'   => array( TestKey::json( array( 'type' => 'user' ) ), self::NOT_SERVICE_ACCOUNT ),
			'not JSON'               => array( 'not json', self::NOT_SERVICE_ACCOUNT ),
			'no client_email'        => array( TestKey::json( array( 'client_email' => null ) ), 'This key file has no client_email.' ),
			'no private_key'         => array( TestKey::json( array( 'private_key' => null ) ), 'This key file has no private_key.' ),
			'another token_uri'      => array( TestKey::json( array( 'token_uri' => 'https://evil.example/token' ) ), 'This key file names another token address. Only https://oauth2.googleapis.com/token is used.' ),
			'unreadable private_key' => array( TestKey::json( array( 'private_key' => 'not a key' ) ), 'The private key in this file can\'t be read' ),
		);
	}

	public function test_refuses_everything_when_openssl_is_missing() {
		Credentials::assume_openssl( false );

		$result = Credentials::parse( TestKey::json() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfdecay_no_openssl', $result->get_error_code() );
		$this->assertSame(
			"PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it.",
			$result->get_error_message()
		);
	}

	public function test_store_keeps_the_key_out_of_autoload() {
		Credentials::store( Credentials::parse( TestKey::json() ) );

		$this->assertNotFalse( get_option( Credentials::OPTION, false ) );
		$this->assertArrayNotHasKey( Credentials::OPTION, wp_load_alloptions() );
	}

	public function test_describe_shows_the_address_and_never_the_key() {
		Credentials::store( Credentials::parse( TestKey::json() ) );

		$described = Credentials::describe();

		$this->assertSame(
			array(
				'connected_key' => true,
				'client_email'  => TestKey::CLIENT_EMAIL,
			),
			$described
		);
		$this->assertStringNotContainsString( 'PRIVATE KEY', wp_json_encode( $described ) );
	}

	public function test_nothing_stored_reads_as_no_key() {
		$this->assertNull( Credentials::get() );
		$this->assertSame( '', Credentials::client_email() );
		$this->assertSame(
			array(
				'connected_key' => false,
				'client_email'  => '',
			),
			Credentials::describe()
		);
	}

	public function test_a_stored_value_missing_a_field_reads_as_no_key() {
		update_option( Credentials::OPTION, array( 'client_email' => TestKey::CLIENT_EMAIL ), false );

		$this->assertNull( Credentials::get() );
		$this->assertSame( '', Credentials::client_email() );
	}

	public function test_forget_removes_the_key_the_property_and_the_token() {
		Credentials::store( Credentials::parse( TestKey::json() ) );
		update_option( 'perfdecay_google_property', 'sc-domain:example.com', false );
		set_transient( 'perfdecay_google_token', 'token', HOUR_IN_SECONDS );

		Credentials::forget();

		$this->assertNull( Credentials::get() );
		$this->assertSame( '', Credentials::client_email() );
		$this->assertFalse( get_option( 'perfdecay_google_property', false ) );
		$this->assertFalse( get_transient( 'perfdecay_google_token' ) );
	}

	private function pem_body(): string {
		$lines = explode( "\n", TestKey::private_key() );
		return $lines[1];
	}
}
