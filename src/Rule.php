<?php
/**
 * The rule: down, status, lost, hint, and the words for them (SPEC F1).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Pure: no database, no HTTP. Holds the three numbers it was built with.
 */
final class Rule {

	const FLAGGED = array( 'declining', 'recent', 'slow' );

	const DEFAULT_MIN_CLICKS = 10;
	const DEFAULT_MIN_DROP   = 20.0;
	const DEFAULT_NOISE      = 3.0;

	/**
	 * Floor of clicks needed to judge (M).
	 *
	 * @var int
	 */
	private $min_clicks;

	/**
	 * Smallest fall in percent (D).
	 *
	 * @var int|float
	 */
	private $min_drop;

	/**
	 * Standard deviations a fall must exceed (K).
	 *
	 * @var int|float
	 */
	private $noise;

	/**
	 * Use from_filters() or from_numbers().
	 *
	 * @param int       $min_clicks M, already checked.
	 * @param int|float $min_drop   D, already checked.
	 * @param int|float $noise      K, already checked.
	 */
	private function __construct( int $min_clicks, $min_drop, $noise ) {
		$this->min_clicks = $min_clicks;
		$this->min_drop   = $min_drop;
		$this->noise      = $noise;
	}

	/**
	 * The rule with the numbers the filters give; a bad value falls back to its default.
	 *
	 * @return Rule
	 */
	public static function from_filters(): Rule {
		return self::from_numbers(
			apply_filters( 'perfdecay_min_clicks', self::DEFAULT_MIN_CLICKS ), // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			apply_filters( 'perfdecay_min_drop', self::DEFAULT_MIN_DROP ),
			apply_filters( 'perfdecay_noise', self::DEFAULT_NOISE )
		);
	}

	/**
	 * The rule from numbers, such as a stored report's; a bad value falls back to its default.
	 *
	 * @param mixed $m Min clicks, whole 1 to 1,000.
	 * @param mixed $d Min drop percent, 0 to 100.
	 * @param mixed $k Noise, 1 to 5.
	 * @return Rule
	 */
	public static function from_numbers( $m, $d, $k ): Rule {
		$min_clicks = self::DEFAULT_MIN_CLICKS;
		if ( is_numeric( $m ) && floor( (float) $m ) === (float) $m && $m >= 1 && $m <= 1000 ) {
			$min_clicks = (int) $m;
		}
		$min_drop = self::in_range( $d, 0, 100, self::DEFAULT_MIN_DROP );
		$noise    = self::in_range( $k, 1, 5, self::DEFAULT_NOISE );
		return new self( $min_clicks, $min_drop, $noise );
	}

	/**
	 * A numeric value within a range, whole numbers as ints (exact arithmetic), else the default.
	 *
	 * @param mixed $value   Candidate.
	 * @param int   $min     Lowest allowed.
	 * @param int   $max     Highest allowed.
	 * @param float $fallback Fallback.
	 * @return int|float
	 */
	private static function in_range( $value, int $min, int $max, float $fallback ) {
		if ( ! is_numeric( $value ) || $value < $min || $value > $max ) {
			$value = $fallback;
		}
		$value = (float) $value;
		return floor( $value ) === $value ? (int) $value : $value;
	}

	/**
	 * The three numbers, in the shape the report stores.
	 *
	 * @return array{min_clicks: int, min_drop: int|float, noise: int|float}
	 */
	public function numbers(): array {
		return array(
			'min_clicks' => $this->min_clicks,
			'min_drop'   => $this->min_drop,
			'noise'      => $this->noise,
		);
	}

	/**
	 * Whether clicks fell from $ref to $cur by more than the floor, share and chance tests.
	 *
	 * @param int $ref Count in the earlier period.
	 * @param int $cur Count in the current period.
	 * @return bool
	 */
	public function down( int $ref, int $cur ): bool {
		$ref  = max( 0, $ref );
		$cur  = max( 0, $cur );
		$fall = $ref - $cur;
		return $ref >= $this->min_clicks
			&& $cur < $ref
			&& 100 * $fall >= $this->min_drop * $ref
			&& $fall * $fall >= $this->noise * $this->noise * ( $ref + $cur );
	}

	/**
	 * The first matching line of the status table.
	 *
	 * @param int  $cur     Clicks in the current period.
	 * @param int  $prev    Clicks in the previous period.
	 * @param int  $year    Clicks in the year-ago period.
	 * @param bool $ignored Whether the owner ignored the page.
	 * @return string
	 */
	public function status( int $cur, int $prev, int $year, bool $ignored = false ): string {
		$cur  = max( 0, $cur );
		$prev = max( 0, $prev );
		$year = max( 0, $year );
		$m    = $this->min_clicks;

		$down_prev = $this->down( $prev, $cur );
		$down_year = $year >= $m && $this->down( $year, $cur );

		if ( $ignored ) {
			return 'ignored';
		}
		if ( $prev < $m && $year < $m ) {
			return 'low';
		}
		if ( $down_prev && $down_year ) {
			return 'declining';
		}
		if ( $down_prev && ( $year >= $m || ( $year > 0 && $year <= $cur ) ) ) {
			return 'dip';
		}
		if ( $down_prev ) {
			return 'recent';
		}
		return $down_year ? 'slow' : 'steady';
	}

