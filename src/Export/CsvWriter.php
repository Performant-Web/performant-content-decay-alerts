<?php
/**
 * The CSV file of a report: a stored page row to the ten columns, and the lines written to a stream (SPEC §8 F9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Export;

/**
 * One mapping for `wp performant-decay list --format=csv` and the download, so they can't drift apart.
 */
final class CsvWriter {

	/**
	 * The byte-order mark, written first. Kept as one constant so removing it later is a one-line change (SPEC §15.6).
	 */
	public const BOM = "\xEF\xBB\xBF";

	public const FIELDS = array( 'url', 'status', 'hint', 'clicks', 'clicks_previous', 'clicks_year_ago', 'clicks_lost', 'impressions', 'position', 'flagged_since' );

	/**
	 * Characters that make a spreadsheet read a cell as a formula, or as the start of a new cell or line.
	 */
	private const RISKY_START = "=+-@\t\r";

	/**
	 * The mark and the header line.
	 *
	 * @param resource $handle An open stream.
	 */
	public static function start( $handle ): void {
		fwrite( $handle, self::BOM ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fputcsv( $handle, self::FIELDS, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
	}

	/**
	 * One line per row, each cell through the formula guard.
	 *
	 * @param resource                       $handle   An open stream.
	 * @param array<int,array<string,mixed>> $rows     Stored rows, in the order to write them.
	 * @param bool                           $has_year Whether the report has the year-ago period.
	 */
	public static function write( $handle, array $rows, bool $has_year ): void {
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( self::fields( $row, $has_year ) as $value ) {
				$cells[] = self::guard( null === $value ? '' : (string) $value );
			}
			fputcsv( $handle, $cells, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		}
	}

	/**
	 * A stored row as the ten values. Nulls stay null here, so `list --format=json` is unchanged; write() empties them.
	 *
	 * @param array<string,mixed> $row      The stored row.
	 * @param bool                $has_year Whether the report has the year-ago period.
	 * @return array<string,mixed>
	 */
	public static function fields( array $row, bool $has_year ): array {
		return array(
			'url'             => (string) $row['url'],
			'status'          => (string) $row['status'],
			'hint'            => (string) ( $row['hint'] ?? '' ),
			'clicks'          => $row['cur_clicks'],
			'clicks_previous' => $row['prev_clicks'],
			'clicks_year_ago' => $has_year ? $row['year_clicks'] : '',
			'clicks_lost'     => $row['lost'],
			'impressions'     => $row['cur_impr'],
			'position'        => $row['cur_pos'],
			'flagged_since'   => (string) ( $row['flagged_since'] ?? '' ),
		);
	}

	/**
	 * A single quote before a cell that would be read as a formula.
	 *
	 * @param string $cell The cell's text.
	 */
	private static function guard( string $cell ): string {
		if ( '' !== $cell && false !== strpos( self::RISKY_START, $cell[0] ) ) {
			return "'" . $cell;
		}
		return $cell;
	}
}
