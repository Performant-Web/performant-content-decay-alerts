<?php
/**
 * The pages table: staging writes, the swap and the report (SPEC §8 F3, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Every SQL statement on the pages table lives here. Every method returns its empty value when the table is missing.
 */
final class Pages {

	public const REPORT_OPTION = 'perfdecay_report';

	private const MAX_ROWS = 500;

	private const PERIODS = array(
		'current'  => 'cur',
		'previous' => 'prev',
		'year'     => 'year',
	);

	/**
	 * Columns save_judged() writes, with their placeholder.
	 */
	private const JUDGED = array(
		'object_type'   => '%s',
		'object_id'     => '%d',
		'cur_clicks'    => '%d',
		'prev_clicks'   => '%d',
		'year_clicks'   => '%d',
		'cur_impr'      => '%d',
		'prev_impr'     => '%d',
		'year_impr'     => '%d',
		'cur_pos'       => '%s',
		'prev_pos'      => '%s',
		'year_pos'      => '%s',
		'status'        => '%s',
		'hint'          => '%s',
		'lost'          => '%d',
		'flagged_since' => '%s',
		'notified'      => '%d',
		'ignored'       => '%d',
	);

	/**
	 * Write one period's numbers of up to 500 URLs as staging rows, one statement.
	 *
	 * @param string                         $period `current`, `previous` or `year`.
	 * @param array<int,array<string,mixed>> $rows Each `[ 'url', 'clicks', 'impressions', 'position' ]`.
	 * @return int Rows written.
	 * @throws \InvalidArgumentException For an unknown period or more than 500 rows.
	 */
	public static function stage( string $period, array $rows ): int {
		if ( ! isset( self::PERIODS[ $period ] ) ) {
			throw new \InvalidArgumentException( 'Unknown period.' );
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			throw new \InvalidArgumentException( 'At most 500 rows per call.' );
		}
		if ( ! $rows ) {
			return 0;
		}
		global $wpdb;
		$p      = self::PERIODS[ $period ];
		$values = array();
		foreach ( array_values( $rows ) as $row ) {
			$url      = (string) $row['url'];
			$values[] = $wpdb->prepare(
				'(1, %s, %s, %d, %d, %s)',
				md5( $url ),
				$url,
				(int) round( (float) $row['clicks'] ),
				(int) round( (float) $row['impressions'] ),
				number_format( round( (float) $row['position'], 2 ), 2, '.', '' )
			);
		}
		$sql = $wpdb->prepare( 'INSERT INTO %i (gen, url_hash, url, %i, %i, %i) VALUES ', Lifecycle::table(), "{$p}_clicks", "{$p}_impr", "{$p}_pos" )
			. implode( ', ', $values )
			. $wpdb->prepare( ' ON DUPLICATE KEY UPDATE %i = VALUES(%i), %i = VALUES(%i), %i = VALUES(%i)', "{$p}_clicks", "{$p}_clicks", "{$p}_impr", "{$p}_impr", "{$p}_pos", "{$p}_pos" );
		return max( 0, self::run( $sql ) );
	}

