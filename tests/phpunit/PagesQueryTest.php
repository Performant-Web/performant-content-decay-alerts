<?php
/**
 * Pages: the list queries, live counts, Ignore and Stop ignoring (SPEC §8 F4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';

/**
 * Runs on the seeded `basic` report.
 */
class PagesQueryTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::install();
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
	}

	public function tear_down() {
		$this->drop();
		delete_option( Pages::REPORT_OPTION );
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function paths( array $result ): array {
		return array_map( static fn( $r ) => wp_parse_url( $r['url'], PHP_URL_PATH ), $result['rows'] );
	}

	private function id( string $path ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url = %s', Lifecycle::table(), home_url( $path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function row( string $path ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url = %s', Lifecycle::table(), home_url( $path ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_flagged_order_and_total(): void {
		$result = Pages::flagged();
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), $this->paths( $result ) );
		$this->assertSame( 4, $result['total'] );
	}

	public function test_ties_by_impressions_then_id(): void {
		global $wpdb;
		$table = Lifecycle::table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lost = 59 WHERE url = %s', $table, home_url( '/guide-b/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET cur_impr = NULL WHERE url = %s', $table, home_url( '/guide-a/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// guide-b (2450 impressions) beats guide-a (null, last).
		$this->assertSame( array( '/gone/', '/guide-b/', '/guide-a/', '/new-post/' ), $this->paths( Pages::flagged() ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET cur_impr = 2450 WHERE url = %s', $table, home_url( '/guide-a/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Equal lost and impressions: the lower id (guide-a was seeded first).
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), $this->paths( Pages::flagged() ) );
	}

	public function test_all_filters_search_and_sort(): void {
		$this->assertSame( array( '/tiny/' ), $this->paths( Pages::all( array( 'status' => 'low' ) ) ) );
		$this->assertSame( 4, Pages::all( array( 'status' => 'flagged' ) )['total'] );
		$this->assertSame( 8, Pages::all( array() )['total'] );
		$this->assertEqualsCanonicalizing( array( '/guide-a/', '/guide-b/' ), $this->paths( Pages::all( array( 'search' => 'guide' ) ) ) );
		$this->assertSame( array(), Pages::all( array( 'search' => '100%_' ) )['rows'] );
		$by_clicks = Pages::all(
			array(
				'orderby' => 'cur_clicks',
				'order'   => 'desc',
			)
		);
		$this->assertSame( '/growing/', $this->paths( $by_clicks )[0] );
		$fallback = Pages::all( array( 'orderby' => 'bogus' ) );
		$this->assertSame( $this->paths( Pages::all( array() ) ), $this->paths( $fallback ) );
		$this->assertSame( '/gone/', $this->paths( $fallback )[0] );
	}

	public function test_count_by_status_in_one_query(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$counts = Pages::count_by_status();
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( 2, $counts['declining'] );
		$this->assertSame( 1, $counts['slow'] );
		$this->assertSame( 1, $counts['recent'] );
		$this->assertSame( 1, $counts['dip'] );
		$this->assertSame( 1, $counts['low'] );
		$this->assertSame( 2, $counts['steady'] );
		$this->assertSame( 0, $counts['ignored'] );
	}

	public function test_ignore_and_stop_ignoring_without_a_request(): void {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);
		$id = $this->id( '/gone/' );
		$this->assertTrue( Pages::set_ignored( array( $id ), true, '2026-12-25' ) );
		$row = $this->row( '/gone/' );
		$this->assertSame( 'ignored', $row['status'] );
		$this->assertSame( '0', $row['lost'] );
		$this->assertNull( $row['hint'] );
		$this->assertSame( '2026-12-19', $row['flagged_since'] );
		$this->assertCount( 3, Pages::flagged()['rows'] );

		$this->assertTrue( Pages::set_ignored( array( $id ), false, '2026-12-25' ) );
		$row = $this->row( '/gone/' );
		$this->assertSame( 'declining', $row['status'] );
		$this->assertSame( '60', $row['lost'] );
		$this->assertSame( 'shown-less', $row['hint'] );
		$this->assertSame( '2026-12-19', $row['flagged_since'] );
		$this->assertSame( 0, $requests );
	}

	public function test_stop_ignoring_sets_flagged_since_when_empty(): void {
		$id = $this->id( '/guide-b/' );
		Pages::set_ignored( array( $id ), true, '2026-12-25' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET flagged_since = NULL WHERE id = %d', Lifecycle::table(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Pages::set_ignored( array( $id ), false, '2026-12-25' );
		$this->assertSame( '2026-12-25', $this->row( '/guide-b/' )['flagged_since'] );
	}

	public function test_ignore_cap_and_unknown_id(): void {
		add_filter( 'perfdecay_max_ignored', static fn() => 2 );
		$this->assertTrue( Pages::set_ignored( array( $this->id( '/gone/' ), $this->id( '/guide-a/' ) ), true, '2026-12-25' ) );
		$error = Pages::set_ignored( array( $this->id( '/guide-b/' ) ), true, '2026-12-25' );
		$this->assertWPError( $error );
		$this->assertSame( 'perfdecay_ignore_cap', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 'slow', $this->row( '/guide-b/' )['status'] );

		remove_all_filters( 'perfdecay_max_ignored' );
		add_filter( 'perfdecay_max_ignored', static fn() => 5000 );
		$this->assertSame( 1000, Pages::max_ignored() );

		$error = Pages::set_ignored( array( $this->id( '/guide-b/' ), 999999 ), true, '2026-12-25' );
		$this->assertSame( 'perfdecay_unknown_id', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( 'slow', $this->row( '/guide-b/' )['status'] );
	}

	public function test_to_notify_orders_ties_by_impressions_then_id(): void {
		global $wpdb;
		$table = Lifecycle::table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lost = 58 WHERE url = %s', $table, home_url( '/guide-a/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// guide-a and guide-b tie on lost; guide-b has more impressions (2450 against 1500), so it comes first.
		$this->assertSame( array( '/gone/', '/guide-b/', '/guide-a/', '/new-post/' ), $this->paths( array( 'rows' => Pages::to_notify() ) ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET cur_impr = 2450 WHERE url = %s', $table, home_url( '/guide-a/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Equal lost and equal impressions: the lower id (guide-a was seeded first) comes first.
		$this->assertSame( array( '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ), $this->paths( array( 'rows' => Pages::to_notify() ) ) );
	}

	public function test_to_notify_leaves_out_notified_ignored_and_dip_rows(): void {
		global $wpdb;
		$table = Lifecycle::table();
		// The dip row has the most lost of all, so only its status keeps it out.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lost = 99 WHERE url = %s', $table, home_url( '/seasonal/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified = 1 WHERE url = %s', $table, home_url( '/guide-b/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( Pages::set_ignored( array( $this->id( '/gone/' ) ), true, '2026-12-25' ) );
		$this->assertSame( array( '/guide-a/', '/new-post/' ), $this->paths( array( 'rows' => Pages::to_notify() ) ) );
	}

	public function test_paging_runs_two_queries(): void {
		global $wpdb;
		perfdecay_test_empty_table();
		perfdecay_test_seed_rows( 120 );
		$before = $wpdb->num_queries;
		$result = Pages::all( array( 'paged' => 3 ) );
		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertCount( 20, $result['rows'] );
		$this->assertSame( 120, $result['total'] );
	}

	public function test_chunk_matches_all_in_order_with_one_query(): void {
		global $wpdb;
		foreach ( array( 'lost', 'cur_clicks' ) as $orderby ) {
			foreach ( array( 'asc', 'desc' ) as $order ) {
				$args   = array(
					'orderby'  => $orderby,
					'order'    => $order,
					'per_page' => 100,
				);
				$before = $wpdb->num_queries;
				$chunk  = Pages::chunk( $args, 0, 100 );
				$this->assertSame( 1, $wpdb->num_queries - $before );
				$this->assertSame( array_column( Pages::all( $args )['rows'], 'id' ), array_column( $chunk, 'id' ) );
			}
		}
	}
}
