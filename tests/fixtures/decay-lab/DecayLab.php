<?php
/**
 * The decay lab (SPEC §12): a fake Search Console answer for both test suites. Dev only; tests/ never ships.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

/**
 * Answers `searchAnalytics/query` through `pre_http_request` from a named data set, and records each request.
 */
final class DecayLab {

	private const DATES_FIRST = '2026-12-08';
	private const DATES_LAST  = '2026-12-17';

	/**
	 * The three ranges of Periods::from_end( '2026-12-17' ), as constants.
	 */
	private const RANGES = array(
		'current'  => array( '2026-11-20', '2026-12-17' ),
		'previous' => array( '2026-10-23', '2026-11-19' ),
		'year'     => array( '2025-11-21', '2025-12-18' ),
	);

	/**
	 * The set being served, or null when stopped.
	 *
	 * @var array|null
	 */
	private static $set = null;

	/**
	 * Answered requests, in order.
	 *
	 * @var array<int, array{url: string, body: array}>
	 */
	private static $requests = array();

	/**
	 * Called with each answered request (the e2e loader writes it to a file).
	 *
	 * @var callable|null
	 */
	private static $on_request = null;

	/**
	 * Failures queued by fail(): mode and how many answers are left.
	 *
	 * @var array{mode: string, left: int}|null
	 */
	private static $failure = null;

	/**
	 * Start answering from a set.
	 *
	 * @param string        $name       Set file name without .php.
	 * @param callable|null $on_request Optional listener for each answered request.
	 */
	public static function start( string $name, ?callable $on_request = null ): void {
		self::stop();
		self::$set        = require __DIR__ . '/sets/' . basename( $name ) . '.php';
		self::$on_request = $on_request;
		add_filter( 'pre_http_request', array( self::class, 'answer' ), 10, 3 );
	}

	/**
	 * Stop answering and forget the recorded requests.
	 */
	public static function stop(): void {
		remove_filter( 'pre_http_request', array( self::class, 'answer' ), 10 );
		self::$set        = null;
		self::$requests   = array();
		self::$on_request = null;
		self::$failure    = null;
	}

	/**
	 * Make the next answers fail: 400, 401, 403, 403-quota, 429, 500 or timeout.
	 *
	 * @param string $mode  The failure.
	 * @param int    $times How many answers fail before normal service resumes.
	 */
	public static function fail( string $mode, int $times = PHP_INT_MAX ): void {
		self::$failure = array(
			'mode' => $mode,
			'left' => $times,
		);
	}

	/**
	 * The answered requests, in order.
	 *
	 * @return array<int, array{url: string, body: array}>
	 */
	public static function requests(): array {
		return self::$requests;
	}

	/**
	 * The `pre_http_request` filter: answers Google's query endpoint, passes everything else through.
	 *
	 * @param false|array|\WP_Error $pre  Earlier answer.
	 * @param array                 $args Request arguments.
	 * @param string                $url  Request URL.
	 * @return false|array|\WP_Error
	 */
	public static function answer( $pre, $args, $url ) {
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$match  = 'POST' === $method && preg_match( '#^https://www\.googleapis\.com/webmasters/v3/sites/[^/]+/searchAnalytics/query$#', (string) $url );
		if ( ! $match || null === self::$set ) {
			return $pre;
		}

		$body = $args['body'] ?? array();
		if ( is_string( $body ) ) {
			$body = json_decode( $body, true );
		}
		$body = is_array( $body ) ? $body : array();

		self::$requests[] = array(
			'url'  => (string) $url,
			'body' => $body,
		);
		if ( null !== self::$on_request ) {
			call_user_func( self::$on_request, end( self::$requests ) );
		}

		if ( null !== self::$failure && self::$failure['left'] > 0 ) {
			--self::$failure['left'];
			return self::failure( self::$failure['mode'] );
		}

		$dimension = $body['dimensions'][0] ?? '';
		if ( 'date' === $dimension ) {
			return self::response( 200, self::dates() );
		}
		return self::pages_answer( $body );
	}

