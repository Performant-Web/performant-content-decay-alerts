<?php
/**
 * CsvReader: checks a Search Console export and reads it in resumable chunks.
 *
 * Columns are read by position, never by heading, so any interface language works.
 * The file is only ever read with fgetcsv(); it is never included, executed or written.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Import;

// A stream read in chunks is the point of this class; WP_Filesystem has no equivalent.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread

use WP_Error;

/**
 * SPEC F6 and §9.
 */
class CsvReader {

	const MAX_BYTES          = 2097152;
	const COLUMNS            = 9;
	const ONE_PERIOD_COLUMNS = 5;

	const BOM = "\xEF\xBB\xBF";

	/**
	 * Check a file against F6's refusal table (first matching line wins).
	 *
	 * @param string $path File on disk.
	 * @return true|WP_Error
	 */
	public static function check( string $path ) {
		if ( is_file( $path ) && filesize( $path ) > self::MAX_BYTES ) {
			return self::refusal( 'perfdecay_too_large', __( 'This file is larger than 2 MB.', 'performant-content-decay-alerts' ) );
		}
		$handle = is_file( $path ) ? fopen( $path, 'rb' ) : false;
		if ( false === $handle ) {
			return self::not_export();
		}
		$result = self::check_handle( $handle );
		fclose( $handle );
		return $result;
	}

	/**
	 * Read up to $max_lines data lines from a byte offset.
	 *
	 * @param string $path      File on disk.
	 * @param int    $offset    Byte offset; 0 skips the BOM and the header line.
	 * @param int    $max_lines Most data lines to read in this call.
	 * @return array{rows: array<int, array<string, mixed>>, bad: int, offset: int, eof: bool}
	 */
	public static function read( string $path, int $offset, int $max_lines ): array {
		$out    = array(
			'rows'   => array(),
			'bad'    => 0,
			'offset' => $offset,
			'eof'    => true,
		);
		$handle = is_file( $path ) ? fopen( $path, 'rb' ) : false;
		if ( false === $handle ) {
			return $out;
		}
		if ( 0 === $offset ) {
			self::skip_header( $handle );
		} else {
			fseek( $handle, $offset );
		}
		$lines = 0;
		while ( $lines < $max_lines ) {
			$fields = fgetcsv( $handle, 0, ',', '"', '' );
			if ( false === $fields ) {
				break;
			}
			if ( array( null ) === $fields ) {
				continue; // A blank line is not a data line.
			}
			++$lines;
			$row = self::row( $fields );
			if ( null === $row ) {
				++$out['bad'];
			} else {
				$out['rows'][] = $row;
			}
		}
		$out['offset'] = (int) ftell( $handle );
		clearstatcache( true, $path );
		$out['eof'] = feof( $handle ) || $out['offset'] >= filesize( $path );
		fclose( $handle );
		return $out;
	}

	/**
	 * Check the header, the first data line and the encoding.
	 *
	 * @param resource $handle Open file.
	 * @return true|WP_Error
	 */
	private static function check_handle( $handle ) {
		$header = self::skip_header( $handle );
		if ( null === $header ) {
			return self::not_export();
		}
		if ( self::ONE_PERIOD_COLUMNS === count( $header ) ) {
			return self::refusal(
				'perfdecay_one_period',
				__( 'This file has one period. In Search Console, choose Compare in the date filter, then export again.', 'performant-content-decay-alerts' )
			);
		}
		if ( self::COLUMNS !== count( $header ) ) {
			return self::not_export();
		}
		$after_header = (int) ftell( $handle );
		if ( ! self::header_is_utf8( $handle ) ) {
			return self::not_export();
		}
		fseek( $handle, $after_header );
		$first = null;
		$line  = fgets( $handle );
		while ( false !== $line ) {
			if ( ! preg_match( '//u', $line ) ) {
				return self::not_export();
			}
			if ( null === $first && '' !== trim( $line ) ) {
				$first = $line;
			}
			$line = fgets( $handle );
		}
		if ( null === $first || 0 !== strpos( ltrim( $first, " \t\"" ), 'http' ) ) {
			return self::not_export();
		}
		return true;
	}

	/**
	 * The header line's raw bytes (after any BOM) must be UTF-8, like every other line. fgetcsv() would hide this.
	 *
	 * @param resource $handle Open file; its position is left changed, so callers seek back.
	 */
	private static function header_is_utf8( $handle ): bool {
		fseek( $handle, 0 );
		$start = ( self::BOM === fread( $handle, 3 ) ) ? 3 : 0;
		fseek( $handle, $start );
		$line = fgets( $handle );
		return false !== $line && (bool) preg_match( '//u', $line );
	}

	/**
	 * Move past the BOM and the header line; return the header's fields, or null when there is none.
	 *
	 * @param resource $handle Open file at its start.
	 * @return array<int, string|null>|null
	 */
	private static function skip_header( $handle ): ?array {
		if ( self::BOM === fread( $handle, 3 ) ) {
			$start = 3;
		} else {
			$start = 0;
		}
		fseek( $handle, $start );
		$header = fgetcsv( $handle, 0, ',', '"', '' );
		if ( false === $header || array( null ) === $header ) {
			return null;
		}
		return $header;
	}

	/**
	 * One data line as a row, or null when it can't be read.
	 *
	 * @param array<int, string|null> $f Fields of the line.
	 * @return array<string, mixed>|null
	 */
	private static function row( array $f ): ?array {
		if ( self::COLUMNS !== count( $f ) ) {
			return null;
		}
		$numbers = array();
		foreach ( array( 1, 2, 3, 4, 7, 8 ) as $i ) {
			$value = trim( (string) $f[ $i ] );
			if ( '' === $value && $i >= 7 ) {
				$value = '0'; // An empty position is kept as 0.
			}
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$numbers[ $i ] = (float) $value;
		}
		return array(
			'url'        => trim( (string) $f[0] ),
			'cur_clicks' => (int) round( $numbers[1] ),
			'cur_impr'   => (int) round( $numbers[3] ),
			'cur_pos'    => round( $numbers[7], 2 ),
			'ref_clicks' => (int) round( $numbers[2] ),
			'ref_impr'   => (int) round( $numbers[4] ),
			'ref_pos'    => round( $numbers[8], 2 ),
		);
	}

	/**
	 * A 400 refusal.
	 *
	 * @param string $code    Error code.
	 * @param string $message Text shown to the owner.
	 */
	private static function refusal( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}

	/**
	 * The third line of the refusal table.
	 */
	private static function not_export(): WP_Error {
		return self::refusal( 'perfdecay_not_export', __( "This doesn't look like the Pages table of a Search Console export.", 'performant-content-decay-alerts' ) );
	}
}
