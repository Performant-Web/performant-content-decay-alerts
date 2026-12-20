<?php
/**
 * The decay lab (SPEC §12): its sets and its fake searchAnalytics/query.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';

/**
 * Covers DecayLab and the set files.
 */
class DecayLabTest extends WP_UnitTestCase {

	private const URL = 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aexample.com/searchAnalytics/query';

	public function tear_down() {
		DecayLab::stop();
		parent::tear_down();
	}

	/**
	 * Post a query to the lab.
	 *
	 * @param array $body Request body.
	 * @return array|\WP_Error
	 */
	private function query( array $body ) {
		return wp_remote_post( self::URL, array( 'body' => wp_json_encode( $body ) ) );
	}

	/**
	 * A page request for a period.
	 *
	 * @param string $start Start date.
	 * @param string $end   End date.
	 * @param array  $extra More body fields.
	 * @return array
	 */
	private function pages( string $start, string $end, array $extra = array() ): array {
		$response = $this->query(
			array_merge(
				array(
					'dimensions' => array( 'page' ),
					'startDate'  => $start,
					'endDate'    => $end,
				),
				$extra
			)
		);
		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	public function test_basic_dates_and_pages() {
		DecayLab::start( 'basic' );
		$response = $this->query(
			array(
				'dimensions' => array( 'date' ),
				'startDate'  => '2026-01-01',
				'endDate'    => '2026-12-19',
			)
		);
		$dates    = json_decode( wp_remote_retrieve_body( $response ), true );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
		$this->assertStringContainsString( 'application/json', wp_remote_retrieve_header( $response, 'content-type' ) );
		$this->assertCount( 10, $dates['rows'] );
		$this->assertSame( array( '2026-12-17' ), end( $dates['rows'] )['keys'] );

		$current = $this->pages( '2026-11-20', '2026-12-17' );
		$this->assertCount( 7, $current['rows'] );
		$this->assertStringEndsWith( '/growing/', $current['rows'][0]['keys'][0] );
		$this->assertSame( 500.0, $current['rows'][0]['clicks'] );
		$this->assertStringNotContainsString( '/gone/', wp_json_encode( $current ) );
		$this->assertCount( 2, DecayLab::requests() );
		$this->assertSame( array( 'date' ), DecayLab::requests()[0]['body']['dimensions'] );
	}

	public function test_clicks_are_floats_in_the_body() {
		DecayLab::start( 'basic' );
		$response = $this->query(
			array(
				'dimensions' => array( 'page' ),
				'startDate'  => '2026-11-20',
				'endDate'    => '2026-12-17',
			)
		);
		$this->assertStringContainsString( '"clicks":500.0', wp_remote_retrieve_body( $response ) );
	}

	public function test_paging() {
		DecayLab::start( 'basic' );
		$rows = $this->pages(
			'2026-11-20',
			'2026-12-17',
			array(
				'rowLimit' => 2,
				'startRow' => 2,
			)
		)['rows'];
		$this->assertCount( 2, $rows );
		$this->assertStringEndsWith( '/guide-b/', $rows[0]['keys'][0] );
		$this->assertStringEndsWith( '/guide-a/', $rows[1]['keys'][0] );
	}

	public function test_set_totals() {
		$sets = dirname( __DIR__ ) . '/fixtures/decay-lab/sets/';
		$sum  = static function ( array $set, string $period ): int {
			return array_sum( array_map( static fn( $p ) => $p[ $period ][0] ?? 0, $set['pages'] ) );
		};

		$basic = require $sets . 'basic.php';
		$this->assertSame( 788, $sum( $basic, 'current' ) );
		$this->assertSame( 779, $sum( $basic, 'previous' ) );
		$this->assertSame( 548, $sum( $basic, 'year' ) );

		$wide = require $sets . 'site-wide.php';
		$this->assertSame( 392, $sum( $wide, 'current' ) );
		$this->assertSame( 779, $sum( $wide, 'previous' ) );
	}

	public function test_large_pages_through() {
		DecayLab::start( 'large' );
		foreach (
			array(
				0    => 500,
				500  => 500,
				1000 => 200,
			) as $start => $count
		) {
			$rows = $this->pages(
				'2026-11-20',
				'2026-12-17',
				array(
					'rowLimit' => 500,
					'startRow' => $start,
				)
			)['rows'];
			$this->assertCount( $count, $rows );
		}
	}

	public function test_empty_has_no_rows() {
		DecayLab::start( 'empty' );
		$response = $this->query(
			array(
				'dimensions' => array( 'date' ),
				'startDate'  => '2026-11-01',
				'endDate'    => '2026-12-17',
			)
		);
		$this->assertArrayNotHasKey( 'rows', json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	public function test_subdomain_row_is_a_full_url() {
		DecayLab::start( 'subdomain' );
		$rows = $this->pages( '2026-11-20', '2026-12-17' )['rows'];
		$this->assertCount( 8, $rows );
		$keys = array_column( array_column( $rows, 'keys' ), 0 );
		$this->assertCount( 1, preg_grep( '#^https://shop\.#', $keys ) );
	}

	public function test_unknown_range_answers_400() {
		DecayLab::start( 'basic' );
		$response = $this->query(
			array(
				'dimensions' => array( 'page' ),
				'startDate'  => '2026-01-01',
				'endDate'    => '2026-01-28',
			)
		);
		$this->assertSame( 400, wp_remote_retrieve_response_code( $response ) );
		$this->assertSame( 'Decay lab: no data for 2026-01-01 to 2026-01-28', json_decode( wp_remote_retrieve_body( $response ), true )['error']['message'] );
	}

	public function test_other_requests_are_not_answered() {
		DecayLab::start( 'basic' );
				$this->assertFalse( DecayLab::answer( false, array( 'method' => 'GET' ), self::URL ) );
		$this->assertSame( array(), DecayLab::requests() );
	}

	public function test_fail_fails_a_number_of_answers_then_serves_normally() {
		DecayLab::start( 'basic' );
		DecayLab::fail( '500', 1 );
		$this->assertSame( 500, wp_remote_retrieve_response_code( $this->query( array( 'dimensions' => array( 'date' ) ) ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $this->query( array( 'dimensions' => array( 'date' ) ) ) ) );
		$this->assertCount( 2, DecayLab::requests() );
	}

	public function test_not_json_answers_200_with_a_body_that_is_not_json() {
		DecayLab::start( 'basic' );
		DecayLab::fail( 'not-json', 1 );
		$response = $this->query( array( 'dimensions' => array( 'date' ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
		$this->assertSame( '<html>Service unavailable</html>', wp_remote_retrieve_body( $response ) );
		$this->assertNull( json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	public function test_token_modes() {
		DecayLab::token();
		$ok = wp_remote_post( 'https://oauth2.googleapis.com/token', array( 'body' => array( 'a' => 'b' ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $ok ) );
		$this->assertSame( 'lab-token', json_decode( wp_remote_retrieve_body( $ok ), true )['access_token'] );

		DecayLab::token( 'refused' );
		$refused = wp_remote_post( 'https://oauth2.googleapis.com/token' );
		$this->assertSame( 400, wp_remote_retrieve_response_code( $refused ) );
		$this->assertSame( 'invalid_grant', json_decode( wp_remote_retrieve_body( $refused ), true )['error'] );

		DecayLab::token( 'timeout' );
		$this->assertWPError( wp_remote_post( 'https://oauth2.googleapis.com/token' ) );
		$this->assertCount( 3, DecayLab::requests() );
	}

	public function test_sites_files_and_stop() {
		DecayLab::sites();
		$body = json_decode( wp_remote_retrieve_body( wp_remote_get( 'https://www.googleapis.com/webmasters/v3/sites' ) ), true );
		$this->assertSame( 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ), $body['siteEntry'][0]['siteUrl'] );
		$this->assertSame( 'http://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/', $body['siteEntry'][2]['siteUrl'] );

		DecayLab::sites( 'api-disabled' );
		$this->assertSame( 403, wp_remote_retrieve_response_code( wp_remote_get( 'https://www.googleapis.com/webmasters/v3/sites' ) ) );

		DecayLab::stop();
		$this->assertFalse( DecayLab::answer( false, array( 'method' => 'GET' ), 'https://www.googleapis.com/webmasters/v3/sites' ) );
		$this->assertSame( array(), DecayLab::requests() );
	}
}
