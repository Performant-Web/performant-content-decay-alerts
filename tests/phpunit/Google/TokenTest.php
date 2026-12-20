<?php
/**
 * Google\Token: the signed JWT, the access token and its cache (SPEC F2 step 2 and 3, F3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Google;

use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Google\Token;
use Performant\ContentDecayAlerts\Tests\TestKey;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/google/TestKey.php';

/**
 * Covers the JWT's shape and signature, the cache, and every failure answer.
 */
class TokenTest extends WP_UnitTestCase {

	private const NOW = 1766102400;

	/**
	 * Requests seen by the filter: url and args.
	 *
	 * @var array[]
	 */
	private $requests = array();

	public function set_up() {
		parent::set_up();
		$this->requests = array();
		Token::forget();
	}

	public function tear_down() {
		Credentials::assume_openssl( null );
		Token::forget();
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function key( string $email = TestKey::CLIENT_EMAIL ): array {
		return array(
			'client_email' => $email,
			'private_key'  => TestKey::private_key(),
		);
	}

	private function answer( $response ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $response ) {
				$this->requests[] = array( $url, $args );
				return $response;
			},
			10,
			3
		);
	}

	private function ok(): array {
		return $this->http( 200, '{"access_token":"ya29.test","expires_in":3599}' );
	}

	private function http( int $code, string $body ): array {
		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => $body,
			'headers'  => array(),
		);
	}

	private function decode( string $part ): array {
		return json_decode( base64_decode( strtr( $part, '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_jwt_has_the_documented_parts_and_verifies() {
		$jwt = Token::jwt( $this->key(), self::NOW );

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $jwt );
		list( $header, $claims, $signature ) = explode( '.', $jwt );

		$this->assertSame(
			array(
				'alg' => 'RS256',
				'typ' => 'JWT',
			),
			$this->decode( $header )
		);
		$this->assertSame(
			array(
				'iss'   => TestKey::CLIENT_EMAIL,
				'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
				'aud'   => 'https://oauth2.googleapis.com/token',
				'iat'   => self::NOW,
				'exp'   => self::NOW + 3600,
			),
			$this->decode( $claims )
		);

		$raw    = base64_decode( strtr( $signature, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$public = openssl_pkey_get_details( openssl_pkey_get_private( TestKey::private_key() ) )['key'];
		$this->assertSame( 1, openssl_verify( "$header.$claims", $raw, $public, OPENSSL_ALGO_SHA256 ) );

		// RS256 (PKCS#1 v1.5) is deterministic: the same input gives the same signature.
		openssl_sign( "$header.$claims", $expected, TestKey::private_key(), OPENSSL_ALGO_SHA256 );
		$this->assertSame( $expected, $raw );
	}

	public function test_jwt_with_an_unusable_key_is_refused() {
		$bad = array(
			'client_email' => 'a@b',
			'private_key'  => 'nonsense',
		);
		$jwt = Token::jwt( $bad, self::NOW );

		$this->assertWPError( $jwt );
		$this->assertSame( 'perfdecay_token_refused', $jwt->get_error_code() );
	}

	public function test_get_requests_once_and_then_uses_the_cache() {
		$this->answer( $this->ok() );

		$this->assertSame( 'ya29.test', Token::get( $this->key() ) );
		$this->assertSame( 'ya29.test', Token::get( $this->key() ) );

		$this->assertCount( 1, $this->requests );
		list( $url, $args ) = $this->requests[0];
		$this->assertSame( 'https://oauth2.googleapis.com/token', $url );
		$this->assertSame( 'urn:ietf:params:oauth:grant-type:jwt-bearer', $args['body']['grant_type'] );
		$this->assertNotEmpty( $args['body']['assertion'] );
		$this->assertSame( 15, $args['timeout'] );
		$this->assertSame( 2 * MB_IN_BYTES, $args['limit_response_size'] );
	}

	public function test_renew_makes_a_new_request() {
		$this->answer( $this->ok() );
		Token::get( $this->key() );
		Token::get( $this->key(), true );

		$this->assertCount( 2, $this->requests );
	}

	public function test_a_token_for_another_address_is_not_used() {
		$this->answer( $this->ok() );
		Token::get( $this->key( 'one@x.iam.gserviceaccount.com' ) );
		Token::get( $this->key( 'two@x.iam.gserviceaccount.com' ) );

		$this->assertCount( 2, $this->requests );
	}

	public function test_a_refused_assertion() {
		$this->answer(
			$this->http( 400, '{"error":"invalid_grant"}' )
		);
		$this->assert_failure( 'perfdecay_token_refused', 'Google rejected this key (it may have been deleted or disabled)' );
	}

	public function test_a_timeout() {
		$this->answer( new WP_Error( 'http_request_failed', 'Operation timed out' ) );
		$this->assert_failure( 'perfdecay_token_unreachable', 'Could not reach Google: Operation timed out' );
	}

	public function test_a_503() {
		$this->answer(
			$this->http( 503, '' )
		);
		$this->assert_failure( 'perfdecay_token_unreachable', 'Could not reach Google: HTTP 503' );
	}

	public function test_a_body_that_is_not_json() {
		$this->answer(
			$this->http( 200, 'not json' )
		);
		$error = Token::get( $this->key() );

		$this->assertWPError( $error );
		$this->assertSame( 'perfdecay_token_unreachable', $error->get_error_code() );
		$this->assertFalse( get_transient( Credentials::TOKEN_TRANSIENT ) );
		$this->assert_no_secret( $error->get_error_message() );
	}

	public function test_without_openssl_no_request_is_made() {
		$this->answer( $this->ok() );
		Credentials::assume_openssl( false );
		$error = Token::get( $this->key() );

		$this->assertWPError( $error );
		$this->assertSame( 'perfdecay_no_openssl', $error->get_error_code() );
		$this->assertCount( 0, $this->requests );
	}

	public function test_only_the_cache_entry_holds_the_token() {
		$this->answer( $this->ok() );
		Token::get( $this->key() );

		$this->assertSame(
			array(
				'token' => 'ya29.test',
				'for'   => TestKey::CLIENT_EMAIL,
			),
			get_transient( Credentials::TOKEN_TRANSIENT )
		);
	}

	private function assert_failure( string $code, string $message ): void {
		$error = Token::get( $this->key() );

		$this->assertWPError( $error );
		$this->assertSame( $code, $error->get_error_code() );
		$this->assertSame( $message, $error->get_error_message() );
		$this->assertFalse( get_transient( Credentials::TOKEN_TRANSIENT ) );
		$this->assert_no_secret( $error->get_error_message() . wp_json_encode( $error->get_error_data() ) );
	}

	private function assert_no_secret( string $text ): void {
		$this->assertStringNotContainsString( 'PRIVATE KEY', $text );
		$this->assertStringNotContainsString( 'ya29.test', $text );
		$this->assertStringNotContainsString( 'eyJ', $text );
	}
}
