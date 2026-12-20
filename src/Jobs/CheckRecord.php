<?php
/**
 * What a check writes down when it ends: the run state and the event log (SPEC §8 F3, F7, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Jobs;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Rule;
use Performant\ContentDecayAlerts\Status;

/**
 * Never touches the report or the live rows; a stop only removes the staging rows.
 */
final class CheckRecord {

	/**
	 * What a failed call does: a transient one is repeated by the next batch, the third in a row stops the check.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param array<string,mixed> $answer The client's failed answer.
	 * @param string              $step   dates or read.
	 * @return array<string,mixed>
	 */
	public static function failed( array $cursor, array $answer, string $step ): array {
		++$cursor['requests'];
		self::failed_call( $answer, $step, (string) ( $cursor['period'] ?? '' ) );
		$reason = (string) ( $answer['reason'] ?? 'refused' );
		if ( 'transient' === $reason ) {
			$cursor['failures'] = (int) ( $cursor['failures'] ?? 0 ) + 1;
			$reason             = $cursor['failures'] >= 3 ? 'unreachable' : '';
		}
		if ( '' !== $reason ) {
			$cursor['stop']         = $reason;
			$cursor['stop_message'] = (string) ( $answer['message'] ?? '' );
		}
		return $cursor;
	}

	/**
	 * A failed call: one event-log line with the step and period, never a URL or Google's message.
	 *
	 * @param array<string,mixed> $answer The client's failed answer.
	 * @param string              $step   dates or read.
	 * @param string              $period The period being read, or an empty string.
	 */
	public static function failed_call( array $answer, string $step, string $period ): void {
		$code    = (int) ( $answer['code'] ?? 0 );
		$message = (string) ( $answer['message'] ?? '' );
		if ( 'Google did not answer with JSON' === $message ) {
			// Google\Client passes a 200 whose body isn't JSON along with its code; the body is what failed.
			$label = 'not-json';
		} elseif ( $code > 0 ) {
			$label = 'http-' . $code;
		} else {
			$label = str_contains( strtolower( $message ), 'timed out' ) ? 'timeout' : 'connection';
		}
		Events::record(
			'google',
			$label,
			'failed',
			array(
				'step'   => $step,
				'period' => $period,
			)
		);
	}

	/**
	 * The check stopped: staging goes, the reason is kept, the last report stays.
	 *
	 * @param array<string,mixed> $cursor  The cursor.
	 * @param string              $reason  quota, access, refused, unreachable, no-openssl or no-data.
	 * @param string              $message Client's message for refused, otherwise empty.
	 */
	public static function stopped( array $cursor, string $reason, string $message = '' ): void {
		Pages::delete_staging();
		$time = time();
		Status::update_state(
			array(
				'last_check' => array(
					'result' => 'stopped',
					'reason' => $reason,
					'time'   => $time,
				),
				'failure'    => array(
					'reason'  => $reason,
					'message' => 'refused' === $reason ? substr( $message, 0, 200 ) : '',
					'time'    => $time,
				),
			)
		);
		Events::record(
			'check',
			$reason,
			'failed',
			array(
				'requests' => (int) ( $cursor['requests'] ?? 0 ),
				'trigger'  => (string) ( $cursor['trigger'] ?? '' ),
			)
		);
	}

	/**
	 * The check finished and swapped: the failure, the import's too, is cleared.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 */
	public static function finished( array $cursor ): void {
		$time = time();
		Status::update_state(
			array(
				'last_check'             => array(
					'result' => 'finished',
					'reason' => null,
					'time'   => $time,
				),
				'failure'                => null,
				'cant_read_sent'         => false,
				'last_import_result'     => null,
				'last_finished_check_at' => $time,
			)
		);
		$flagged = 0;
		foreach ( (array) ( Pages::report()['counts'] ?? array() ) as $status => $n ) {
			$flagged += Rule::is_flagged( (string) $status ) ? (int) $n : 0;
		}
		Events::record(
			'check',
			'finished',
			'ok',
			array(
				'requests' => (int) ( $cursor['requests'] ?? 0 ),
				'rows'     => array_sum( (array) ( $cursor['read'] ?? array() ) ),
				'flagged'  => $flagged,
				'trigger'  => (string) ( $cursor['trigger'] ?? '' ),
			)
		);
	}

	/**
	 * Cancel, crash or deactivation: staging goes. A cancel is logged; none of them replaces an earlier failure.
	 *
	 * @param string $why cancelled, crashed or deactivated.
	 */
	public static function interrupted( string $why ): void {
		Pages::delete_staging();
		Status::update_state(
			array(
				'last_check' => array(
					'result' => 'cancelled' === $why ? 'cancelled' : 'stopped',
					'reason' => $why,
					'time'   => time(),
				),
			)
		);
		if ( 'cancelled' === $why ) {
			Events::record( 'check', 'cancelled', 'cancelled' );
		}
	}
}
