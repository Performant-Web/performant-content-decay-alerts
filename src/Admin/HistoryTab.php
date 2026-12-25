<?php
/**
 * The History tab: counts of the last reports, newest first (SPEC §8 F8).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Admin;

use Performant\ContentDecayAlerts\History;
use Performant\ContentDecayAlerts\Pages;

/**
 * A static table of at most ten rows. No chart, no colour for better or worse, no reasons.
 */
final class HistoryTab {

	/**
	 * Print the tab.
	 */
	public static function render(): void {
		$entries = History::read()['entries'];
		if ( array() === $entries ) {
			self::empty_state();
			return;
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: the number of reports listed. */
				_n(
					'The last %s report, newest first. These are counts only; the lists themselves aren\'t kept. A count moves when pages cross the rule\'s lines, so it is not a measure of how the site is doing.',
					'The last %s reports, newest first. These are counts only; the lists themselves aren\'t kept. A count moves when pages cross the rule\'s lines, so it is not a measure of how the site is doing.',
					count( $entries ),
					'performant-content-decay-alerts'
				),
				number_format_i18n( count( $entries ) )
			)
		) . '</p>';
		echo '<table class="widefat striped perfdecay-history"><thead><tr>';
		foreach ( self::headings() as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_values( $entries ) as $i => $entry ) {
			self::row( $entry, $entries[ $i + 1 ] ?? null );
		}
		echo '</tbody></table>';
	}

	/**
	 * The sentence for no entries, and the one for a report made before history was kept.
	 */
	private static function empty_state(): void {
		echo '<p>' . esc_html__( 'No history yet. Each finished check or import adds a line here, and the last 10 are kept.', 'performant-content-decay-alerts' ) . '</p>';
		if ( Pages::report() ) {
			echo '<p>' . esc_html__( 'The report on the Losing clicks tab was made before history was kept.', 'performant-content-decay-alerts' ) . '</p>';
		}
	}

	/**
	 * The column headings, in order.
	 *
	 * @return array<int,string>
	 */
	private static function headings(): array {
		return array(
			__( 'Date', 'performant-content-decay-alerts' ),
			__( 'Source', 'performant-content-decay-alerts' ),
			__( 'Period ends', 'performant-content-decay-alerts' ),
			__( 'Pages losing clicks', 'performant-content-decay-alerts' ),
			__( 'Change', 'performant-content-decay-alerts' ),
			__( 'Steady', 'performant-content-decay-alerts' ),
			__( 'Dip', 'performant-content-decay-alerts' ),
			__( 'Too few clicks', 'performant-content-decay-alerts' ),
			__( 'Ignored', 'performant-content-decay-alerts' ),
			__( 'Clicks in the current period', 'performant-content-decay-alerts' ),
			__( 'Notes', 'performant-content-decay-alerts' ),
		);
	}

	/**
	 * One row.
	 *
	 * @param array<string,mixed>      $entry An entry.
	 * @param array<string,mixed>|null $below The entry below it, or null.
	 */
	private static function row( array $entry, ?array $below ): void {
		$counts = (array) ( $entry['counts'] ?? array() );
		$import = 'import' === ( $entry['source'] ?? '' );
		$cells  = array(
			Screen::date( (string) ( $entry['day'] ?? '' ) ),
			$import ? __( 'Uploaded export', 'performant-content-decay-alerts' ) : __( 'Search Console check', 'performant-content-decay-alerts' ),
			$import || empty( $entry['end'] ) ? '—' : Screen::date( (string) $entry['end'] ),
			number_format_i18n( History::flagged( $entry ) ),
			self::change( $entry, $below ),
			number_format_i18n( (int) ( $counts['steady'] ?? 0 ) ),
			number_format_i18n( (int) ( $counts['dip'] ?? 0 ) ),
			number_format_i18n( (int) ( $counts['low'] ?? 0 ) ),
			number_format_i18n( (int) ( $counts['ignored'] ?? 0 ) ),
			self::clicks( $entry ),
			self::notes( $entry ),
		);
		echo '<tr>';
		foreach ( $cells as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}
		echo '</tr>';
	}

	/**
	 * The Change cell: +n, −n, 0, or — (with the reason when the entries can't be compared).
	 *
	 * @param array<string,mixed>      $entry An entry.
	 * @param array<string,mixed>|null $below The entry below it, or null.
	 */
	private static function change( array $entry, ?array $below ): string {
		$change = History::change( $entry, $below );
		if ( null === $change ) {
			return History::comparable( $entry, $below ) ? '—' : '— ' . __( 'Not comparable: the source or the rule\'s numbers differ.', 'performant-content-decay-alerts' );
		}
		if ( 0 === $change ) {
			return '0';
		}
		return ( $change > 0 ? '+' : '−' ) . number_format_i18n( abs( $change ) );
	}

	/**
	 * Current clicks, with the previous and year-ago totals beside it.
	 *
	 * @param array<string,mixed> $entry An entry.
	 */
	private static function clicks( array $entry ): string {
		$totals = (array) ( $entry['totals'] ?? array() );
		$show   = static fn( $v ): string => null === $v ? '—' : number_format_i18n( (int) $v );
		return sprintf(
			/* translators: 1: clicks now, 2: the 28 days before, 3: the same days a year earlier. */
			__( '%1$s (previous %2$s, year ago %3$s)', 'performant-content-decay-alerts' ),
			$show( $totals['current'] ?? null ),
			$show( $totals['previous'] ?? null ),
			$show( $totals['year'] ?? null )
		);
	}

	/**
	 * The notes, joined with "; ".
	 *
	 * @param array<string,mixed> $entry An entry.
	 */
	private static function notes( array $entry ): string {
		$notes = array();
		if ( 'none' !== ( $entry['site_down'] ?? 'none' ) ) {
			$notes[] = __( 'Clicks down across the whole site', 'performant-content-decay-alerts' );
		}
		if ( ! empty( $entry['cut'] ) ) {
			$notes[] = __( 'Some pages with few clicks may be missing', 'performant-content-decay-alerts' );
		}
		$bad = (int) ( $entry['bad_lines'] ?? 0 );
		if ( 'import' === ( $entry['source'] ?? '' ) && $bad > 0 ) {
			/* translators: %s: number of lines. */
			$notes[] = sprintf( _n( '%s line of the file could not be read', '%s lines of the file could not be read', $bad, 'performant-content-decay-alerts' ), number_format_i18n( $bad ) );
		}
		return implode( '; ', $notes );
	}
}
