<?php
/**
 * CsvReader: the F6 refusal table and reading by position.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Import;

use Performant\ContentDecayAlerts\Import\CsvReader;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers CsvReader::check() and CsvReader::read().
 */
class CsvReaderTest extends WP_UnitTestCase {

	/**
	 * Temp files to remove.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * Remove the temp files.
	 */
	public function tear_down() {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		parent::tear_down();
	}

	private function temp( string $contents ): string {
		$path          = wp_tempnam( 'perfdecay-csv' );
		$this->files[] = $path;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	private function fixture( string $name ): string {
		$raw = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/decay-lab/exports/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return str_replace( '{home}', untrailingslashit( home_url() ), $raw );
	}

	private function assert_refused( $result, string $code, string $text ) {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $text, $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	private function not_export_text(): string {
		return "This doesn't look like the Pages table of a Search Console export.";
	}

	public function test_a_file_over_2_mb_is_refused() {
		$path = $this->temp( str_repeat( 'a', CsvReader::MAX_BYTES + 1 ) );
		$this->assert_refused( CsvReader::check( $path ), 'perfdecay_too_large', 'This file is larger than 2 MB.' );
	}

	public function test_one_period_file_is_refused() {
		$this->assert_refused(
			CsvReader::check( $this->temp( $this->fixture( 'one-period.csv' ) ) ),
			'perfdecay_one_period',
			'This file has one period. In Search Console, choose Compare in the date filter, then export again.'
		);
	}

	public function test_other_files_are_not_an_export() {
		$header = "Top pages,a,b,c,d,e,f,g,h\n";
		$cases  = array(
			'not an export' => $this->fixture( 'not-an-export.csv' ),
			'header only'   => $header,
			'empty'         => '',
			'latin-1'       => $header . "http://example.org/caf\xE9/,1,2,3,4,5%,6%,7,8\n",
			'no such file'  => null,
		);
		foreach ( $cases as $label => $contents ) {
			$path = null === $contents ? '/nonexistent/file.csv' : $this->temp( $contents );
			$this->assert_refused( CsvReader::check( $path ), 'perfdecay_not_export', $this->not_export_text() );
			unset( $label );
		}
	}

	public function test_a_non_utf8_header_is_refused_even_when_the_data_is_utf8() {
		// SPEC F6: the whole file must be UTF-8, the header included.
		$header = "Top pages\xE9,Clicks,Clicks,Impressions,Impressions,CTR,CTR,Position,Position\n";
		$data   = "http://example.org/a/,1,2,3,4,5%,6%,7,8\n";
		$this->assert_refused( CsvReader::check( $this->temp( $header . $data ) ), 'perfdecay_not_export', $this->not_export_text() );
	}

	public function test_the_lab_exports_pass() {
		$this->assertTrue( CsvReader::check( $this->temp( $this->fixture( 'export-previous.csv' ) ) ) );
		$this->assertTrue( CsvReader::check( $this->temp( $this->fixture( 'export-year.csv' ) ) ) );
		$this->assertTrue( CsvReader::check( $this->temp( $this->fixture( 'recorded-en.csv' ) ) ) );
	}

	public function test_previous_export_is_read_by_position_in_file_order() {
		$result = CsvReader::read( $this->temp( $this->fixture( 'export-previous.csv' ) ), 0, 500 );
		$this->assertSame( 0, $result['bad'] );
		$this->assertTrue( $result['eof'] );
		$this->assertCount( 8, $result['rows'] );
		$home = untrailingslashit( home_url() );
		$this->assertSame(
			array(
				'url'        => $home . '/guide-a/',
				'cur_clicks' => 61,
				'cur_impr'   => 1500,
				'cur_pos'    => 7.5,
				'ref_clicks' => 100,
				'ref_impr'   => 2800,
				'ref_pos'    => 4.25,
			),
			$result['rows'][3]
		);
		$gone = $result['rows'][7];
		$this->assertSame( array( 0, 0, 0.0, 40, 800, 4.25 ), array( $gone['cur_clicks'], $gone['cur_impr'], $gone['cur_pos'], $gone['ref_clicks'], $gone['ref_impr'], $gone['ref_pos'] ) );
	}

	public function test_year_export_reads_the_year_ago_numbers() {
		$result = CsvReader::read( $this->temp( $this->fixture( 'export-year.csv' ) ), 0, 500 );
		$this->assertSame( 120, $result['rows'][2]['ref_clicks'] );
		$this->assertSame( 0, $result['rows'][5]['ref_clicks'] );
	}

	public function test_crlf_and_no_bom_or_with_bom_read_the_same() {
		$plain = $this->fixture( 'export-previous.csv' );
		$base  = CsvReader::read( $this->temp( $plain ), 0, 500 )['rows'];
		$crlf  = CsvReader::read( $this->temp( str_replace( "\n", "\r\n", $plain ) ), 0, 500 );
		$bom   = CsvReader::read( $this->temp( CsvReader::BOM . $plain ), 0, 500 );
		$this->assertSame( $base, $crlf['rows'] );
		$this->assertSame( $base, $bom['rows'] );
		$this->assertTrue( CsvReader::check( $this->temp( CsvReader::BOM . $plain ) ) );
		$this->assertTrue( CsvReader::check( $this->temp( str_replace( "\n", "\r\n", $plain ) ) ) );
	}

	public function test_recorded_file_reads_the_basic_rows() {
		$recorded = CsvReader::read( $this->temp( $this->fixture( 'recorded-en.csv' ) ), 0, 500 );
		$previous = CsvReader::read( $this->temp( $this->fixture( 'export-previous.csv' ) ), 0, 500 );
		$this->assertSame( $previous['rows'], $recorded['rows'] );
	}

	public function test_a_long_file_is_read_in_resumable_chunks() {
		$lines = "Top pages,a,b,c,d,e,f,g,h\n";
		for ( $i = 1; $i <= 1200; $i++ ) {
			$lines .= "http://example.org/p$i/,$i,1,10,5,1%,1%,3.5,4\n";
		}
		$path   = $this->temp( $lines );
		$offset = 0;
		$total  = 0;
		$calls  = 0;
		do {
			$chunk  = CsvReader::read( $path, $offset, 500 );
			$total += count( $chunk['rows'] );
			$offset = $chunk['offset'];
			++$calls;
			if ( $calls < 3 ) {
				$this->assertFalse( $chunk['eof'] );
			}
		} while ( ! $chunk['eof'] && $calls < 10 );
		$this->assertSame( 3, $calls );
		$this->assertSame( 1200, $total );
		$this->assertTrue( $chunk['eof'] );
	}

	public function test_bad_lines_are_counted_and_skipped() {
		$csv    = "Top pages,a,b,c,d,e,f,g,h\n"
			. "http://example.org/ok/,1,2,3,4,5%,6%,7,8\n"
			. "http://example.org/short/,1,2,3,4,5%,6%,7\n"
			. "http://example.org/abc/,abc,2,3,4,5%,6%,7,8\n";
		$result = CsvReader::read( $this->temp( $csv ), 0, 500 );
		$this->assertSame( 2, $result['bad'] );
		$this->assertCount( 1, $result['rows'] );
	}
}
