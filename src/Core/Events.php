<?php
/**
 * The event log: one entry per job, call and failure, kept 30 days and capped at 1,000 entries (CORE C6, SPEC §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Core;

/**
 * Kept in one option per site, not autoloaded. It never throws, never prints and never writes to debug.log.
 */
final class Events {

	public const OPTION = 'perfdecay_log';

	private const MAX_ENTRIES = 1000;

	private const RETENTION_DAYS = 30;

	private const DIAGNOSTIC_KEYS = array( 'time', 'kind', 'code', 'result' );

	/**
	 * Append one entry, then drop what is older than 30 days and the oldest beyond 1,000.
	 *
	 * @param string               $kind   One of check, import, weekly, email, google, job.
	 * @param string               $code   A short machine code, such as finished, quota or http-403.
	 * @param string               $result One of ok, failed, skipped, cancelled.
	 * @param array<string, mixed> $data  Integers, booleans and short strings only. Never a URL, key, token, address or Google's message.
	 */
	public static function record( string $kind, string $code, string $result, array $data = array() ): void {
		$entries   = self::stored();
		$entries[] = array(
			'time'   => time(),
			'kind'   => $kind,
			'code'   => $code,
			'result' => $result,
			'data'   => $data,
		);
		usort( $entries, array( self::class, 'oldest_first' ) );
		$entries = array_slice( $entries, -self::MAX_ENTRIES );

		update_option( self::OPTION, $entries, false );
	}

	/**
	 * The newest entries first, each with its data.
	 *
	 * @param int $limit How many to return.
	 * @return array<int, array<string, mixed>>
	 */
	public static function lines( int $limit = 20 ): array {
		return array_slice( array_reverse( self::stored() ), 0, max( 0, $limit ) );
	}

	/**
	 * The same newest-first lines, reduced to the four fields the diagnostics block may show (SPEC F7).
	 *
	 * @param int $limit How many to return.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_diagnostics( int $limit = 20 ): array {
		return array_map(
			static function ( array $entry ): array {
				return array_intersect_key( $entry, array_flip( self::DIAGNOSTIC_KEYS ) );
			},
			self::lines( $limit )
		);
	}

	/**
	 * The stored entries inside the retention window, oldest first. A broken option reads as none.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$cutoff  = time() - self::RETENTION_DAYS * DAY_IN_SECONDS;
		$entries = array_filter(
			$raw,
			static function ( $entry ) use ( $cutoff ): bool {
				return self::is_entry( $entry ) && $entry['time'] >= $cutoff;
			}
		);
		$entries = array_values( $entries );
		usort( $entries, array( self::class, 'oldest_first' ) );

		return $entries;
	}

	/**
	 * Whether a stored value has every field a line needs.
	 *
	 * @param mixed $entry A stored value.
	 */
	private static function is_entry( $entry ): bool {
		return is_array( $entry )
			&& isset( $entry['time'], $entry['kind'], $entry['code'], $entry['result'] )
			&& is_int( $entry['time'] );
	}

	/**
	 * Sort by time; PHP's sort is stable, so equal times keep their insertion order.
	 *
	 * @param array<string, mixed> $a One entry.
	 * @param array<string, mixed> $b Another entry.
	 */
	private static function oldest_first( array $a, array $b ): int {
		return $a['time'] <=> $b['time'];
	}
}
