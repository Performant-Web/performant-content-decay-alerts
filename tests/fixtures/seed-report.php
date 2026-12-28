<?php
/**
 * Seeds a decay lab set straight into the pages table, for the screen's and the status tests (dev only).
 *
 * PHPUnit: perfdecay_test_seed_report( 'basic', [ 'day' => '2026-12-19' ] ). WP-CLI: wp eval-file <path> basic | clear.
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Periods;
use Performant\ContentDecayAlerts\Rule;

/**
 * Empty the pages table.
 */
function perfdecay_test_empty_table(): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Seed a set: its posts, its rows with the expected status, lost and hint, and the report.
 *
 * @param string              $set  A set name in tests/fixtures/decay-lab/sets.
 * @param array<string,mixed> $args day (the flagged rows' flagged_since, default today's site date).
 */
function perfdecay_test_seed_report( string $set, array $args = array() ): void {
	global $wpdb;
	$data  = require __DIR__ . '/decay-lab/sets/' . $set . '.php';
	$day   = (string) ( $args['day'] ?? wp_date( 'Y-m-d' ) );
	$posts = array(
		'/guide-a/' => perfdecay_test_post( 'Guide A', 'guide-a' ),
		'/steady/'  => perfdecay_test_post( 'Steady', 'steady' ),
	);
	perfdecay_test_empty_table();

	$counts = array();
	$totals = array(
		'current'  => 0,
		'previous' => 0,
		'year'     => 0,
	);
	foreach ( $data['pages'] as $path => $periods ) {
		$exp  = $data['expected'][ $path ];
		$row  = array(
			'gen'           => 0,
			'url_hash'      => md5( home_url( $path ) ),
			'url'           => home_url( $path ),
			'object_type'   => isset( $posts[ $path ] ) ? 'post' : 'other',
			'object_id'     => $posts[ $path ] ?? 0,
			'status'        => $exp['status'],
			'hint'          => $exp['hint'],
			'lost'          => $exp['lost'],
			'flagged_since' => Rule::is_flagged( $exp['status'] ) ? $day : null,
			'notified'      => 0,
			'ignored'       => 'ignored' === $exp['status'] ? 1 : 0,
		);
		$cuts = array(
			'current'  => 'cur',
			'previous' => 'prev',
			'year'     => 'year',
		);
		foreach ( $cuts as $period => $p ) {
			$numbers = $periods[ $period ] ?? array( 0, 0, 0 );
			$row[ "{$p}_clicks" ] = $numbers[0];
			$row[ "{$p}_impr" ]   = $numbers[1];
			$row[ "{$p}_pos" ]    = $periods[ $period ] ? $numbers[2] : null;
			$totals[ $period ]   += $numbers[0];
		}
		$wpdb->insert( Lifecycle::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$counts[ $exp['status'] ] = ( $counts[ $exp['status'] ] ?? 0 ) + 1;
	}

	$ranges = Periods::from_end( '2026-12-17' );
	update_option(
		Pages::REPORT_OPTION,
		wp_json_encode(
			array(
				'source'    => 'google',
				'end'       => '2026-12-17',
				'periods'   => $ranges,
				'totals'    => $totals,
				'counts'    => $counts,
				'site_down' => 'none',
				'has_year'  => true,
				'rules'     => Rule::from_numbers( Rule::DEFAULT_MIN_CLICKS, Rule::DEFAULT_MIN_DROP, Rule::DEFAULT_NOISE )->numbers(),
				'cut'       => array(),
				'day'       => $day,
				'time'      => time(),
			)
		),
		false
	);
}

/**
 * A published post with this title and slug, created when missing.
 *
 * @param string $title Title.
 * @param string $slug  Slug.
 * @return int The post ID.
 */
function perfdecay_test_post( string $title, string $slug ): int {
	$found = get_page_by_path( $slug, OBJECT, 'post' );
	if ( $found ) {
		return (int) $found->ID;
	}
	return (int) wp_insert_post(
		array(
			'post_title'  => $title,
			'post_name'   => $slug,
			'post_status' => 'publish',
			'post_type'   => 'post',
		)
	);
}

/**
 * Add $n synthetic `steady` rows, for paging and query-count tests.
 *
 * @param int $n Rows.
 */
function perfdecay_test_seed_rows( int $n ): void {
	global $wpdb;
	for ( $i = 1; $i <= $n; $i++ ) {
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::table(),
			array(
				'gen'        => 0,
				'url_hash'   => md5( "synthetic-$i" ),
				'url'        => home_url( "/synthetic-$i/" ),
				'status'     => 'steady',
				'cur_clicks' => 10,
				'prev_clicks' => 10,
				'year_clicks' => 10,
				'cur_impr'   => 100,
				'prev_impr'  => 100,
				'year_impr'  => 100,
			)
		);
	}
}

/**
 * Delete the rows, the two posts and the report.
 */
function perfdecay_test_clear_report(): void {
	perfdecay_test_empty_table();
	foreach ( array( 'guide-a', 'steady' ) as $slug ) {
		$post = get_page_by_path( $slug, OBJECT, 'post' );
		if ( $post ) {
			wp_delete_post( $post->ID, true );
		}
	}
	delete_option( Pages::REPORT_OPTION );
}

// WP-CLI: wp eval-file tests/fixtures/seed-report.php basic|clear.
if ( defined( 'WP_CLI' ) && WP_CLI && isset( $args[0] ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	// Without the plugin loaded its classes don't exist; say so instead of a fatal that hides the cause (#163).
	if ( ! class_exists( Lifecycle::class ) ) {
		WP_CLI::error( 'The plugin is not active on this site, so the seed cannot run. Activate performant-content-decay-alerts first.' );
	}
	'clear' === $args[0] ? perfdecay_test_clear_report() : perfdecay_test_seed_report( $args[0] );
}
