<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\ContentDecayAlerts
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfdecay_like  = '%' . $wpdb->esc_like( 'perfdecay' ) . '%';
$perfdecay_found = array();
$perfdecay_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfdecay_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfdecay_found[] = $where . ':' . $name;
	}
};

$perfdecay_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfdecay_sites as $perfdecay_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfdecay_site );
	}
	$perfdecay_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfdecay_like ) );
	$perfdecay_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfdecay_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfdecay_hooks ) {
		foreach ( array_keys( (array) $perfdecay_hooks ) as $perfdecay_hook ) {
			if ( false !== strpos( (string) $perfdecay_hook, 'perfdecay' ) ) {
				$perfdecay_found[] = 'cron:' . $perfdecay_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfdecay_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfdecay' ) . '%' ) );
	$perfdecay_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfdecay_groups ) ) ) ) {
		$perfdecay_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfdecay_groups} WHERE slug LIKE %s", $perfdecay_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfdecay_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfdecay_like ) );
}
$perfdecay_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfdecay_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfdecay*' ) as $perfdecay_path ) {
	$perfdecay_found[] = 'uploads:' . basename( (string) $perfdecay_path );
}

$perfdecay_found = array_values( array_unique( $perfdecay_found ) );
sort( $perfdecay_found );
echo wp_json_encode( $perfdecay_found );
