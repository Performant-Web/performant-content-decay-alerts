<?php
/**
 * The two Search Console calls and Google's answers (SPEC F3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Google;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/**
 * Calls Google with wp_safe_remote_post directly, not CORE C7 (F3). Every call returns
 * `[ 'ok' => true, … ]` or `[ 'ok' => false, 'reason', 'message', 'code' ]`.
 * The body never asks for `dataState` (Must never 3). No result carries the token.
 */
final class Client {

	const API = 'https://www.googleapis.com/webmasters/v3/sites/';

	/**
	 * Waits for a number of microseconds; tests replace it.
	 *
	 * @var callable
	 */
	public static $sleep = 'usleep';

	/**
	 * Time of the last request, from microtime( true ).
	 *
	 * @var float
	 */
	private static $last = 0.0;

	/**
	 * Search Console property, e.g. sc-domain:example.com.
	 *
	 * @var string
	 */
	private $property;

	/**
	 * Returns an access token or a WP_Error; the argument asks for a new one.
	 *
	 * @var callable
	 */
	private $token;

	/**
	 * Set the property and the token source.
	 *
	 * @param string   $property Search Console property.
	 * @param callable $token    fn( bool $renew ): string|WP_Error.
	 */
	public function __construct( string $property, callable $token ) {
		$this->property = $property;
		$this->token    = $token;
	}

	/**
	 * Step 1: which days Google has data for.
	 *
	 * @param DateTimeImmutable $now The current time.
	 * @return array<string, mixed> `end` is the latest date returned, or null when there are no rows.
	 */
	public function dates( DateTimeImmutable $now ): array {
		$today  = $now->setTimezone( new DateTimeZone( 'America/Los_Angeles' ) );
		$result = $this->query(
			array(
				'startDate'  => $today->modify( '-10 days' )->format( 'Y-m-d' ),
				'endDate'    => $today->format( 'Y-m-d' ),
				'dimensions' => array( 'date' ),
				'type'       => 'web',
			)
		);
		if ( ! $result['ok'] ) {
			return $result;
		}

		$end = null;
		foreach ( $result['data']['rows'] ?? array() as $row ) {
			$day = (string) ( $row['keys'][0] ?? '' );
			if ( '' !== $day && ( null === $end || $day > $end ) ) {
				$end = $day;
			}
		}
		return array(
			'ok'  => true,
			'end' => $end,
		);
	}

	/**
	 * Step 2: one page of rows for a range.
	 *
	 * @param string[] $range     Start and end date, Y-m-d (keys 0 and 1).
	 * @param int      $start_row First row to return.
	 * @param int      $row_limit Most rows to return.
	 * @return array<string, mixed>
	 */
	public function pages( array $range, int $start_row, int $row_limit ): array {
		$result = $this->query(
			array(
				'startDate'  => $range[0],
				'endDate'    => $range[1],
				'dimensions' => array( 'page' ),
				'type'       => 'web',
				'rowLimit'   => $row_limit,
				'startRow'   => $start_row,
			)
		);
		if ( ! $result['ok'] ) {
			return $result;
		}

		$rows = array();
		foreach ( $result['data']['rows'] ?? array() as $row ) {
			$rows[] = array(
				'url'         => (string) ( $row['keys'][0] ?? '' ),
				'clicks'      => (int) round( (float) ( $row['clicks'] ?? 0 ) ),
				'impressions' => (int) round( (float) ( $row['impressions'] ?? 0 ) ),
				'position'    => round( (float) ( $row['position'] ?? 0 ), 2 ),
			);
		}
		return array(
			'ok'   => true,
			'rows' => $rows,
		);
	}

	/**
	 * Send a request; on a 401 ask for a new token and repeat once.
	 *
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed> `data` holds the decoded answer when ok.
	 */
	private function query( array $body ): array {
		$result = $this->send( $body, false );
		if ( ! $result['ok'] && 401 === $result['code'] && 'access' === $result['reason'] ) {
			$result = $this->send( $body, true );
		}
		return $result;
	}

	/**
	 * One request with the token.
	 *
	 * @param array<string, mixed> $body  Request body.
	 * @param bool                 $renew Ask for a new token.
	 * @return array<string, mixed>
	 */
	private function send( array $body, bool $renew ): array {
		$token = call_user_func( $this->token, $renew );
		if ( is_wp_error( $token ) ) {
			return $this->token_failure( $token );
		}

		$this->wait();
		$response = wp_safe_remote_post(
			self::API . rawurlencode( $this->property ) . '/searchAnalytics/query',
			array(
				'timeout'             => 15.0,
				'limit_response_size' => 2 * MB_IN_BYTES,
				'headers'             => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'                => (string) wp_json_encode( $body ),
			)
		);

		self::$last = microtime( true );

		if ( is_wp_error( $response ) ) {
			return $this->failure( 'transient', 'Could not reach Google: ' . $response->get_error_message(), 0 );
		}
		return $this->answer(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response )
		);
	}

	/**
	 * Turn a status and body into a result, line by line from F3's table.
	 *
	 * @param int    $code HTTP status.
	 * @param string $raw  Response body.
	 * @return array<string, mixed>
	 */
	private function answer( int $code, string $raw ): array {
		$data    = json_decode( $raw, true );
		$message = is_array( $data ) && is_string( $data['error']['message'] ?? null ) ? $data['error']['message'] : $raw;

		if ( 200 === $code ) {
			return is_array( $data )
				? array(
					'ok'   => true,
					'data' => $data,
				)
				: $this->failure( 'transient', 'Google did not answer with JSON', $code );
		}
		if ( 401 === $code ) {
			return $this->failure( 'access', 'Google did not accept the access token', $code );
		}
		if ( 429 === $code || ( 403 === $code && preg_match( '/quota|rate/i', $message ) ) ) {
			return $this->failure( 'quota', substr( $message, 0, 200 ), $code );
		}
		if ( 403 === $code ) {
			return $this->failure( 'access', 'The Google account may not read this property', $code );
		}
		if ( $code >= 500 ) {
			return $this->failure( 'transient', 'Google answered with status ' . $code, $code );
		}
		return $this->failure( 'refused', substr( $message, 0, 200 ), $code );
	}

	/**
	 * Map the Token error codes to reasons; no request is made.
	 *
	 * @param WP_Error $error From the token callable.
	 * @return array<string, mixed>
	 */
	private function token_failure( WP_Error $error ): array {
		$reasons = array(
			'perfdecay_token_refused'     => 'access',
			'perfdecay_token_unreachable' => 'transient',
			'perfdecay_no_openssl'        => 'no-openssl',
		);
		return $this->failure( $reasons[ $error->get_error_code() ] ?? 'transient', $error->get_error_message(), 0 );
	}

	/**
	 * A failed result.
	 *
	 * @param string $reason  access, quota, refused, transient or no-openssl.
	 * @param string $message For the event log.
	 * @param int    $code    HTTP status, or 0.
	 * @return array<string, mixed>
	 */
	private function failure( string $reason, string $message, int $code ): array {
		return array(
			'ok'      => false,
			'reason'  => $reason,
			'message' => $message,
			'code'    => $code,
		);
	}

	/**
	 * At most one request a second.
	 */
	private function wait(): void {
		if ( 0.0 === self::$last ) {
			return;
		}
		$left = (int) ( ( 1.0 - ( microtime( true ) - self::$last ) ) * 1000000 );
		if ( $left > 0 ) {
			call_user_func( self::$sleep, min( $left, 1000000 ) );
		}
	}
}