	/**
	 * Staging rows after an id, oldest first.
	 *
	 * @param int $after_id Last id already seen.
	 * @param int $limit    Rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public static function staging_batch( int $after_id, int $limit = 500 ): array {
		global $wpdb;
		$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 1 AND id > %d ORDER BY id ASC LIMIT %d', Lifecycle::table(), $after_id, max( 1, $limit ) );
		return self::rows( $sql );
	}

	/**
	 * Live rows for these url hashes, keyed by hash, in one query.
	 *
	 * @param array<int,string> $hashes The md5 hashes.
	 * @return array<string,array<string,mixed>>
	 */
	public static function live_by_hashes( array $hashes ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_map( 'strval', $hashes ) ) );
		if ( ! $hashes ) {
			return array();
		}
		$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 0 AND url_hash IN (', Lifecycle::table() )
			. implode( ', ', array_fill( 0, count( $hashes ), '%s' ) ) . ')';
		$out = array();
		foreach ( self::rows( $wpdb->prepare( $sql, $hashes ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$out[ $row['url_hash'] ] = $row;
		}
		return $out;
	}

	/**
	 * Write the judged columns of staging rows by id, one statement.
	 *
	 * @param array<int,array<string,mixed>> $rows Staging rows (as staging_batch returns them) with the judged columns set.
	 * @throws \InvalidArgumentException For more than 500 rows.
	 */
	public static function save_judged( array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		if ( count( $rows ) > self::MAX_ROWS ) {
			throw new \InvalidArgumentException( 'At most 500 rows per call.' );
		}
		global $wpdb;
		$values = array();
		foreach ( $rows as $row ) {
			$parts = array(
				$wpdb->prepare( '%d, 1, %s, %s', (int) $row['id'], (string) $row['url_hash'], (string) $row['url'] ),
			);
			foreach ( self::JUDGED as $column => $format ) {
				$parts[] = isset( $row[ $column ] ) ? $wpdb->prepare( $format, $row[ $column ] ) : 'NULL'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			$values[] = '(' . implode( ', ', $parts ) . ')';
		}
		$columns = array_merge( array( 'id', 'gen', 'url_hash', 'url' ), array_keys( self::JUDGED ) );
		$updates = array();
		foreach ( array_keys( self::JUDGED ) as $column ) {
			$updates[] = $wpdb->prepare( '%i = VALUES(%i)', $column, $column );
		}
		$sql = $wpdb->prepare( 'INSERT INTO %i (', Lifecycle::table() )
			. implode( ', ', array_map( 'esc_sql', $columns ) )
			. ') VALUES ' . implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates );
		self::run( $sql );
	}

	/**
	 * Clicks of each period over staging rows; the current sum leaves out rows the current period lacks.
	 *
	 * @return array{current:int,previous:int,year:int}
	 */
	public static function staging_totals(): array {
		global $wpdb;
		$sql = $wpdb->prepare(
			'SELECT COALESCE(SUM(CASE WHEN cur_impr IS NOT NULL THEN cur_clicks END), 0) AS cur, COALESCE(SUM(prev_clicks), 0) AS prev, COALESCE(SUM(year_clicks), 0) AS yr FROM %i WHERE gen = 1',
			Lifecycle::table()
		);
		$row = self::rows( $sql )[0] ?? array();
		return array(
			'current'  => (int) ( $row['cur'] ?? 0 ),
			'previous' => (int) ( $row['prev'] ?? 0 ),
			'year'     => (int) ( $row['yr'] ?? 0 ),
		);
	}

	/**
	 * Rows per status over staging rows, plus live ignored rows the swap will copy, under `ignored`.
	 *
	 * @return array<string,int>
	 */
	public static function staging_counts(): array {
		global $wpdb;
		$table  = Lifecycle::table();
		$counts = array();
		foreach ( self::rows( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE gen = 1 GROUP BY status', $table ) ) as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		$carried = self::rows( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i l LEFT JOIN %i s ON s.url_hash = l.url_hash AND s.gen = 1 WHERE l.gen = 0 AND l.ignored = 1 AND s.id IS NULL', $table, $table ) );
		$extra   = (int) ( $carried[0]['n'] ?? 0 );
		if ( $extra ) {
			$counts['ignored'] = ( $counts['ignored'] ?? 0 ) + $extra;
		}
		return $counts;
	}

	/**
	 * Delete every staging row.
	 */
	public static function delete_staging(): int {
		global $wpdb;
		return max( 0, self::run( $wpdb->prepare( 'DELETE FROM %i WHERE gen = 1', Lifecycle::table() ) ) );
	}

	/**
	 * Make the staging rows the live list in one transaction, then store the report.
	 *
	 * @param array<string,mixed> $report The report (see SPEC F3 step 4).
	 * @return bool False when anything failed; nothing changed then.
	 */
	public static function swap( array $report ): bool {
		global $wpdb;
		$table      = Lifecycle::table();
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$statements = array(
			$wpdb->prepare(
				"INSERT INTO %i (gen, url_hash, url, object_type, object_id, status, ignored, lost, notified) SELECT 1, l.url_hash, l.url, l.object_type, l.object_id, 'ignored', 1, 0, 0 FROM %i l LEFT JOIN %i s ON s.url_hash = l.url_hash AND s.gen = 1 WHERE l.gen = 0 AND l.ignored = 1 AND s.id IS NULL",
				$table,
				$table,
				$table
			),
			$wpdb->prepare( 'DELETE FROM %i WHERE gen = 0', $table ),
			$wpdb->prepare( 'UPDATE %i SET gen = 0 WHERE gen = 1', $table ),
		);
		foreach ( $statements as $sql ) {
			if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->suppress_errors( $suppressed );
				return false;
			}
		}
		$committed = false !== $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppressed );
		if ( ! $committed ) {
			return false;
		}
		update_option( self::REPORT_OPTION, wp_json_encode( $report ), false );
		do_action( 'perfdecay_report_ready', $report );
		return true;
	}

	/**
	 * The stored report, or an empty array.
	 *
	 * @return array<string,mixed>
	 */
	public static function report(): array {
		$decoded = json_decode( (string) get_option( self::REPORT_OPTION, '' ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Run a write statement with errors suppressed; -1 on failure.
	 *
	 * @param string $sql A prepared statement.
	 */
	private static function run( string $sql ): int {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $suppressed );
		return false === $result ? -1 : (int) $result;
	}

	/**
	 * Run a read statement with errors suppressed.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( string $sql ): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $suppressed );
		return is_array( $rows ) ? $rows : array();
	}
}
