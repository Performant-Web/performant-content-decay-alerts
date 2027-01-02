<?php
/**
 * Google\Client: the dates and page queries and Google's answers (SPEC F3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Google;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Tests\DecayLab;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/decay-lab/DecayLab.php';

/**
 * Covers both calls and every line of the answer table.
 */
class ClientTest extends WP_UnitTestCase {

	/**
	 * Renew flags the token callable was asked with.
	 *
	 * @var bool[]
	 */
	private $asked = array();

	public function set_up() {
		parent::set_up();
		$this->asked   = array();
		Client::$sleep = static function () {};
		perfdecay_accessible( new \ReflectionProperty( Client::class, 'last' ) )->setValue( null, 0.0 );
	}

	public function tear_down() {
		DecayLab::stop();
		Client::$sleep = 'usleep';
		parent::tear_down();
	}

	private function client( $token = 'tok' ): Client {
		return new Client(
			'sc-domain:example.com',
			function ( bool $renew ) use ( $token ) {
				$this->asked[] = $renew;
				return $token;
			}
		);
	}

	private function now( string $time = '2026-12-19 12:00:00' ): DateTimeImmutable {
		return new DateTimeImmutable( $time, new DateTimeZone( 'UTC' ) );
	}

	public function test_dates_and_pages_on_the_basic_set() {
		DecayLab::start( 'basic' );
		$client = $this->client();

		$this->assertSame(
			array(
				'ok'  => true,
				'end' => '2026-12-17',
			),
			$client->dates( $this->now() )
		);
		$pages = $client->pages( array( '2026-11-20', '2026-12-17' ), 0, 500 );

		$this->assertTrue( $pages['ok'] );
		$this->assertCount( 7, $pages['rows'] );
		$this->assertStringEndsWith( '/growing/', $pages['rows'][0]['url'] );
		$this->assertSame( 500, $pages['rows'][0]['clicks'] );
		$guide = array_values( array_filter( $pages['rows'], static fn( $r ) => str_ends_with( $r['url'], '/guide-a/' ) ) );
		$this->assertSame( 7.5, $guide[0]['position'] );

		$requests = DecayLab::requests();
		$this->assertSame( '2026-12-09', $requests[0]['body']['startDate'] );
		$this->assertSame( '2026-12-19', $requests[0]['body']['endDate'] );
		foreach ( $requests as $request ) {
			$this->assertArrayNotHasKey( 'dataState', $request['body'] );
			$this->assertSame( 'web', $request['body']['type'] );
		}
		$this->assertSame( 500, $requests[1]['body']['rowLimit'] );
		$this->assertSame( 0, $requests[1]['body']['startRow'] );
	}

	public function test_the_end_date_is_a_pacific_date() {
		DecayLab::start( 'basic' );
		$this->client()->dates( $this->now( '2026-12-20 07:30:00' ) );
		$this->assertSame( '2026-12-19', DecayLab::requests()[0]['body']['endDate'] );
	}

	public function test_no_rows() {
		DecayLab::start( 'empty' );
		$this->assertSame(
			array(
				'ok'  => true,
				'end' => null,
			),
			$this->client()->dates( $this->now() )
		);
	}

	public function modes() {
		return array(
			'400'       => array( '400', 'refused' ),
			'403'       => array( '403', 'access' ),
			'403-quota' => array( '403-quota', 'quota' ),
			'429'       => array( '429', 'quota' ),
			'500'       => array( '500', 'transient' ),
			'timeout'   => array( 'timeout', 'transient' ),
		);
	}

	/**
	 * Each lab failure gives its reason.
	 *
	 * @dataProvider modes
	 * @param string $mode   The lab's failure mode.
	 * @param string $reason Expected reason.
	 */
	public function test_failure_modes( string $mode, string $reason ) {
		DecayLab::start( 'basic' );
		DecayLab::fail( $mode );
		$result = $this->client()->dates( $this->now() );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertCount( 1, DecayLab::requests() );
		if ( '400' === $mode ) {
			$this->assertSame( 'Decay lab: bad request', $result['message'] );
			$this->assertSame( 400, $result['code'] );
		}
	}

	public function test_401_once_renews_the_token_and_succeeds() {
		DecayLab::start( 'basic' );
		DecayLab::fail( '401', 1 );
		$result = $this->client()->dates( $this->now() );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( array( false, true ), $this->asked );
		$this->assertCount( 2, DecayLab::requests() );
	}

	public function test_401_twice_is_access() {
		DecayLab::start( 'basic' );
		DecayLab::fail( '401' );
		$result = $this->client()->dates( $this->now() );
		$this->assertSame( 'access', $result['reason'] );
		$this->assertCount( 2, DecayLab::requests() );
	}

	public function token_codes() {
		return array(
			array( 'perfdecay_token_refused', 'access' ),
			array( 'perfdecay_token_unreachable', 'transient' ),
			array( 'perfdecay_no_openssl', 'no-openssl' ),
		);
	}

	/**
	 * A token error stops before any request.
	 *
	 * @dataProvider token_codes
	 * @param string $code   Token error code.
	 * @param string $reason Expected reason.
	 */
	public function test_token_errors_make_no_request( string $code, string $reason ) {
		DecayLab::start( 'basic' );
		$result = $this->client( new WP_Error( $code, 'x' ) )->dates( $this->now() );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertSame( array(), DecayLab::requests() );
	}

	public function test_requests_are_a_second_apart_and_the_property_is_encoded() {
		DecayLab::start( 'basic' );
		$slept         = array();
		Client::$sleep = static function ( $us ) use ( &$slept ) {
			$slept[] = $us;
		};

		$client = $this->client();
		$client->dates( $this->now() );
		$client->dates( $this->now() );

		$this->assertCount( 1, $slept );
		$this->assertLessThanOrEqual( 1000000, $slept[0] );
		$this->assertStringContainsString( '/sites/sc-domain%3Aexample.com/searchAnalytics/query', DecayLab::requests()[0]['url'] );
	}
}
