<?php
/**
 * The pages table, its version, deactivation and uninstall (SPEC §14).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle on a single site and, in the multisite group, on a network.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// SHOW TABLES does not list temporary tables, so let this table be real.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		$this->clear_folder();
		delete_option( Lifecycle::VERSION_OPTION );
	}

	public function tear_down() {
		$this->drop();
		$this->clear_folder();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function set_all_options(): void {
		foreach ( array( 'weekly', 'email', 'google_key', 'google_property', 'state', 'report' ) as $name ) {
			update_option( 'perfdecay_' . $name, 'x', false );
		}
		set_transient( 'perfdecay_google_token', 'x', 3600 );
		wp_schedule_event( time() + 3600, 'weekly', Lifecycle::CRON_HOOK );
	}

	public function test_install_creates_the_table_with_columns_and_indexes() {
		global $wpdb;
		$this->assertSame( '', Lifecycle::install() );
		$table = Lifecycle::table();

		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame(
			array( 'id', 'gen', 'url_hash', 'url', 'object_type', 'object_id', 'cur_clicks', 'prev_clicks', 'year_clicks', 'cur_impr', 'prev_impr', 'year_impr', 'cur_pos', 'prev_pos', 'year_pos', 'status', 'hint', 'lost', 'flagged_since', 'notified', 'ignored' ),
			$columns
		);

		$indexes = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM `{$table}`" ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$indexes[ $row->Key_name ][] = $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		$this->assertCount( 5, $indexes ); // The primary key and SPEC §9's four.
		$this->assertContains( array( 'url_hash', 'gen' ), $indexes );
		$this->assertContains( array( 'gen', 'status', 'lost' ), $indexes );
		$this->assertContains( array( 'gen', 'cur_clicks' ), $indexes );
		$this->assertContains( array( 'gen', 'lost' ), $indexes );

		$this->assertSame( 1, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Lifecycle::VERSION_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on', 'auto' ) );

		$this->assertSame( '', Lifecycle::install() );
		$this->assertCount( 21, $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_ensure_costs_no_query_when_current_and_installs_when_missing() {
		global $wpdb;
		Lifecycle::install();
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		$this->assertSame( '', Lifecycle::ensure() );
		$this->assertSame( $before, $wpdb->num_queries );

		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		$this->assertSame( '', Lifecycle::ensure() );
		$this->assertTrue( $this->exists( Lifecycle::table() ) );
	}

	public function test_a_failed_create_returns_an_error_and_writes_no_version() {
		$reject = static function ( $query ) {
			return 0 === strpos( ltrim( $query ), 'CREATE TABLE' ) ? '' : $query;
		};
		add_filter( 'query', $reject );
		$log = ini_get( 'error_log' );
		$this->assertNotSame( '', Lifecycle::install() );
		remove_filter( 'query', $reject );

		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertFalse( $this->exists( Lifecycle::table() ) );
		$this->assertSame( $log, ini_get( 'error_log' ) );
	}

	public function test_deactivate_drops_staging_rows_and_the_schedule_only() {
		global $wpdb;
		Lifecycle::install();
		$this->set_all_options();
		foreach ( array( 0, 1 ) as $gen ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Lifecycle::table(),
				array(
					'gen'      => $gen,
					'url_hash' => md5( (string) $gen ),
					'url'      => 'https://example.org/' . $gen,
				)
			);
		}

		Lifecycle::deactivate();

		$this->assertSame( array( '0' ), $wpdb->get_col( $wpdb->prepare( 'SELECT gen FROM %i', Lifecycle::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertSame( 'x', get_option( 'perfdecay_report' ) );
		$this->assertSame( 'x', get_option( 'perfdecay_google_key' ) );
	}

	public function test_deactivate_without_a_table_is_quiet() {
		Lifecycle::deactivate();
		$this->assertFalse( $this->exists( Lifecycle::table() ) );
	}

	public function test_uninstall_removes_everything() {
		Lifecycle::install();
		$this->set_all_options();
		$dir = wp_upload_dir( null, false )['basedir'] . '/performant-content-decay-alerts';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/import.csv', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		Lifecycle::uninstall();

		$this->assertFalse( $this->exists( Lifecycle::table() ) );
		foreach ( array( 'db_version', 'report', 'weekly', 'email', 'google_key', 'google_property', 'state', 'keep_data' ) as $name ) {
			$this->assertFalse( get_option( 'perfdecay_' . $name ), $name );
		}
		$this->assertFalse( get_transient( 'perfdecay_google_token' ) );
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertDirectoryDoesNotExist( $dir );
		Lifecycle::uninstall(); // Already gone: no error.
	}

	public function test_uninstall_with_keep_data_keeps_the_table_and_report_but_not_the_key() {
		Lifecycle::install();
		$this->set_all_options();
		update_option( 'perfdecay_keep_data', 1, false );

		Lifecycle::uninstall();

		$this->assertTrue( $this->exists( Lifecycle::table() ) );
		$this->assertSame( 'x', get_option( 'perfdecay_report' ) );
		$this->assertSame( 1, (int) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertFalse( get_option( 'perfdecay_google_key' ) );
	}

	public function test_uninstall_deletes_the_event_log() {
		Lifecycle::install();
		update_option( Events::OPTION, array( 'x' ), false );

		Lifecycle::uninstall();

		$this->assertFalse( get_option( Events::OPTION ) );
	}

	public function test_uninstall_with_keep_data_keeps_the_event_log() {
		Lifecycle::install();
		update_option( Events::OPTION, array( 'x' ), false );
		update_option( 'perfdecay_keep_data', 1, false );

		Lifecycle::uninstall();

		$this->assertSame( array( 'x' ), get_option( Events::OPTION ) );
	}

	public function test_deactivation_removes_the_weekly_event_and_a_pending_retry() {
		wp_schedule_single_event( time() + 3600, Lifecycle::CRON_HOOK, array( 'retry' ) );
		wp_schedule_event( time() + 3600, 'weekly', Lifecycle::CRON_HOOK );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK, array( 'retry' ) ) );
	}

	public function test_reactivation_schedules_the_weekly_event_only_when_on_and_connected() {
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
		update_option( 'perfdecay_google_key', array( 'client_email' => 'a@b.c', 'private_key' => 'k' ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		update_option( 'perfdecay_google_property', 'sc-domain:example.com', false );
		Lifecycle::activate();
		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		update_option( 'perfdecay_weekly', 1, false );
		Lifecycle::activate();
		$this->assertNotFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
	}

	public function test_privacy_text_names_google_and_is_suggested_on_admin_init_without_a_request() {
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' ); // Core accepts the suggested text only in wp-admin.
		// WP_UnitTestCase restores hooks after each test, so core's own admin_init checks can go for this one.
		remove_all_actions( 'admin_init' );

		$urls    = array();
		$capture = function ( $pre, $args, $url ) use ( &$urls ) {
			$urls[] = (string) $url;
			return new \WP_Error( 'blocked', 'No outbound request in tests.' );
		};
		add_filter( 'pre_http_request', $capture, 10, 3 );

		Lifecycle::register();
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		remove_filter( 'pre_http_request', $capture, 10 );

		$ours = array();
		foreach ( \WP_Privacy_Policy_Content::get_suggested_policy_text() as $entry ) {
			if ( 'Performant Content Decay Alerts' === $entry['plugin_name'] ) {
				$ours[] = $entry['policy_text'];
			}
		}
		set_current_screen( 'front' );

		$this->assertCount( 1, $ours );
		$this->assertStringContainsString( 'This site uses Performant Content Decay Alerts to list its pages that are losing clicks in Google Search.', $ours[0] );
		$this->assertStringContainsString( 'oauth2.googleapis.com', $ours[0] );
		$this->assertStringContainsString( 'www.googleapis.com', $ours[0] );
		$this->assertStringContainsString( 'https://policies.google.com/privacy', $ours[0] );
		$this->assertStringContainsString( 'Nothing about visitors is sent or stored', $ours[0] );
		$this->assertSame( array(), $urls );
	}

	private function folder(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'performant-content-decay-alerts/';
	}

	private function clear_folder(): void {
		$folder = $this->folder();
		foreach ( array_merge( (array) glob( $folder . '*' ), array( $folder . '.htaccess' ) ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		if ( is_dir( $folder ) ) {
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	private function source_csv(): string {
		$source = wp_tempnam( 'source.csv' );
		file_put_contents( $source, "url,clicks\nhttps://example.org/a,1\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $source;
	}

	public function test_uploads_dir_creates_the_folder_with_index_and_both_deny_forms() {
		$dir = Lifecycle::uploads_dir();
		$this->assertSame( $this->folder(), $dir );
		$this->assertDirectoryExists( $dir );
		$this->assertSame( "<?php // Silence is golden.\n", file_get_contents( $dir . 'index.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$htaccess = file_get_contents( $dir . '.htaccess' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Require all denied', $htaccess );
		$this->assertStringContainsString( 'Deny from all', $htaccess );
	}

	public function test_a_second_uploads_dir_call_rewrites_nothing_and_restores_index() {
		$dir = Lifecycle::uploads_dir();
		touch( $dir . '.htaccess', time() - 100 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		$before = filemtime( $dir . '.htaccess' );
		wp_delete_file( $dir . 'index.php' );

		$this->assertSame( $dir, Lifecycle::uploads_dir() );

		$this->assertFileExists( $dir . 'index.php' );
		$this->assertSame( $before, filemtime( $dir . '.htaccess' ) );
	}

	public function test_store_import_copies_under_a_random_name_and_keeps_the_source() {
		$source = $this->source_csv();
		$path   = Lifecycle::store_import( $source, false );

		$this->assertMatchesRegularExpression( '/import-[A-Za-z0-9]{24}\.csv$/', $path );
		$this->assertSame( $this->folder(), dirname( $path ) . '/' );
		$this->assertSame( file_get_contents( $source ), file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertFileExists( $source );
		wp_delete_file( $source );
	}

	public function test_store_import_with_move_takes_the_source_away() {
		$source = $this->source_csv();
		$path   = Lifecycle::store_import( $source, true );

		$this->assertFileExists( $path );
		$this->assertFileDoesNotExist( $source );
	}

	public function test_clear_imports_keeps_its_own_file_and_the_guards() {
		$dir = Lifecycle::uploads_dir();
		$one = $dir . 'import-AAAAAAAAAAAAAAAAAAAAAAAA.csv';
		foreach ( array( $one, $dir . 'import-BBBBBBBBBBBBBBBBBBBBBBBB.csv', $dir . 'import-CCCCCCCCCCCCCCCCCCCCCCCC.csv' ) as $file ) {
			file_put_contents( $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$this->assertSame( 2, Lifecycle::clear_imports( $one ) );

		$this->assertFileExists( $one );
		$this->assertFileDoesNotExist( $dir . 'import-BBBBBBBBBBBBBBBBBBBBBBBB.csv' );
		$this->assertFileExists( $dir . 'index.php' );
		$this->assertFileExists( $dir . '.htaccess' );
	}

	public function test_clear_imports_without_a_folder_creates_none() {
		$this->assertSame( 0, Lifecycle::clear_imports() );
		$this->assertDirectoryDoesNotExist( $this->folder() );
	}

	public function test_deactivate_leaves_no_import_file() {
		Lifecycle::install();
		file_put_contents( Lifecycle::uploads_dir() . 'import-DDDDDDDDDDDDDDDDDDDDDDDD.csv', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		Lifecycle::deactivate();

		$this->assertSame( array(), glob( $this->folder() . 'import-*.csv' ) );
	}

	public function test_uninstall_unschedules_the_job_batches_on_action_scheduler() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler is loaded on this test site, so the real call runs: JobsTest covers it.' );
		}
		require_once __DIR__ . '/fixtures/as-unschedule-stub.php';
		$GLOBALS['perfdecay_as_calls'] = array();

		Lifecycle::uninstall();

		$this->assertSame( array( array( Jobs::HOOK, null, 'perfdecay' ) ), $GLOBALS['perfdecay_as_calls'] );
	}
}
