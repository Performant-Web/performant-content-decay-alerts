<?php
/**
 * The check: the dates, the three periods read into staging rows, judged and swapped (SPEC §8 F3 steps 1 to 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Email;
use Performant\ContentDecayAlerts\Finalizer;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Google\Property;
use Performant\ContentDecayAlerts\Google\Token;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Periods;
use Performant\ContentDecayAlerts\Rule;
use Performant\ContentDecayAlerts\Schedule;
use Performant\ContentDecayAlerts\Status;

/**
 * The job. A failed call stops it with a reason (see `failed`); CheckRecord writes what it leaves behind.
 */
final class CheckJob {

	private const REQUEST_ROWS = 500;

	private const PERIODS = array( 'current', 'previous', 'year' );

	/**
	 * Returns the current time; tests replace it.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/**
	 * Register the job with the runner.
	 */
	public static function register(): void {
		Jobs::register(
			'check',
			array(
				'batch'      => array( self::class, 'batch' ),
				'cleanup'    => array( self::class, 'cleanup' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * The current time, UTC.
	 */
	public static function now(): DateTimeImmutable {
		if ( is_callable( self::$clock ) ) {
			return call_user_func( self::$clock );
		}
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Start a check.
	 *
	 * @param string $trigger now, weekly, retry or cli.
	 * @return string|\WP_Error The job id.
	 */
	public static function start( string $trigger ) {
		if ( 'connected' !== Status::connection() ) {
			return new \WP_Error(
				'perfdecay_not_connected',
				__( 'Connect Google Search Console first.', 'performant-content-decay-alerts' ),
				array( 'status' => 409 )
			);
		}
		return Jobs::start( 'check', array( 'trigger' => $trigger ) );
	}

	/**
	 * One batch of the job.
	 *
	 * @param array<string,mixed> $cursor The saved cursor.
	 * @param array<string,mixed> $args   The job's arguments (trigger).
	 * @return array<string,mixed> cursor, progress, done and result.
	 */
	public static function batch( array $cursor, array $args = array() ): array {
		$step              = (string) ( $cursor['step'] ?? 'dates' );
		$cursor['trigger'] = (string) ( $args['trigger'] ?? '' );
		if ( 'dates' === $step ) {
			if ( empty( $cursor['tried'] ) ) {
				Status::update_state( array( 'last_tried_at' => time() ) );
				$cursor['tried'] = true;
			}
			$cursor = self::dates( $cursor );
		} elseif ( 'read' === $step ) {
			$cursor = self::read( $cursor );
		} elseif ( 'judge' === $step ) {
			$cursor = Finalizer::judge_batch( $cursor );
			if ( ! empty( $cursor['done'] ) ) {
				$cursor['step'] = 'swap';
			}
			unset( $cursor['done'] );
		} else {
			self::swap( $cursor );
			CheckRecord::finished( $cursor );
			Schedule::after_check( $cursor['trigger'], 'finished' );
			self::email( $cursor['trigger'], 'finished' );
			return array(
				'cursor'   => $cursor,
				'progress' => self::progress( $cursor ),
				'done'     => true,
				'result'   => 'finished',
			);
		}
		if ( isset( $cursor['stop'] ) ) {
			CheckRecord::stopped( $cursor, $cursor['stop'], (string) ( $cursor['stop_message'] ?? '' ) );
			Schedule::after_check( $cursor['trigger'], $cursor['stop'] );
			self::email( $cursor['trigger'], $cursor['stop'] );
			return array(
				'cursor'   => $cursor,
				'progress' => self::progress( $cursor ),
				'done'     => true,
				'result'   => $cursor['stop'],
			);
		}
		return array(
			'cursor'   => $cursor,
			'progress' => self::progress( $cursor ),
		);
	}

	/**
	 * The one email a weekly check or its retry may send (SPEC §8 F5); no other trigger sends.
	 *
	 * @param string $trigger The check's trigger.
	 * @param string $result  finished or the stop reason.
	 */
	private static function email( string $trigger, string $result ): void {
		if ( ! in_array( $trigger, array( 'weekly', 'retry' ), true ) || ! get_option( 'perfdecay_email' ) ) {
			return;
		}
		if ( 'finished' === $result ) {
			Email::after_weekly_check();
		} elseif ( 'access' === $result ) {
			Email::cant_read();
		}
	}

	/**
	 * Clean-up when the job is cancelled, crashes or the plugin is deactivated.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param array<string,mixed> $args   The job's arguments.
	 * @param string              $why    cancelled, crashed or deactivated.
	 */
	public static function cleanup( array $cursor = array(), array $args = array(), string $why = 'crashed' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		CheckRecord::interrupted( $why );
	}

	/**
	 * Step 1: remove what a dead job left, ask Google which days it has, and fix the ranges.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @return array<string,mixed>
	 */
	private static function dates( array $cursor ): array {
		Pages::delete_staging();
		$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'performant-content-decay-alerts/';
		foreach ( (array) glob( $dir . 'import-*.csv' ) as $file ) {
			wp_delete_file( (string) $file );
		}

		$cursor['requests'] = (int) ( $cursor['requests'] ?? 0 );
		$answer             = self::client()->dates( self::now() );
		if ( empty( $answer['ok'] ) ) {
			return CheckRecord::failed( $cursor, $answer, 'dates' );
		}
		if ( empty( $answer['end'] ) ) {
			++$cursor['requests'];
			$cursor['stop'] = 'no-data';
			return $cursor;
		}
		$zero = array_fill_keys( self::PERIODS, 0 );
		$off  = array_fill_keys( self::PERIODS, false );
		return array_merge(
			$cursor,
			array(
				'step'       => 'read',
				'day'        => wp_date( 'Y-m-d' ),
				'end'        => $answer['end'],
				'ranges'     => Periods::from_end( $answer['end'] ),
				'period'     => 'current',
				'start_row'  => 0,
				'read'       => $zero,
				'cut'        => $off,
				'cut_clicks' => $zero,
				'skipped'    => $zero,
				'max_rows'   => Pages::max_rows(),
				'rules'      => Rule::from_filters()->numbers(),
				'requests'   => $cursor['requests'] + 1,
				'failures'   => 0,
				'after_id'   => 0,
				'periods'    => self::PERIODS,
				'has_year'   => false,
			)
		);
	}

	/**
	 * Step 2: one request of up to 500 rows of the current period, kept and staged.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @return array<string,mixed>
	 */
	private static function read( array $cursor ): array {
		$period = (string) $cursor['period'];
		$asked  = min( self::REQUEST_ROWS, (int) $cursor['max_rows'] - (int) $cursor['read'][ $period ] );
		$answer = self::client()->pages( $cursor['ranges'][ $period ], (int) $cursor['start_row'], $asked );
		if ( empty( $answer['ok'] ) ) {
			return CheckRecord::failed( $cursor, $answer, 'read' );
		}
		++$cursor['requests'];
		$cursor['failures'] = 0;

		$rows = $answer['rows'];
		$kept = array();
		foreach ( $rows as $row ) {
			if ( ! self::on_this_site( $row['url'] ) ) {
				++$cursor['skipped'][ $period ];
			} elseif ( ! apply_filters( 'perfdecay_skip_url', false, $row['url'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName
				$kept[] = $row;
			}
		}
		Pages::stage( $period, $kept );

		$cursor['read'][ $period ] += count( $rows );
		$cursor['start_row']        = $cursor['read'][ $period ];
		$ended                      = count( $rows ) < $asked;
		if ( ! $ended && $cursor['read'][ $period ] >= $cursor['max_rows'] ) {
			$ended                           = true;
			$cursor['cut'][ $period ]        = true;
			$cursor['cut_clicks'][ $period ] = (int) end( $rows )['clicks'];
		}
		return $ended ? self::next_period( $cursor ) : $cursor;
	}

	/**
	 * Move to the next period, or to judging after the last.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @return array<string,mixed>
	 */
	private static function next_period( array $cursor ): array {
		$next = self::PERIODS[ (int) array_search( $cursor['period'], self::PERIODS, true ) + 1 ] ?? null;
		if ( null === $next ) {
			$cursor['step'] = 'judge';
			return $cursor;
		}
		$cursor['period']    = $next;
		$cursor['start_row'] = 0;
		return $cursor;
	}

	/**
	 * Step 4: the report's facts, then the swap.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @throws \RuntimeException When the swap fails.
	 */
	private static function swap( array $cursor ): void {
		$report = Finalizer::report(
			$cursor,
			array(
				'source'        => 'google',
				'end'           => $cursor['end'],
				'periods'       => $cursor['ranges'],
				'max_rows'      => $cursor['max_rows'],
				'skipped'       => max( $cursor['skipped'] ),
				'compared_with' => null,
				'bad_lines'     => 0,
			)
		);
		if ( ! Pages::swap( $report ) ) {
			throw new \RuntimeException( 'The report could not be swapped in.' );
		}
	}

	/**
	 * Whether a URL is on this site: same host, and under the home URL's path.
	 *
	 * @param string $url A page URL from Google.
	 */
	private static function on_this_site( string $url ): bool {
		$home = wp_parse_url( home_url() );
		$page = wp_parse_url( $url );
		if ( ! is_array( $page ) || strtolower( (string) ( $page['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return false;
		}
		$base = rtrim( (string) ( $home['path'] ?? '' ), '/' );
		$path = (string) ( $page['path'] ?? '' );
		return '' === $base || $path === $base || str_starts_with( $path, $base . '/' );
	}

	/**
	 * The Google client with the stored property and key.
	 */
	private static function client(): Client {
		$key = Credentials::get() ?? array(
			'client_email' => '',
			'private_key'  => '',
		);
		return new Client( Property::get(), static fn( bool $renew ) => Token::get( $key, $renew ) );
	}

	/**
	 * What GET /status shows.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @return array<string,mixed>
	 */
	private static function progress( array $cursor ): array {
		return array(
			'step'        => $cursor['step'] ?? 'dates',
			'period'      => $cursor['period'] ?? 'current',
			'rows_read'   => array_sum( (array) ( $cursor['read'] ?? array() ) ),
			'rows_judged' => (int) ( $cursor['after_id'] ?? 0 ),
		);
	}
}