	/**
	 * A failed answer for a mode of fail().
	 *
	 * @param string $mode The failure.
	 * @return array|\WP_Error
	 */
	private static function failure( string $mode ) {
		if ( 'timeout' === $mode ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		$messages = array(
			'400'       => 'Decay lab: bad request',
			'401'       => 'Request had invalid authentication credentials',
			'403'       => 'User does not have sufficient permission for site',
			'403-quota' => 'Search Analytics load quota exceeded',
			'429'       => 'Too many requests',
			'500'       => 'Internal error',
		);
		$code     = (int) $mode;
		return self::response(
			$code,
			array(
				'error' => array(
					'code'    => $code,
					'message' => $messages[ $mode ] ?? 'Decay lab: failure',
				),
			)
		);
	}

	/**
	 * The dates answer: ten days ending 2026-12-17, whatever range was asked; none for an empty set.
	 *
	 * @return array
	 */
	private static function dates(): array {
		if ( empty( self::$set['pages'] ) ) {
			return array();
		}
		$rows = array();
		for ( $day = strtotime( self::DATES_FIRST . ' UTC' ); $day <= strtotime( self::DATES_LAST . ' UTC' ); $day += DAY_IN_SECONDS ) {
			$rows[] = array(
				'keys'        => array( gmdate( 'Y-m-d', $day ) ),
				'clicks'      => 1.0,
				'impressions' => 10.0,
				'ctr'         => 0.1,
				'position'    => 4.25,
			);
		}
		return array( 'rows' => $rows );
	}

	/**
	 * The page answer for one of the three known ranges, or a 400.
	 *
	 * @param array $body Decoded request body.
	 * @return array
	 */
	private static function pages_answer( array $body ): array {
		$start  = (string) ( $body['startDate'] ?? '' );
		$end    = (string) ( $body['endDate'] ?? '' );
		$period = array_search( array( $start, $end ), self::RANGES, true );
		if ( false === $period ) {
			return self::response(
				400,
				array(
					'error' => array(
						'code'    => 400,
						'message' => "Decay lab: no data for {$start} to {$end}",
					),
				)
			);
		}

		$rows = self::rows( (string) $period );
		$rows = array_slice( $rows, (int) ( $body['startRow'] ?? 0 ), (int) ( $body['rowLimit'] ?? 1000 ) );
		return self::response( 200, $rows ? array( 'rows' => $rows ) : array() );
	}

	/**
	 * A period's rows, sorted by clicks descending, then URL ascending.
	 *
	 * @param string $period current, previous or year.
	 * @return array
	 */
	private static function rows( string $period ): array {
		$origin = wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . wp_parse_url( home_url(), PHP_URL_HOST );
		$port   = wp_parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$origin .= ':' . $port;
		}

		$rows = array();
		foreach ( self::$set['pages'] as $path => $periods ) {
			$data = $periods[ $period ] ?? null;
			if ( null === $data ) {
				continue;
			}
			$rows[] = array(
				'keys'        => array( 0 === strpos( $path, '/' ) ? $origin . $path : $path ),
				'clicks'      => (float) $data[0],
				'impressions' => (float) $data[1],
				'ctr'         => $data[1] ? $data[0] / $data[1] : 0.0,
				'position'    => (float) $data[2],
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $b['clicks'], $a['keys'][0] ) <=> array( $a['clicks'], $b['keys'][0] );
			}
		);
		return $rows;
	}

	/**
	 * A response in the shape wp_remote_* returns.
	 *
	 * @param int   $code HTTP status.
	 * @param array $data Body, encoded as JSON (floats keep their .0).
	 * @return array
	 */
	private static function response( int $code, array $data ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json; charset=UTF-8' ),
			'body'     => $data ? (string) wp_json_encode( $data, JSON_PRESERVE_ZERO_FRACTION ) : '{}',
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Bad Request',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
