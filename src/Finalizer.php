<?php
/**
 * Judges staging rows in batches and builds the report's facts (SPEC §8 F3 steps 3 and 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Called by the check job and the import job; the job keeps the context (its cursor) between calls.
 */
final class Finalizer {

	private const BATCH   = 500;
	private const SECONDS = 20;

	private const PERIODS = array(
		'current'  => 'cur',
		'previous' => 'prev',
		'year'     => 'year',
	);

	/**
	 * Judge up to 500 staging rows after the cursor, within 20 seconds, and write them with one statement.
	 *
	 * @param array<string,mixed> $ctx The job's context (after_id, day, periods, cut, cut_clicks, rules, has_year, done).
	 * @return array<string,mixed> The context, moved on.
	 */
	public static function judge_batch( array $ctx ): array {
		$started = microtime( true );
		$rows    = Pages::staging_batch( (int) ( $ctx['after_id'] ?? 0 ), self::BATCH );
		$rule    = self::rule( $ctx );
		$live    = Pages::live_by_hashes( array_column( $rows, 'url_hash' ) );
		$judged  = array();
		$limit   = self::seconds( $ctx );
		$stopped = false;

		foreach ( $rows as $row ) {
			if ( null !== $row['year_clicks'] ) {
				$ctx['has_year'] = true;
			}
			$row      = self::fill( $row, $ctx );
			$row      = self::carry( $row, $live[ $row['url_hash'] ] ?? null );
			$judged[] = self::judge( $row, $live[ $row['url_hash'] ] ?? null, $rule, (string) ( $ctx['day'] ?? '' ) );

			$ctx['after_id'] = (int) $row['id'];
			if ( microtime( true ) - $started >= $limit ) {
				$stopped = true;
				break;
			}
		}

		Pages::save_judged( $judged );
		$ctx['done'] = ! $stopped && count( $rows ) < self::BATCH;
		return $ctx;
	}

	/**
	 * The time cap for one batch; tests set `seconds` in the context to force an early stop.
	 *
	 * @param array<string,mixed> $ctx The job's context.
	 */
	private static function seconds( array $ctx ): float {
		$s = $ctx['seconds'] ?? null;
		return ( is_int( $s ) || is_float( $s ) ) && $s >= 0 && $s <= self::SECONDS ? (float) $s : (float) self::SECONDS;
	}

	/**
	 * The report after the last batch; the caller then runs Pages::swap().
	 *
	 * @param array<string,mixed> $ctx   The job's context.
	 * @param array<string,mixed> $facts source, end, periods, compared_with, max_rows, skipped and bad_lines.
	 * @return array<string,mixed>
	 */
	public static function report( array $ctx, array $facts ): array {
		$have   = (array) ( $ctx['periods'] ?? array() );
		$totals = Pages::staging_totals();
		foreach ( array_keys( self::PERIODS ) as $period ) {
			if ( ! in_array( $period, $have, true ) ) {
				$totals[ $period ] = null;
			}
		}
		$site_down = self::rule( $ctx )->site_down( (int) $totals['current'], (int) $totals['previous'], (int) $totals['year'] );

		$report = array(
			'totals'    => $totals,
			'site_down' => $site_down,
			'counts'    => Pages::staging_counts(),
			'has_year'  => (bool) ( $ctx['has_year'] ?? false ),
			'rules'     => $ctx['rules'] ?? self::rule( $ctx )->numbers(),
			'cut'       => $ctx['cut'] ?? array(),
			'day'       => $ctx['day'] ?? '',
			'time'      => time(),
		);
		foreach ( array( 'source', 'end', 'periods', 'compared_with', 'max_rows', 'skipped', 'bad_lines' ) as $key ) {
			$report[ $key ] = $facts[ $key ] ?? null;
		}
		return $report;
	}

	/**
	 * The rule with the numbers the job took when it started.
	 *
	 * @param array<string,mixed> $ctx The job's context.
	 */
	private static function rule( array $ctx ): Rule {
		$n = (array) ( $ctx['rules'] ?? array() );
		return isset( $n['min_clicks'], $n['min_drop'], $n['noise'] )
			? Rule::from_numbers( $n['min_clicks'], $n['min_drop'], $n['noise'] )
			: Rule::from_numbers( Rule::DEFAULT_MIN_CLICKS, Rule::DEFAULT_MIN_DROP, Rule::DEFAULT_NOISE );
	}

	/**
	 * Absent periods count as 0; a row missing from a cut current period gets the last row's clicks.
	 *
	 * @param array<string,mixed> $row A staging row.
	 * @param array<string,mixed> $ctx The job's context.
	 * @return array<string,mixed>
	 */
	private static function fill( array $row, array $ctx ): array {
		foreach ( (array) ( $ctx['periods'] ?? array() ) as $period ) {
			$p = self::PERIODS[ $period ] ?? null;
			if ( null === $p ) {
				continue;
			}
			if ( null === $row[ "{$p}_clicks" ] ) {
				$cut                  = 'current' === $period && ! empty( $ctx['cut']['current'] );
				$row[ "{$p}_clicks" ] = $cut ? (int) ( $ctx['cut_clicks']['current'] ?? 0 ) : 0;
				if ( $cut ) {
					continue;
				}
			}
			$row[ "{$p}_impr" ] = (int) ( $row[ "{$p}_impr" ] ?? 0 );
		}
		return $row;
	}

	/**
	 * Carry the owner's choices and the match from the live row, or match the URL.
	 *
	 * @param array<string,mixed>      $row  A filled staging row.
	 * @param array<string,mixed>|null $live The live row with the same URL.
	 * @return array<string,mixed>
	 */
	private static function carry( array $row, ?array $live ): array {
		$row['ignored'] = $live ? (int) $live['ignored'] : 0;
		if ( $live && 'post' === $live['object_type'] && PageMatcher::qualifies( (int) $live['object_id'] ) ) {
			$row['object_type'] = 'post';
			$row['object_id']   = (int) $live['object_id'];
			return $row;
		}
		return array_merge( $row, PageMatcher::match( (string) $row['url'] ) );
	}

	/**
	 * Status, lost, hint, flagged_since and notified.
	 *
	 * @param array<string,mixed>      $row  A filled, matched row.
	 * @param array<string,mixed>|null $live The live row with the same URL.
	 * @param Rule                     $rule The rule.
	 * @param string                   $day  The job's day.
	 * @return array<string,mixed>
	 */
	private static function judge( array $row, ?array $live, Rule $rule, string $day ): array {
		$cur  = (int) $row['cur_clicks'];
		$prev = (int) $row['prev_clicks'];
		$year = (int) $row['year_clicks'];

		$row['status'] = $rule->status( $cur, $prev, $year, (bool) $row['ignored'] );
		$row['lost']   = Rule::lost( $row['status'], $cur, $prev, $year );
		$reference     = Rule::reference( $row['status'] );
		$ref_impr      = 'year' === $reference ? (int) $row['year_impr'] : (int) $row['prev_impr'];
		$row['hint']   = $rule->hint( $row['status'], $ref_impr, null === $row['cur_impr'] ? null : (int) $row['cur_impr'] );

		$was_flagged = $live && Rule::is_flagged( (string) $live['status'] );
		if ( ! Rule::is_flagged( $row['status'] ) ) {
			$row['flagged_since'] = null;
			$row['notified']      = 0;
		} elseif ( $was_flagged ) {
			$row['flagged_since'] = $live['flagged_since'];
			$row['notified']      = (int) $live['notified'];
		} else {
			$row['flagged_since'] = $day;
			$row['notified']      = 0;
		}
		return $row;
	}
}