	/**
	 * Whether a status is flagged.
	 *
	 * @param string $status Stored status.
	 * @return bool
	 */
	public static function is_flagged( string $status ): bool {
		return in_array( $status, self::FLAGGED, true );
	}

	/**
	 * Clicks lost against the reference period; 0 when not flagged.
	 *
	 * @param string $status Stored status.
	 * @param int    $cur    Current clicks.
	 * @param int    $prev   Previous-period clicks.
	 * @param int    $year   Year-ago clicks.
	 * @return int
	 */
	public static function lost( string $status, int $cur, int $prev, int $year ): int {
		switch ( $status ) {
			case 'declining':
			case 'slow':
				return $year - $cur;
			case 'recent':
				return $prev - $cur;
		}
		return 0;
	}

	/**
	 * Which period `lost` is measured against: 'year', 'previous' or null.
	 *
	 * @param string $status Stored status.
	 * @return string|null
	 */
	public static function reference( string $status ): ?string {
		switch ( $status ) {
			case 'declining':
			case 'slow':
				return 'year';
			case 'recent':
				return 'previous';
		}
		return null;
	}

	/**
	 * Why a flagged page lost clicks, from impressions: 'shown-less', 'clicked-less' or null.
	 *
	 * @param string   $status   Stored status.
	 * @param int|null $ref_impr Impressions in the reference period.
	 * @param int|null $cur_impr Impressions in the current period; null when the page is missing from a cut period.
	 * @return string|null
	 */
	public function hint( string $status, ?int $ref_impr, ?int $cur_impr ): ?string {
		if ( ! self::is_flagged( $status ) || null === $cur_impr ) {
			return null;
		}
		return $this->down( $ref_impr ?? 0, $cur_impr ) ? 'shown-less' : 'clicked-less';
	}

	/**
	 * Whether the whole site is down: 'previous', 'year' or 'none'.
	 *
	 * @param int $cur_total  Clicks over every row, current period.
	 * @param int $prev_total Previous period.
	 * @param int $year_total Year-ago period.
	 * @return string
	 */
	public function site_down( int $cur_total, int $prev_total, int $year_total ): string {
		if ( $this->down( $prev_total, $cur_total ) ) {
			return 'previous';
		}
		return $this->down( $year_total, $cur_total ) ? 'year' : 'none';
	}

	/**
	 * The words shown for a status.
	 *
	 * @param string $status Stored status.
	 * @return string
	 */
	public function label( string $status ): string {
		switch ( $status ) {
			case 'ignored':
				return __( 'Ignored', 'performant-content-decay-alerts' );
			case 'low':
				return __( 'Too few clicks to judge', 'performant-content-decay-alerts' );
			case 'declining':
				return __( 'Losing clicks', 'performant-content-decay-alerts' );
			case 'dip':
				return __( 'Dip: level with a year ago', 'performant-content-decay-alerts' );
			case 'recent':
				return __( 'Losing clicks (no year to compare)', 'performant-content-decay-alerts' );
			case 'slow':
				return __( 'Down on a year ago', 'performant-content-decay-alerts' );
		}
		return __( 'Steady or growing', 'performant-content-decay-alerts' );
	}

	/**
	 * The sentence shown beside a status; '' when there is none.
	 *
	 * @param string $status Stored status.
	 * @param int    $year   Year-ago clicks.
	 * @return string
	 */
	public function note( string $status, int $year ): string {
		switch ( $status ) {
			case 'low':
				/* translators: %d: the minimum number of clicks needed to judge a page. */
				return sprintf( __( 'Fewer than %d clicks in each earlier period, so a change can\'t be told from chance.', 'performant-content-decay-alerts' ), $this->min_clicks );
			case 'dip':
				return __( 'Down on the 28 days before, but not on the same days a year ago: this looks seasonal.', 'performant-content-decay-alerts' );
			case 'recent':
				if ( $year <= 0 ) {
					return __( 'No year-ago clicks for this page, so this may be seasonal.', 'performant-content-decay-alerts' );
				}
				/* translators: 1: clicks a year ago, 2: the minimum number of clicks needed to judge a page. */
				return sprintf( __( 'Only %1$d clicks a year ago, fewer than %2$d, so this may be seasonal.', 'performant-content-decay-alerts' ), $year, $this->min_clicks );
		}
		return '';
	}
}
