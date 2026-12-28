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

	private const IGNORE_CAP = 1000;

	private const ROW_CAP = 10000;

	public const STATUSES = array( 'ignored', 'low', 'declining', 'dip', 'recent', 'slow', 'steady' );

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
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}
		$report['history'] = History::with( History::entry( $report ), (array) ( self::report()['history'] ?? array() ) );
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
	 * Flagged live rows, biggest loss first; ties by more current impressions (nulls last), then the lower id.
	 *
	 * @param int $paged    Page number, from 1.
	 * @param int $per_page Rows a page.
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function flagged( int $paged = 1, int $per_page = 50 ): array {
		return self::all(
			array(
				'status'   => 'flagged',
				'paged'    => $paged,
				'per_page' => $per_page,
			)
		);
	}

	/**
	 * Live rows, filtered and sorted.
	 *
	 * @param array<string,mixed> $args status ('' every row, 'flagged' or one stored status), search (part of the URL), orderby (lost|cur_clicks), order (desc|asc), paged, per_page.
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function all( array $args ): array {
		global $wpdb;
		$per_page = max( 1, (int) ( $args['per_page'] ?? 50 ) );
		$offset   = ( max( 1, (int) ( $args['paged'] ?? 1 ) ) - 1 ) * $per_page;
		$where    = self::where( $args );
		$rows     = self::chunk( $args, $offset, $per_page );
		$n        = self::rows( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i WHERE ', Lifecycle::table() ) . $where );
		return array(
			'rows'  => $rows,
			'total' => (int) ( $n[0]['n'] ?? 0 ),
		);
	}

	/**
	 * A slice of the rows all() would list, in the same order, with no count query (the CSV download reads these).
	 *
	 * @param array<string,mixed> $args   As all(): status, search, orderby, order.
	 * @param int                 $offset Rows to skip.
	 * @param int                 $limit  Rows to read.
	 * @return array<int,array<string,mixed>>
	 */
	public static function chunk( array $args, int $offset, int $limit ): array {
		global $wpdb;
		$orderby = 'cur_clicks' === ( $args['orderby'] ?? '' ) ? 'cur_clicks' : 'lost';
		$order   = 'asc' === ( $args['order'] ?? '' ) ? 'ASC' : 'DESC';
		$ties    = 'lost' === $orderby ? 'cur_impr IS NULL ASC, cur_impr DESC, id ASC' : 'id ASC';
		$sql     = $wpdb->prepare( 'SELECT * FROM %i WHERE ', Lifecycle::table() ) . self::where( $args )
			. ' ORDER BY ' . $orderby . ' ' . $order . ', ' . $ties
			. $wpdb->prepare( ' LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) );
		return self::rows( $sql );
	}

	/**
	 * Whether any live row exists.
	 */
	public static function has_live_rows(): bool {
		global $wpdb;
		return array() !== self::rows( $wpdb->prepare( 'SELECT 1 FROM %i WHERE gen = 0 LIMIT 1', Lifecycle::table() ) );
	}

	/**
	 * The WHERE clause (already prepared) for a list's status and search.
	 *
	 * @param array<string,mixed> $args status and search.
	 */
	private static function where( array $args ): string {
		global $wpdb;
		$status = (string) ( $args['status'] ?? '' );
		$search = (string) ( $args['search'] ?? '' );
		$where  = 'gen = 0';
		if ( 'flagged' === $status ) {
			$where .= ' AND status IN (' . implode( ', ', array_fill( 0, count( Rule::FLAGGED ), '%s' ) ) . ')';
			$where  = $wpdb->prepare( $where, Rule::FLAGGED ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} elseif ( in_array( $status, self::STATUSES, true ) ) {
			$where .= $wpdb->prepare( ' AND status = %s', $status );
		}
		if ( '' !== $search ) {
			$where .= $wpdb->prepare( ' AND url LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}
		return $where;
	}

	/**
	 * Flagged live rows not yet in an email, in the order of the Losing clicks tab.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function to_notify(): array {
		global $wpdb;
		$marks = implode( ', ', array_fill( 0, count( Rule::FLAGGED ), '%s' ) );
		$where = $wpdb->prepare( "gen = 0 AND notified = 0 AND status IN ($marks)", Rule::FLAGGED ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return self::rows(
			$wpdb->prepare( 'SELECT * FROM %i WHERE ', Lifecycle::table() ) . $where
			. ' ORDER BY lost DESC, cur_impr IS NULL ASC, cur_impr DESC, id ASC'
		);
	}

	/**
	 * Mark rows as emailed, one statement.
	 *
	 * @param array<int,int|string> $ids Row ids.
	 */
	public static function mark_notified( array $ids ): void {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return;
		}
		$marks = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		self::run( $wpdb->prepare( "UPDATE %i SET notified = 1 WHERE id IN ($marks)", array_merge( array( Lifecycle::table() ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Live rows per status, every status present.
	 *
	 * @return array<string,int>
	 */
	public static function count_by_status(): array {
		global $wpdb;
		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( self::rows( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE gen = 0 GROUP BY status', Lifecycle::table() ) ) as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * The most pages that may be ignored: the filter's whole number from 1 to 1,000, else 1,000.
	 */
	public static function max_ignored(): int {
		$value = apply_filters( 'perfdecay_max_ignored', self::IGNORE_CAP );
		if ( is_numeric( $value ) && floor( (float) $value ) === (float) $value && $value >= 1 && $value <= self::IGNORE_CAP ) {
			return (int) $value;
		}
		return self::IGNORE_CAP;
	}

	/**
	 * The most rows read from Google for a period: the filter's whole number from 500 to 10,000, else 10,000.
	 */
	public static function max_rows(): int {
		$value = apply_filters( 'perfdecay_max_rows', self::ROW_CAP );
		if ( is_numeric( $value ) && floor( (float) $value ) === (float) $value && $value >= 500 && $value <= self::ROW_CAP ) {
			return (int) $value;
		}
		return self::ROW_CAP;
	}

	/**
	 * Ignore or stop ignoring live rows. Nothing changes when an id is unknown or the cap would be passed.
	 *
	 * @param array<int,int|string> $ids     Ids of live rows.
	 * @param bool                  $ignored True to ignore, false to stop ignoring.
	 * @param string                $today   The site's date, Y-m-d.
	 * @return true|\WP_Error
	 */
	public static function set_ignored( array $ids, bool $ignored, string $today ) {
		global $wpdb;
		$ids   = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$table = Lifecycle::table();
		$found = array();
		if ( $ids ) {
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 0 AND id IN (', $table )
				. implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			foreach ( self::rows( $wpdb->prepare( $sql, $ids ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$found[ (int) $row['id'] ] = $row;
			}
		}
		if ( ! $ids || count( $found ) !== count( $ids ) ) {
			return new \WP_Error( 'perfdecay_unknown_id', 'One of these pages is not in the list any more.', array( 'status' => 400 ) );
		}
		if ( $ignored ) {
			return self::ignore_rows( $found );
		}
		$rule = self::report_rule();
		foreach ( $found as $row ) {
			if ( (int) $row['ignored'] ) {
				self::unignore_row( $row, $rule, $today );
			}
		}
		return true;
	}

	/**
	 * Ignore the rows not ignored yet, within the cap.
	 *
	 * @param array<int,array<string,mixed>> $found Live rows by id.
	 * @return true|\WP_Error
	 */
	private static function ignore_rows( array $found ) {
		global $wpdb;
		$new = array_keys( array_filter( $found, static fn( $row ) => ! (int) $row['ignored'] ) );
		if ( ! $new ) {
			return true;
		}
		$have = self::rows( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i WHERE gen = 0 AND ignored = 1', Lifecycle::table() ) );
		$cap  = self::max_ignored();
		if ( (int) ( $have[0]['n'] ?? 0 ) + count( $new ) > $cap ) {
			return new \WP_Error(
				'perfdecay_ignore_cap',
				sprintf(
					/* translators: %s: the most pages that can be ignored, such as 1,000. */
					__( 'You can ignore at most %s pages. Stop ignoring some first.', 'performant-content-decay-alerts' ),
					number_format_i18n( $cap )
				),
				array( 'status' => 409 )
			);
		}
		$sql = $wpdb->prepare( "UPDATE %i SET ignored = 1, status = 'ignored', lost = 0, hint = NULL WHERE gen = 0 AND id IN (", Lifecycle::table() )
			. implode( ', ', array_fill( 0, count( $new ), '%d' ) ) . ')';
		self::run( $wpdb->prepare( $sql, $new ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return true;
	}

	/**
	 * Judge one row again from its stored numbers.
	 *
	 * @param array<string,mixed> $row   The live row.
	 * @param Rule                $rule  The report's rule.
	 * @param string              $today The site's date.
	 */
	private static function unignore_row( array $row, Rule $rule, string $today ): void {
		global $wpdb;
		$cur    = (int) $row['cur_clicks'];
		$prev   = (int) $row['prev_clicks'];
		$year   = (int) $row['year_clicks'];
		$status = $rule->status( $cur, $prev, $year );
		$ref    = 'year' === Rule::reference( $status ) ? $row['year_impr'] : $row['prev_impr'];
		$hint   = $rule->hint( $status, (int) $ref, null === $row['cur_impr'] ? null : (int) $row['cur_impr'] );
		$since  = $row['flagged_since'];
		if ( Rule::is_flagged( $status ) && empty( $since ) ) {
			$since = $today;
		}
		$sql = $wpdb->prepare( 'UPDATE %i SET ignored = 0, status = %s, lost = %d, hint = ', Lifecycle::table(), $status, Rule::lost( $status, $cur, $prev, $year ) )
			. ( null === $hint ? 'NULL' : $wpdb->prepare( '%s', $hint ) )
			. ', flagged_since = ' . ( empty( $since ) ? 'NULL' : $wpdb->prepare( '%s', $since ) )
			. $wpdb->prepare( ' WHERE id = %d', (int) $row['id'] );
		self::run( $sql );
	}

	/**
	 * The rule the stored report was judged with, or the filters' when there is no report.
	 */
	private static function report_rule(): Rule {
		$n = (array) ( self::report()['rules'] ?? array() );
		return isset( $n['min_clicks'], $n['min_drop'], $n['noise'] )
			? Rule::from_numbers( $n['min_clicks'], $n['min_drop'], $n['noise'] )
			: Rule::from_filters();
	}

	/**
	 * Run a write statement with errors suppressed; -1 on failure.
	 *
	 * @param string $sql A prepared statement.
	 */
	private static function run( string $sql ): int {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller passes a statement built with $wpdb->prepare().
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
		$rows       = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every caller passes a statement built with $wpdb->prepare().
		$wpdb->suppress_errors( $suppressed );
		return is_array( $rows ) ? $rows : array();
	}
}
