<?php
/**
 * History: the summaries of the last reports, kept inside the report (SPEC §8 F8).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Core\Events;

/**
 * Counts only: no URL, title or page ID is ever kept here.
 */
final class History {

	public const MAX = 10;

	private const STATUSES = array( 'declining', 'recent', 'slow', 'dip', 'low', 'steady', 'ignored' );
	private const PERIODS  = array( 'current', 'previous', 'year' );

	/**
	 * The columns of `wp performant-decay history`, in order.
	 */
	public const FIELDS = array( 'day', 'source', 'end', 'flagged', 'steady', 'dip', 'low', 'ignored', 'clicks', 'clicks_previous', 'clicks_year_ago', 'site_down', 'cut' );

	/**
	 * One summary from a finished report.
	 *
	 * @param array<string,mixed> $report The report as Finalizer builds it.
	 * @return array<string,mixed>
	 */
	public static function entry( array $report ): array {
		$counts = array();
		foreach ( self::STATUSES as $status ) {
			$counts[ $status ] = (int) ( $report['counts'][ $status ] ?? 0 );
		}
		$totals = array();
		foreach ( self::PERIODS as $period ) {
			$totals[ $period ] = isset( $report['totals'][ $period ] ) ? (int) $report['totals'][ $period ] : null;
		}
		$cut = array();
		foreach ( self::PERIODS as $period ) {
			if ( ! empty( $report['cut'][ $period ] ) ) {
				$cut[] = $period;
			}
		}
		$rules = (array) ( $report['rules'] ?? array() );
		return array(
			'day'       => (string) ( $report['day'] ?? '' ),
			'source'    => (string) ( $report['source'] ?? '' ),
			'end'       => isset( $report['end'] ) ? (string) $report['end'] : null,
			'rules'     => array(
				'min_clicks' => $rules['min_clicks'] ?? null,
				'min_drop'   => $rules['min_drop'] ?? null,
				'noise'      => $rules['noise'] ?? null,
			),
			'counts'    => $counts,
			'totals'    => $totals,
			'site_down' => (string) ( $report['site_down'] ?? 'none' ),
			'cut'       => $cut,
			'skipped'   => (int) ( $report['skipped'] ?? 0 ),
			'bad_lines' => (int) ( $report['bad_lines'] ?? 0 ),
		);
	}

	/**
	 * The new list: the entry first, then the readable earlier ones, at most MAX.
	 *
	 * @param array<string,mixed> $entry    The new entry.
	 * @param array<int,mixed>    $previous The stored list.
	 * @return array<int,array<string,mixed>>
	 */
	public static function with( array $entry, array $previous ): array {
		$list = array( $entry );
		foreach ( $previous as $old ) {
			if ( is_array( $old ) ) {
				$list[] = $old;
			}
		}
		return array_slice( $list, 0, self::MAX );
	}

	/**
	 * The readable entries of a report, and how many could not be read.
	 *
	 * @param array<string,mixed> $report A stored report.
	 * @return array{entries:array<int,array<string,mixed>>,bad:int}
	 */
	public static function entries( array $report ): array {
		if ( ! isset( $report['history'] ) ) {
			return array(
				'entries' => array(),
				'bad'     => 0,
			);
		}
		$stored = $report['history'];
		if ( ! is_array( $stored ) || ! self::is_list( $stored ) ) {
			return array(
				'entries' => array(),
				'bad'     => 1,
			);
		}
		$entries = array();
		$bad     = 0;
		foreach ( $stored as $item ) {
			if ( is_array( $item ) && ! self::is_list( $item ) ) {
				$entries[] = $item;
			} else {
				++$bad;
			}
		}
		return array(
			'entries' => $entries,
			'bad'     => $bad,
		);
	}

	/**
	 * Whether the keys are 0, 1, 2, … (array_is_list needs PHP 8.1).
	 *
	 * @param array<mixed> $value An array.
	 */
	private static function is_list( array $value ): bool {
		return array_keys( $value ) === range( 0, count( $value ) - 1 ) || array() === $value;
	}

	/**
	 * The stored entries; one event-log line when some could not be read. Deletes nothing.
	 *
	 * @return array{entries:array<int,array<string,mixed>>,bad:int}
	 */
	public static function read(): array {
		$result = self::entries( Pages::report() );
		if ( $result['bad'] > 0 ) {
			Events::record( 'job', 'history-unreadable', 'failed', array( 'bad' => $result['bad'] ) );
		}
		return $result;
	}

	/**
	 * Pages losing clicks in an entry.
	 *
	 * @param array<string,mixed> $entry An entry.
	 */
	public static function flagged( array $entry ): int {
		$counts = (array) ( $entry['counts'] ?? array() );
		return (int) ( $counts['declining'] ?? 0 ) + (int) ( $counts['recent'] ?? 0 ) + (int) ( $counts['slow'] ?? 0 );
	}

	/**
	 * Whether the entry can be compared with the one below it (same source and rule numbers).
	 *
	 * @param array<string,mixed>      $entry An entry.
	 * @param array<string,mixed>|null $below The entry below, or null.
	 */
	public static function comparable( array $entry, ?array $below ): bool {
		return null === $below || ( ( $entry['source'] ?? null ) === ( $below['source'] ?? null ) && ( $entry['rules'] ?? null ) == ( $below['rules'] ?? null ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}

	/**
	 * An entry as one row of `wp performant-decay history`: the stored words, and an empty cell for null (SPEC F8).
	 *
	 * @param array<string,mixed> $entry An entry.
	 * @return array<string,int|string>
	 */
	public static function row( array $entry ): array {
		$counts = (array) ( $entry['counts'] ?? array() );
		$totals = (array) ( $entry['totals'] ?? array() );
		return array(
			'day'             => (string) ( $entry['day'] ?? '' ),
			'source'          => (string) ( $entry['source'] ?? '' ),
			'end'             => (string) ( $entry['end'] ?? '' ),
			'flagged'         => self::flagged( $entry ),
			'steady'          => (int) ( $counts['steady'] ?? 0 ),
			'dip'             => (int) ( $counts['dip'] ?? 0 ),
			'low'             => (int) ( $counts['low'] ?? 0 ),
			'ignored'         => (int) ( $counts['ignored'] ?? 0 ),
			'clicks'          => $totals['current'] ?? '',
			'clicks_previous' => $totals['previous'] ?? '',
			'clicks_year_ago' => $totals['year'] ?? '',
			'site_down'       => (string) ( $entry['site_down'] ?? 'none' ),
			'cut'             => implode( ',', (array) ( $entry['cut'] ?? array() ) ),
		);
	}

	/**
	 * Change in pages losing clicks against the entry below, or null when there is none or it is not comparable.
	 *
	 * @param array<string,mixed>      $entry An entry.
	 * @param array<string,mixed>|null $below The entry below, or null.
	 */
	public static function change( array $entry, ?array $below ): ?int {
		if ( null === $below || ! self::comparable( $entry, $below ) ) {
			return null;
		}
		return self::flagged( $entry ) - self::flagged( $below );
	}
}
