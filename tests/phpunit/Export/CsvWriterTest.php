<?php
/**
 * CsvWriter: the ten columns, the formula guard and the byte-order mark (SPEC §8 F9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Export;

use Performant\ContentDecayAlerts\Export\CsvWriter;
use Performant\ContentDecayAlerts\Pages;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/seed-report.php';

/**
 * Writes the basic report's rows to a memory stream and reads the lines back.
 */
class CsvWriterTest extends WP_UnitTestCase {

	private const COLUMNS = array( 'url', 'status', 'hint', 'clicks', 'clicks_previous', 'clicks_year_ago', 'clicks_lost', 'impressions', 'position', 'flagged_since' );

	public function set_up() {
		parent::set_up();
		\Performant\ContentDecayAlerts\Lifecycle::install();
	}

	/**
	 * Write a file the way the download does: the mark and header, then the rows.
	 *
	 * @param array<int,array<string,mixed>> $rows     Stored rows.
	 * @param bool                           $has_year Whether the report has the year-ago period.
	 * @return string The bytes written.
	 */
	private function file( array $rows, bool $has_year = true ): string {
		$handle = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		CsvWriter::start( $handle );
		CsvWriter::write( $handle, $rows, $has_year );
		rewind( $handle );
		$bytes = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $bytes;
	}

	/**
	 * The lines after the mark, each parsed into its cells.
	 *
	 * @param string $bytes The whole file.
	 * @return array<int,array<int,string>>
	 */
	private function cells( string $bytes ): array {
		$body  = substr( $bytes, strlen( CsvWriter::BOM ) );
		$lines = explode( "\n", rtrim( $body, "\n" ) );
		return array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), $lines );
	}

	/**
	 * A stored row with the given URL and the rest as a flagged page.
	 *
	 * @param string $url The URL.
	 * @return array<string,mixed>
	 */
	private function row( string $url ): array {
		return array(
			'url'           => $url,
			'status'        => 'declining',
			'hint'          => null,
			'cur_clicks'    => 10,
			'prev_clicks'   => 20,
			'year_clicks'   => 30,
			'lost'          => 10,
			'cur_impr'      => 100,
			'cur_pos'       => '3.50',
			'flagged_since' => '2026-12-19',
		);
	}

	public function test_the_file_starts_with_the_byte_order_mark_and_the_ten_names(): void {
		$bytes = $this->file( array() );

		$this->assertSame( "\xEF\xBB\xBF", substr( $bytes, 0, 3 ) );
		$this->assertSame( self::COLUMNS, CsvWriter::FIELDS );
		$this->assertSame( self::COLUMNS, $this->cells( $bytes )[0] );
	}

	public function test_no_rows_gives_the_header_line_alone(): void {
		$this->assertCount( 1, $this->cells( $this->file( array() ) ) );
	}

	public function test_the_basic_report_flagged_rows_in_report_order(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$rows = Pages::flagged()['rows'];

		$lines = $this->cells( $this->file( $rows ) );

		$this->assertCount( 5, $lines );
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), array_map( static fn( $l ) => wp_parse_url( $l[0], PHP_URL_PATH ), array_slice( $lines, 1 ) ) );
		$this->assertSame( array( '60', '59', '58', '26' ), array_column( array_slice( $lines, 1 ), 6 ) );
	}

	public function test_a_gone_page_has_zero_now_and_its_earlier_numbers(): void {
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$lines = $this->cells( $this->file( Pages::flagged()['rows'] ) );
		$gone  = array_combine( self::COLUMNS, $lines[1] );

		$this->assertSame( '0', $gone['clicks'] );
		$this->assertSame( '40', $gone['clicks_previous'] );
		$this->assertSame( '60', $gone['clicks_year_ago'] );
		$this->assertSame( '0', $gone['impressions'] );
	}

	public function test_a_report_without_a_year_ago_leaves_that_column_empty(): void {
		$lines = $this->cells( $this->file( array( $this->row( 'https://example.com/a/' ) ), false ) );

		$this->assertSame( '', $lines[1][5] );
	}

	public function test_a_page_that_is_not_flagged_has_empty_hint_and_flagged_since(): void {
		$row                  = $this->row( 'https://example.com/steady/' );
		$row['status']        = 'steady';
		$row['hint']          = null;
		$row['flagged_since'] = null;
		$cells                = array_combine( self::COLUMNS, $this->cells( $this->file( array( $row ) ) )[1] );

		$this->assertSame( '', $cells['hint'] );
		$this->assertSame( '', $cells['flagged_since'] );
	}

	public function test_a_flagged_row_keeps_its_hint_and_date(): void {
		$row         = $this->row( 'https://example.com/a/' );
		$row['hint'] = 'Update the post';
		$cells       = array_combine( self::COLUMNS, $this->cells( $this->file( array( $row ) ) )[1] );

		$this->assertSame( 'Update the post', $cells['hint'] );
		$this->assertSame( '2026-12-19', $cells['flagged_since'] );
		$this->assertSame( '3.50', $cells['position'] );
	}

	/**
	 * Values that spreadsheets would read as formulas or as a new cell.
	 *
	 * @return array<string,array{string}>
	 */
	public static function dangerous_starts(): array {
		return array(
			'equals'   => array( '=HYPERLINK("x")' ),
			'plus'     => array( '+1' ),
			'minus'    => array( '-1' ),
			'at'       => array( '@SUM(A1)' ),
			'tab'      => array( "\tcmd" ),
			'carriage' => array( "\rcmd" ),
		);
	}

	/**
	 * Each risky start gets a single quote in front; the cell is otherwise unchanged.
	 *
	 * @dataProvider dangerous_starts
	 * @param string $value The cell's text.
	 */
	public function test_a_cell_that_starts_like_a_formula_gets_a_quote( string $value ): void {
		$row = $this->row( $value );

		$cells = $this->cells( $this->file( array( $row ) ) )[1];

		$this->assertSame( "'" . $value, $cells[0] );
	}

	public function test_a_normal_url_is_unchanged(): void {
		$cells = $this->cells( $this->file( array( $this->row( 'https://example.com/a/' ) ) ) )[1];

		$this->assertSame( 'https://example.com/a/', $cells[0] );
	}

	public function test_a_non_ascii_url_round_trips(): void {
		$url   = 'https://example.com/café-été/';
		$cells = $this->cells( $this->file( array( $this->row( $url ) ) ) )[1];

		$this->assertSame( $url, $cells[0] );
	}

	public function test_a_backslash_before_a_quote_round_trips_as_standard_csv(): void {
		// PHP 8.4 deprecates fputcsv() without an escape character (an error on PHP 8.5). The file is
		// RFC 4180, with no escape character, so a quote is only ever doubled.
		$url   = 'https://example.com/a\\"b/';
		$cells = $this->cells( $this->file( array( $this->row( $url ) ) ) )[1];

		$this->assertSame( $url, $cells[0] );
	}

	public function test_fields_maps_a_stored_row_to_the_ten_values(): void {
		$values = CsvWriter::fields( $this->row( 'https://example.com/a/' ), true );

		$this->assertSame( self::COLUMNS, array_keys( $values ) );
		$this->assertSame( 10, $values['clicks'] );
		$this->assertSame( 30, $values['clicks_year_ago'] );
		$this->assertSame( 10, $values['clicks_lost'] );
	}
}
