<?php
/**
 * Finalizer: the judging batch and the report's facts (SPEC §8 F3 steps 3 and 4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Finalizer;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use WP_UnitTestCase;

/**
 * Stages the lab's sets straight into the pages table and judges them.
 */
class FinalizerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Pages::REPORT_OPTION );
		Lifecycle::install();
		$this->set_permalink_structure( '/%postname%/' );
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

	private function set( string $name ): array {
		return require dirname( __DIR__ ) . '/fixtures/decay-lab/sets/' . $name . '.php';
	}

	private function ctx( string $day = '2026-12-19', array $over = array() ): array {
		return array_merge(
			array(
				'after_id'   => 0,
				'day'        => $day,
				'periods'    => array( 'current', 'previous', 'year' ),
				'cut'        => array(
					'current'  => false,
					'previous' => false,
					'year'     => false,
				),
				'cut_clicks' => array(),
				'rules'      => array(
					'min_clicks' => 10,
					'min_drop'   => 20,
					'noise'      => 3,
				),
				'has_year'   => false,
				'done'       => false,
			),
			$over
		);
	}

	private function stage( array $set ): void {
		Pages::delete_staging();
		foreach ( array( 'current', 'previous', 'year' ) as $period ) {
			$rows = array();
			foreach ( $set['pages'] as $path => $periods ) {
				if ( $periods[ $period ] ) {
					$rows[] = array(
						'url'         => home_url( $path ),
						'clicks'      => $periods[ $period ][0],
						'impressions' => $periods[ $period ][1],
						'position'    => $periods[ $period ][2],
					);
				}
			}
			foreach ( array_chunk( $rows, 500 ) as $chunk ) {
				Pages::stage( $period, $chunk );
			}
		}
	}

	/**
	 * Judge everything staged and swap.
	 *
	 * @param array  $set   A lab set.
	 * @param string $day   The job's day.
	 * @param array  $over  Context overrides.
	 * @param array  $facts The job's facts.
	 * @return array The report.
	 */
	private function judge_all( array $set, string $day = '2026-12-19', array $over = array(), array $facts = array() ): array {
		$this->stage( $set );
		$ctx = $this->ctx( $day, $over );
		while ( ! $ctx['done'] ) {
			$ctx = Finalizer::judge_batch( $ctx );
		}
		$report = Finalizer::report( $ctx, $facts );
		$this->assertTrue( Pages::swap( $report ) );
		return $report;
	}

	private function live(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 0', Lifecycle::table() ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out[ wp_parse_url( $row['url'], PHP_URL_PATH ) ] = $row;
		}
		return $out;
	}

	public function test_basic_set_gives_the_table_of_the_spec() {
		$set    = $this->set( 'basic' );
		$report = $this->judge_all( $set );
		$live   = $this->live();
		$this->assertCount( 8, $live );
		foreach ( $set['expected'] as $path => $want ) {
			$this->assertSame( $want['status'], $live[ $path ]['status'], $path );
			$this->assertSame( $want['lost'], (int) $live[ $path ]['lost'], $path );
			$this->assertSame( $want['hint'], $live[ $path ]['hint'], $path );
		}
		$this->assertSame( '0', $live['/gone/']['cur_clicks'] );
		foreach ( array( '/guide-a/', '/guide-b/', '/new-post/', '/gone/' ) as $path ) {
			$this->assertSame( '2026-12-19', $live[ $path ]['flagged_since'], $path );
		}
		$this->assertNull( $live['/steady/']['flagged_since'] );
		$this->assertSame(
			array(
				'current'  => 788,
				'previous' => 779,
				'year'     => 548,
			),
			$report['totals']
		);
		$this->assertSame( 'none', $report['site_down'] );
		$this->assertTrue( $report['has_year'] );
		$this->assertSame( 2, $report['counts']['declining'] );
		$this->assertSame( 1, $report['counts']['slow'] );
		$this->assertSame( 1, $report['counts']['recent'] );
		$this->assertSame( 1, $report['counts']['dip'] );
		$this->assertSame( 1, $report['counts']['low'] );
		$this->assertSame( 2, $report['counts']['steady'] );
		$this->assertSame( '2026-12-19', $report['day'] );
	}

	public function test_posts_match_and_a_trashed_post_becomes_other() {
		$a = self::factory()->post->create(
			array(
				'post_name'   => 'guide-a',
				'post_status' => 'publish',
			)
		);
		self::factory()->post->create(
			array(
				'post_name'   => 'steady',
				'post_status' => 'publish',
			)
		);
		$set = $this->set( 'basic' );
		$this->judge_all( $set );
		$live = $this->live();
		$this->assertSame( 'post', $live['/guide-a/']['object_type'] );
		$this->assertSame( (string) $a, $live['/guide-a/']['object_id'] );
		$this->assertSame( 'post', $live['/steady/']['object_type'] );
		$this->assertSame( 'other', $live['/guide-b/']['object_type'] );

		wp_trash_post( $a );
		$this->judge_all( $set );
		$this->assertSame( 'other', $this->live()['/guide-a/']['object_type'] );
	}

	public function test_second_run_keeps_flagged_since_and_notified() {
		$this->judge_all( $this->set( 'basic' ) );
		global $wpdb;
		$wpdb->update( Lifecycle::table(), array( 'notified' => 1 ), array( 'url_hash' => md5( home_url( '/guide-a/' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->judge_all( $this->set( 'basic-2' ), '2026-12-26' );
		$live = $this->live();
		foreach ( array( '/guide-a/', '/guide-b/', '/new-post/', '/gone/' ) as $path ) {
			$this->assertSame( '2026-12-19', $live[ $path ]['flagged_since'], $path );
		}
		$this->assertSame( '1', $live['/guide-a/']['notified'] );
		$this->assertSame( 'declining', $live['/steady/']['status'] );
		$this->assertSame( 40, (int) $live['/steady/']['lost'] );
		$this->assertSame( '2026-12-26', $live['/steady/']['flagged_since'] );

		$this->judge_all( $this->set( 'basic' ), '2027-01-02' );
		$live = $this->live();
		$this->assertNull( $live['/steady/']['flagged_since'] );
		$this->assertSame( '0', $live['/steady/']['notified'] );
	}

	public function test_ignored_stays_ignored_and_outlasts_a_missing_page() {
		$set = $this->set( 'basic' );
		$this->judge_all( $set );
		global $wpdb;
		$wpdb->update( Lifecycle::table(), array( 'ignored' => 1 ), array( 'url_hash' => md5( home_url( '/guide-a/' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$report = $this->judge_all( $set, '2026-12-26' );
		$row    = $this->live()['/guide-a/'];
		$this->assertSame( 'ignored', $row['status'] );
		$this->assertNull( $row['flagged_since'] );
		$this->assertSame( '0', $row['lost'] );
		$this->assertSame( 1, $report['counts']['ignored'] );

		unset( $set['pages']['/guide-a/'] );
		$this->judge_all( $set, '2027-01-02' );
		$this->assertSame( 'ignored', $this->live()['/guide-a/']['status'] );
	}

	public function test_site_wide_and_no_year_rows() {
		$report = $this->judge_all( $this->set( 'site-wide' ) );
		$this->assertSame( 'previous', $report['site_down'] );
		$this->assertSame( 392, $report['totals']['current'] );
		$this->assertSame( 779, $report['totals']['previous'] );

		$set = $this->set( 'basic' );
		foreach ( $set['pages'] as $path => $periods ) {
			$set['pages'][ $path ]['year'] = null;
		}
		$report = $this->judge_all( $set, '2026-12-26', array( 'periods' => array( 'current', 'previous' ) ) );
		$this->assertFalse( $report['has_year'] );
		$this->assertNull( $report['totals']['year'] );
		$this->assertArrayNotHasKey( 'declining', $report['counts'] );
		$this->assertArrayNotHasKey( 'slow', $report['counts'] );
	}

	public function test_page_missing_from_a_cut_current_period_gets_the_stand_in() {
		$report = $this->judge_all(
			$this->set( 'basic' ),
			'2026-12-19',
			array(
				'cut'        => array(
					'current'  => true,
					'previous' => false,
					'year'     => false,
				),
				'cut_clicks' => array( 'current' => 30 ),
			)
		);
		$gone   = $this->live()['/gone/'];
		$this->assertSame( '30', $gone['cur_clicks'] );
		$this->assertNull( $gone['cur_impr'] );
		$this->assertSame( 'slow', $gone['status'] );
		$this->assertNull( $gone['hint'] );
		$this->assertSame( 788, $report['totals']['current'] );
	}

	public function test_large_set_takes_three_batches_with_one_write_each() {
		$this->stage( $this->set( 'large' ) );
		$writes = 0;
		$count  = static function ( $sql ) use ( &$writes ) {
			if ( 0 === strpos( ltrim( $sql ), 'INSERT' ) ) {
				++$writes;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$ctx     = $this->ctx();
		$batches = 0;
		while ( ! $ctx['done'] ) {
			$before = $writes;
			$ctx    = Finalizer::judge_batch( $ctx );
			++$batches;
			$this->assertSame( 1, $writes - $before );
		}
		remove_filter( 'query', $count );
		$this->assertSame( 3, $batches );
		global $wpdb;
		$this->assertSame( 1200, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE gen = 1 AND status = 'steady'", Lifecycle::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_no_rows_is_done_with_an_empty_report() {
		$ctx = Finalizer::judge_batch( $this->ctx() );
		$this->assertTrue( $ctx['done'] );
		$report = Finalizer::report( $ctx, array( 'source' => 'google' ) );
		$this->assertSame( 0, $report['totals']['current'] );
		$this->assertSame( array(), $report['counts'] );
		$this->assertFalse( $report['has_year'] );
	}

	public function test_time_cap_stops_without_ending() {
		$pages = array();
		for ( $i = 1; $i <= 300; $i++ ) {
			$row = array( 10, 100, 4.25 );

			$pages[ sprintf( '/q/%03d/', $i ) ] = array(
				'current'  => $row,
				'previous' => $row,
				'year'     => $row,
			);
		}
		$this->stage( array( 'pages' => $pages ) );
		$first = Pages::staging_batch( 0, 1 )[0]['id'];

		$ctx = Finalizer::judge_batch( array_merge( $this->ctx(), array( 'seconds' => 0 ) ) );
		$this->assertFalse( $ctx['done'] );
		$this->assertSame( (int) $first, (int) $ctx['after_id'] );

		while ( ! $ctx['done'] ) {
			$ctx = Finalizer::judge_batch( array_merge( $ctx, array( 'seconds' => 0 ) ) );
		}
		global $wpdb;
		$this->assertSame( 300, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE gen = 1 AND status <> ''", Lifecycle::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
