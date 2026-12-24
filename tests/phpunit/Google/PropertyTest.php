<?php
/**
 * Google\Property: listing and matching Search Console properties (SPEC F2 step 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Google;

use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Google\Property;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the matching rules and every answer of the sites call.
 */
class PropertyTest extends WP_UnitTestCase {

	private const EMAIL = 'reader@project.iam.gserviceaccount.com';

	/**
	 * Requests seen by the filter: url and args.
	 *
	 * @var array[]
	 */
	private $requests = array();

	public function set_up() {
		parent::set_up();
		$this->requests = array();
		delete_option( Credentials::PROPERTY_OPTION );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function entries( string ...$urls ): array {
		return array_map(
			static function ( $u ) {
				return array(
					'siteUrl'         => $u,
					'permissionLevel' => 'siteOwner',
				);
			},
			$urls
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

	private function fixture( string $name, int $code = 200 ): void {
		$home = untrailingslashit( home_url() );
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$raw  = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/decay-lab/sites/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->answer( $this->http( $code, str_replace( array( '<host>', '<home>' ), array( $host, $home ), $raw ) ) );
	}

	private function home_is_blog(): void {
		update_option( 'home', untrailingslashit( home_url() ) . '/blog' );
	}

	public function test_match_rules() {
		$home = 'https://www.example.com';
		$none = Property::match( $this->entries( 'https://example.com/' ), $home );
		$this->assertNull( $none['choice'] );
		$this->assertSame( array(), $none['candidates'] );
		$this->assertSame( 'sc-domain:example.com', Property::match( $this->entries( 'https://example.com/', 'sc-domain:example.com' ), $home )['choice'] );
		$this->assertSame( 'sc-domain:www.example.com', Property::match( $this->entries( 'sc-domain:example.com', 'sc-domain:www.example.com' ), $home )['choice'] );
		$this->assertSame( 'https://www.example.com/', Property::match( $this->entries( 'https://www.example.com/', 'http://www.example.com/' ), $home )['choice'] );
		$this->assertNull( Property::match( $this->entries( 'sc-domain:ample.com' ), $home )['choice'] );

		$two = Property::match( $this->entries( 'https://www.example.com/', 'https://www.example.com/blog/' ), 'https://www.example.com/blog' );
		$this->assertNull( $two['choice'] );
		$this->assertSame( array( 'https://www.example.com/', 'https://www.example.com/blog/' ), $two['candidates'] );
	}

	public function test_domain_is_stored_and_unverified_never_a_candidate() {
		$this->fixture( 'domain' );
		$result = Property::resolve( 'tok', self::EMAIL );
		$this->assertSame( 'connected', $result['state'] );
		$this->assertSame( array( 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ) ), $result['candidates'] );
		$this->assertSame( $result['property'], Property::get() );
		$this->assertSame( Property::SITES_URL, $this->requests[0][0] );
		$this->assertSame( 'Bearer tok', $this->requests[0][1]['headers']['Authorization'] );
	}

	public function test_unverified_prefix_alone_is_never_a_candidate() {
		$this->fixture( 'unverified' );
		$this->assertSame( array(), Property::fetch( 'tok', self::EMAIL ) );

		$result = Property::resolve( 'tok', self::EMAIL );
		$this->assertSame( 'key', $result['state'] );
		$this->assertSame( array(), $result['candidates'] );
		$this->assertStringContainsString( home_url(), $result['message'] );
		$this->assertSame( '', Property::get() );
	}

	public function test_single_prefix_is_stored() {
		$this->fixture( 'prefix' );
		$this->assertSame( 'connected', Property::resolve( 'tok', self::EMAIL )['state'] );
	}

	public function test_two_prefixes_store_nothing() {
		$this->fixture( 'two-prefixes' );
		$this->home_is_blog();
		$result = Property::resolve( 'tok', self::EMAIL );
		$this->assertSame( 'key', $result['state'] );
		$this->assertCount( 2, $result['candidates'] );
		$this->assertSame( '', Property::get() );
	}

	public function test_none_says_cant_see() {
		$this->fixture( 'none' );
		$result = Property::resolve( 'tok', self::EMAIL );
		$this->assertSame( 'key', $result['state'] );
		$this->assertStringContainsString( home_url(), $result['message'] );
		$this->assertStringContainsString( self::EMAIL, $result['message'] );
	}

	public function test_failures() {
		$this->fixture( 'api-disabled', 403 );
		$this->assertSame( 'perfdecay_api_disabled', Property::fetch( 't', self::EMAIL )->get_error_code() );
		remove_all_filters( 'pre_http_request' );

		$cases = array(
			array( $this->http( 403, '{"error":{"errors":[{"reason":"forbidden"}]}}' ), 'perfdecay_cant_see' ),
			array( $this->http( 401, '{}' ), 'perfdecay_unreachable' ),
			array( $this->http( 500, '' ), 'perfdecay_unreachable' ),
			array( new WP_Error( 'http_request_failed', 'timed out' ), 'perfdecay_unreachable' ),
			array( $this->http( 200, 'not json' ), 'perfdecay_unreachable' ),
		);
		foreach ( $cases as $case ) {
			$this->answer( $case[0] );
			$error = Property::fetch( 't', self::EMAIL );
			$this->assertSame( $case[1], $error->get_error_code() );
			$this->assertSame( 502, $error->get_error_data()['status'] );
			remove_all_filters( 'pre_http_request' );
		}
	}

	public function test_choose() {
		$this->fixture( 'two-prefixes' );
		$home = trailingslashit( home_url() ) . 'blog/';
		$this->home_is_blog();
		$this->assertTrue( Property::choose( 'tok', self::EMAIL, $home ) );
		$this->assertSame( $home, Property::get() );
		$this->assertCount( 1, $this->requests );

		delete_option( Credentials::PROPERTY_OPTION );
		$error = Property::choose( 'tok', self::EMAIL, 'https://other.example/' );
		$this->assertSame( 'perfdecay_bad_property', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( '', Property::get() );
	}
}
