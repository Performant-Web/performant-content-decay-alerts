<?php
/**
 * Pages: staging rows, the swap and the report (SPEC §8 F3, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use WP_UnitTestCase;

/**
 * Covers the write side of Pages.
 */
class PagesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Transactions and SHOW TABLES need a real table, not a temporary one.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Pages::REPORT_OPTION );
		Lifecycle::install();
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

	private function row( string $url, float $clicks = 10, float $impr = 100, float $pos = 3 ): array {
		return array(
			'url'         => $url,
			'clicks'      => $clicks,
			'impressions' => $impr,
			'position'    => $pos,
		);
	}

	private function all( int $gen ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE gen = %d ORDER BY id', Lifecycle::table(), $gen ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function insert_live( string $url, int $ignored ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table(),
			array(
				'gen'        => 0,
				'url_hash'   => md5( $url ),
				'url'        => $url,
				'status'     => $ignored ? 'flagged' : 'ok',
				'ignored'    => $ignored,
				'cur_clicks' => 50,
			)
		);
	}

	public function test_stage_merges_periods_into_one_row_and_rounds() {
		$this->assertSame( 1, Pages::stage( 'current', array( $this->row( 'https://e.com/a', 61.0, 10, 7.456 ) ) ) );
		Pages::stage( 'previous', array( $this->row( 'https://e.com/a', 20.4, 30, 2 ) ) );
		$rows = $this->all( 1 );
		$this->assertCount( 1, $rows );
		$this->assertSame( '61', $rows[0]['cur_clicks'] );
		$this->assertSame( '7.46', $rows[0]['cur_pos'] );
		$this->assertSame( '20', $rows[0]['prev_clicks'] );
		$this->assertNull( $rows[0]['year_clicks'] );
		$this->assertSame( md5( 'https://e.com/a' ), $rows[0]['url_hash'] );
	}

	public function test_stage_keeps_percent_signs_in_urls() {
		Pages::stage( 'current', array( $this->row( 'https://e.com/a%20b?x=%s' ) ) );
		$this->assertSame( 'https://e.com/a%20b?x=%s', $this->all( 1 )[0]['url'] );
	}

	public function test_stage_limits_rows_and_uses_one_query() {
		global $wpdb;
		$rows = array();
		for ( $i = 0; $i < 500; $i++ ) {
			$rows[] = $this->row( "https://e.com/$i" );
		}
		$before = $wpdb->num_queries;
		$this->assertSame( 500, Pages::stage( 'current', $rows ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );

		$rows[] = $this->row( 'https://e.com/x' );
		$this->expectException( \InvalidArgumentException::class );
		Pages::stage( 'current', $rows );
	}

	public function test_staging_totals_skip_rows_missing_from_current() {
		Pages::stage( 'current', array( $this->row( 'https://e.com/a', 10 ) ) );
		Pages::stage( 'previous', array( $this->row( 'https://e.com/a', 5 ), $this->row( 'https://e.com/b', 7 ) ) );
		$batch = Pages::staging_batch( 0 );
		$this->assertCount( 2, $batch );
		global $wpdb;
		$wpdb->update( Lifecycle::table(), array( 'cur_clicks' => 99 ), array( 'url_hash' => md5( 'https://e.com/b' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame(
			array(
				'current'  => 10,
				'previous' => 12,
				'year'     => 0,
			),
			Pages::staging_totals()
		);
		$this->assertCount( 1, Pages::staging_batch( (int) $batch[0]['id'] ) );
	}

	public function test_save_judged_writes_by_id() {
		Pages::stage( 'current', array( $this->row( 'https://e.com/a' ) ) );
		$row           = Pages::staging_batch( 0 )[0];
		$row['status'] = 'flagged';
		$row['lost']   = 12;
		$row['hint']   = null;
		Pages::save_judged( array( $row ) );
		$saved = $this->all( 1 );
		$this->assertCount( 1, $saved );
		$this->assertSame( 'flagged', $saved[0]['status'] );
		$this->assertSame( '12', $saved[0]['lost'] );
		$this->assertSame( '10', $saved[0]['cur_clicks'] );
	}

	public function test_swap_replaces_live_rows_in_three_statements() {
		global $wpdb;
		$this->insert_live( 'https://e.com/a', 1 );
		$this->insert_live( 'https://e.com/b', 0 );
		Pages::stage( 'current', array( $this->row( 'https://e.com/b', 5 ), $this->row( 'https://e.com/c', 6 ) ) );
		$fired = 0;
		add_action(
			'perfdecay_report_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		if ( defined( 'SAVEQUERIES' ) && ! SAVEQUERIES ) {
			$this->markTestSkipped( 'SAVEQUERIES is off in this run' );
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		$wpdb->queries = array();
		$this->assertTrue( Pages::swap( array( 'source' => 'google' ) ) );

		$live = $this->all( 0 );
		$this->assertSame( array(), $this->all( 1 ) );
		$live = array_column( $live, null, 'url' );
		$this->assertEqualsCanonicalizing( array( 'https://e.com/a', 'https://e.com/b', 'https://e.com/c' ), array_keys( $live ) );
		$this->assertSame( 'ignored', $live['https://e.com/a']['status'] );
		$this->assertNull( $live['https://e.com/a']['cur_clicks'] );
		$this->assertSame( '5', $live['https://e.com/b']['cur_clicks'] );
		$this->assertSame( 'google', Pages::report()['source'] );
		$this->assertCount( 1, Pages::report()['history'] );
		$this->assertSame( 1, $fired );

		$sql   = array_map( static fn( $q ) => $q[0], $wpdb->queries );
		$start = array_search( 'START TRANSACTION', $sql, true );
		$end   = array_search( 'COMMIT', $sql, true );
		$this->assertNotFalse( $start );
		$this->assertNotFalse( $end );
		$this->assertSame( 3, $end - $start - 1 );
	}

	public function test_save_judged_keeps_percent_signs_in_urls_through_swap() {
		$url = 'https://e.com/a%20b?discount=100%&q=%s';
		Pages::stage( 'current', array( $this->row( $url, 10 ) ) );
		$row           = Pages::staging_batch( 0 )[0];
		$row['status'] = 'ok';
		$row['lost']   = 0;
		Pages::save_judged( array( $row ) );
		$this->assertSame( $url, $this->all( 1 )[0]['url'] );

		$this->assertTrue( Pages::swap( array() ) );
		$live = $this->all( 0 );
		$this->assertCount( 1, $live );
		$this->assertSame( $url, $live[0]['url'] );
		$this->assertSame( md5( $url ), $live[0]['url_hash'] );
	}

	public function test_commit_failure_rolls_back_and_changes_nothing() {
		$this->insert_live( 'https://e.com/a', 0 );
		Pages::stage( 'current', array( $this->row( 'https://e.com/c' ) ) );
		update_option( Pages::REPORT_OPTION, '{"old":1}', false );
		$fired = 0;
		add_action(
			'perfdecay_report_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$break  = static fn( $q ) => 'COMMIT' === $q ? 'COMMIT ROLLBACK_TEST_BROKEN' : $q;
		add_filter( 'query', $break );
		$result = Pages::swap( array( 'source' => 'google' ) );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
		$this->assertSame( array( 'https://e.com/a' ), array_column( $this->all( 0 ), 'url' ) );
		$this->assertCount( 1, $this->all( 1 ) );
		$this->assertSame( array( 'old' => 1 ), Pages::report() );
		$this->assertSame( 0, $fired );
	}

	public function test_failed_swap_changes_nothing() {
		$this->insert_live( 'https://e.com/a', 0 );
		Pages::stage( 'current', array( $this->row( 'https://e.com/c' ) ) );
		update_option( Pages::REPORT_OPTION, '{"old":1}', false );
		$fired = 0;
		add_action(
			'perfdecay_report_ready',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$break  = static fn( $q ) => 0 === strpos( $q, 'UPDATE' ) ? 'UPDATE nonexistent_table SET x = 1' : $q;
		add_filter( 'query', $break );
		$result = Pages::swap( array( 'source' => 'google' ) );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
		$this->assertSame( array( 'https://e.com/a' ), array_column( $this->all( 0 ), 'url' ) );
		$this->assertCount( 1, $this->all( 1 ) );
		$this->assertSame( array( 'old' => 1 ), Pages::report() );
		$this->assertSame( 0, $fired );
	}

	public function test_counts_include_carried_ignored_rows_and_delete_leaves_live() {
		$this->insert_live( 'https://e.com/a', 1 );
		$this->insert_live( 'https://e.com/b', 0 );
		Pages::stage( 'current', array( $this->row( 'https://e.com/c' ) ) );
		$this->assertSame(
			array(
				''        => 1,
				'ignored' => 1,
			),
			Pages::staging_counts()
		);
		$this->assertSame( 1, Pages::delete_staging() );
		$this->assertCount( 2, $this->all( 0 ) );
	}

	public function test_missing_table_gives_empty_values_and_logs_nothing() {
		$this->drop();
		$this->assertSame( 0, Pages::stage( 'current', array( $this->row( 'https://e.com/a' ) ) ) );
		$this->assertSame( array(), Pages::staging_batch( 0 ) );
		$this->assertSame( array(), Pages::live_by_hashes( array( md5( 'x' ) ) ) );
		Pages::save_judged(
			array(
				array(
					'id'       => 1,
					'url'      => 'x',
					'url_hash' => md5( 'x' ),
				),
			)
		);
		$this->assertSame( 0, Pages::staging_totals()['current'] );
		$this->assertSame( array(), Pages::staging_counts() );
		$this->assertSame( 0, Pages::delete_staging() );
		$this->assertFalse( Pages::swap( array() ) );
		$this->assertSame( array(), Pages::report() );
	}

	public function test_live_by_hashes_keys_rows_by_hash() {
		$this->insert_live( 'https://e.com/a', 0 );
		$found = Pages::live_by_hashes( array( md5( 'https://e.com/a' ), md5( 'nope' ) ) );
		$this->assertSame( array( md5( 'https://e.com/a' ) ), array_keys( $found ) );
	}

	public function test_swap_writes_the_report_once_with_its_history() {
		$writes = 0;
		add_filter(
			'pre_update_option_' . Pages::REPORT_OPTION,
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$seen = null;
		add_action(
			'perfdecay_report_ready',
			static function ( $report ) use ( &$seen ) {
				$seen = $report;
			}
		);
		$this->assertTrue( Pages::swap( array( 'source' => 'google' ) ) );
		$this->assertSame( 1, $writes );
		$this->assertArrayHasKey( 'history', $seen );
		$this->assertCount( 1, $seen['history'] );
	}
}
