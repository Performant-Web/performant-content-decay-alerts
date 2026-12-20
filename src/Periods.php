<?php
/**
 * The three 28-day ranges of a report.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure date arithmetic (SPEC F1). UTC, so no time zone or daylight-saving change can shift a day.
 */
final class Periods {

	/**
	 * Current, previous and year-ago ranges, inclusive, as Y-m-d pairs.
	 *
	 * @param string $end Last day with final data, Y-m-d.
	 * @return array<string, array{0: string, 1: string}>
	 * @throws InvalidArgumentException When $end is not a valid Y-m-d date.
	 */
	public static function from_end( string $end ): array {
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $end, new DateTimeZone( 'UTC' ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $end ) {
			throw new InvalidArgumentException( 'end must be a valid Y-m-d date.' );
		}
		return array(
			'current'  => self::range( $day, 27, 0 ),
			'previous' => self::range( $day, 55, 28 ),
			'year'     => self::range( $day, 391, 364 ),
		);
	}

	/**
	 * A range from $from days before $end to $to days before $end.
	 *
	 * @param DateTimeImmutable $end  The end day.
	 * @param int               $from Days back for the first day.
	 * @param int               $to   Days back for the last day.
	 * @return array{0: string, 1: string}
	 */
	private static function range( DateTimeImmutable $end, int $from, int $to ): array {
		return array(
			$end->modify( '-' . $from . ' days' )->format( 'Y-m-d' ),
			$end->modify( '-' . $to . ' days' )->format( 'Y-m-d' ),
		);
	}
}
