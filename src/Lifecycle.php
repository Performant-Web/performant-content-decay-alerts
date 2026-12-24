<?php
/**
 * Activate, upgrade, deactivate and uninstall: the pages table and everything the plugin stores (SPEC §14, CORE C12).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Core\Jobs\Queue;

/**
 * Owns the pages table's life on each site. It never throws and never prints.
 */
final class Lifecycle {

	public const DB_VERSION = 1;

	public const VERSION_OPTION = 'perfdecay_db_version';

	public const CRON_HOOK = 'perfdecay_weekly_check';

	/**
	 * The plugin's folder inside the uploads folder (SPEC §8 F6, §13).
	 */
	public const FOLDER = 'performant-content-decay-alerts';

	/**
	 * Network option set by `wp performant-decay cleanup --network` (SPEC §14).
	 */
	public const CLEANED_OPTION = 'perfdecay_cleaned';

	/**
	 * Options removed on uninstall, SPEC §9. The kept ones are listed in KEPT_OPTIONS.
	 */
	private const OPTIONS = array(
		'perfdecay_weekly',
		'perfdecay_email',
		'perfdecay_google_key',
		'perfdecay_google_property',
		'perfdecay_state',
		'perfdecay_keep_data',
		Jobs::OPTION,
		Jobs::LOCK,
		Jobs::CANCEL,
	);

	/**
	 * Options that stay when the owner chose to keep the data.
	 */
	private const KEPT_OPTIONS = array( self::VERSION_OPTION, 'perfdecay_report', Events::OPTION );

	/**
	 * Sites handled at a time when walking a network.
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Hook the multisite site lifecycle.
	 */
	public static function register(): void {
		add_action( 'wp_initialize_site', array( self::class, 'on_new_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( self::class, 'on_deleted_site' ) );
		add_action( 'admin_init', array( self::class, 'privacy_text' ) );
	}

	/**
	 * Suggest the privacy-policy text for the site's own policy page. Core only accepts it on admin_init (SPEC §13).
	 */
	public static function privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$paragraphs = array(
			__( 'This site uses Performant Content Decay Alerts to list its pages that are losing clicks in Google Search.', 'performant-content-decay-alerts' ),
			__( "If the site's administrators connect it to Google Search Console, the plugin asks Google (oauth2.googleapis.com and www.googleapis.com) for the clicks, impressions and average position of this site's own pages, and keeps those totals on this site. Nothing about visitors is sent or stored: no search queries, IP addresses, cookies or personal data. Google's privacy policy: https://policies.google.com/privacy", 'performant-content-decay-alerts' ),
			__( "If its weekly email is switched on, the plugin sends page addresses and counts to the site's administration email address through this site's own mail.", 'performant-content-decay-alerts' ),
		);
		wp_add_privacy_policy_content( 'Performant Content Decay Alerts', wp_kses_post( wpautop( implode( "\n\n", $paragraphs ) ) ) );
	}

	/**
	 * The current site's table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfdecay_pages';
	}

	/**
	 * Create or migrate the table on this site. Returns '' on success, else the database error.
	 */
	public static function install(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$suppressed       = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		dbDelta( self::schema() );
		$error = trim( $wpdb->last_error );
		$wpdb->suppress_errors( $suppressed );

		if ( ! self::table_exists() ) {
			return '' !== $error ? $error : 'The table was not created';
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		return '';
	}

	/**
	 * Whether a network cleanup removed this plugin's data; nothing is created while it is.
	 */
	public static function cleaned(): bool {
		return (bool) get_site_option( self::CLEANED_OPTION );
	}

	/**
	 * What the screen and WP-CLI say while the data is cleaned (SPEC §14).
	 */
	public static function cleaned_message(): string {
		return __( "This plugin's data was removed so it can be deleted. Delete the plugin, or deactivate and activate it again to start over.", 'performant-content-decay-alerts' );
	}

	/**
	 * Install only when the stored version is missing or old; a current site costs no query.
	 */
	public static function ensure(): string {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::DB_VERSION || self::cleaned() ) {
			return '';
		}
		return self::install();
	}

	/**
	 * Activation: a single site gets its table; network activation installs nothing (SPEC §11).
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ): void {
		delete_site_option( self::CLEANED_OPTION );
		if ( ! $network_wide ) {
			self::install();
			self::reschedule_weekly();
		}
	}

	/**
	 * Put the weekly event back when the switch is on and the site is connected.
	 */
	private static function reschedule_weekly(): void {
		if ( get_option( 'perfdecay_weekly' ) && 'connected' === Status::connection() ) {
			Schedule::schedule_recurring();
		}
	}

	/**
	 * Deactivation: staging rows and the schedule go; the table, report and settings stay.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			self::deactivate_site();
			return;
		}
		self::each_site( array( self::class, 'deactivate_site' ) );
	}

	/**
	 * A new site gets its table once WordPress has created its own.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function on_new_site( $site ): void {
		if ( self::cleaned() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * A site being deleted loses its table.
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function on_deleted_site( $site ): void {
		switch_to_blog( (int) $site->blog_id );
		self::drop_table();
		delete_option( self::VERSION_OPTION );
		restore_current_blog();
	}

	/**
	 * Uninstall on the current site (uninstall.php walks the sites).
	 */
	public static function uninstall(): void {
		$keep = (bool) get_option( 'perfdecay_keep_data' );

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_transient( 'perfdecay_google_token' );
		wp_unschedule_hook( self::CRON_HOOK );
		// Queue also clears Action Scheduler: a batch orphaned by a killed request is not left behind.
		Queue::unschedule( Jobs::HOOK );
		Queue::purge();
		self::remove_folder();

		if ( ! $keep ) {
			self::drop_table();
			foreach ( self::KEPT_OPTIONS as $option ) {
				delete_option( $option );
			}
		}
	}

	/**
	 * Run a callback on every site of the network, 100 at a time.
	 *
	 * @param callable $callback Called with the site switched in.
	 */
	public static function each_site( callable $callback ): void {
		$offset = 0;
		$count  = 0;
		do {
			$ids   = get_sites(
				array(
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
					'fields' => 'ids',
				)
			);
			$count = count( $ids );
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				call_user_func( $callback );
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
		} while ( self::SITES_PER_PAGE === $count );
	}

	/**
	 * Deactivation on the current site.
	 */
	public static function deactivate_site(): void {
		global $wpdb;
		wp_unschedule_hook( self::CRON_HOOK );
		Jobs::stop_all();
		self::clear_imports();
		if ( self::table_exists() ) {
			$suppressed = $wpdb->suppress_errors( true );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE gen = 1', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * The CREATE TABLE statement, in the form dbDelta reads (SPEC §9).
	 */
	private static function schema(): string {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  gen TINYINT NOT NULL DEFAULT 0,
  url_hash CHAR(32) NOT NULL,
  url TEXT NOT NULL,
  object_type VARCHAR(8) NOT NULL DEFAULT 'other',
  object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  cur_clicks INT UNSIGNED NULL,
  prev_clicks INT UNSIGNED NULL,
  year_clicks INT UNSIGNED NULL,
  cur_impr INT UNSIGNED NULL,
  prev_impr INT UNSIGNED NULL,
  year_impr INT UNSIGNED NULL,
  cur_pos DECIMAL(6,2) NULL,
  prev_pos DECIMAL(6,2) NULL,
  year_pos DECIMAL(6,2) NULL,
  status VARCHAR(10) NOT NULL DEFAULT '',
  hint VARCHAR(12) NULL,
  lost INT UNSIGNED NOT NULL DEFAULT 0,
  flagged_since DATE NULL,
  notified TINYINT(1) NOT NULL DEFAULT 0,
  ignored TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash_gen (url_hash,gen),
  KEY gen_status_lost (gen,status,lost),
  KEY gen_cur_clicks (gen,cur_clicks),
  KEY gen_lost (gen,lost)
) {$charset};";
	}

	/**
	 * Whether this site's table exists.
	 */
	private static function table_exists(): bool {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$found      = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppressed );
		return self::table() === $found;
	}

	/**
	 * Drop this site's table; fine when it is already gone.
	 */
	private static function drop_table(): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * The plugin's uploads folder, made with its guard files on first use. Each call makes sure
	 * index.php and .htaccess exist: the random file names protect the imports where .htaccess is ignored.
	 *
	 * @return string|\WP_Error The folder's path with a trailing slash.
	 */
	public static function uploads_dir() {
		$dir = self::folder();
		if ( ! wp_mkdir_p( $dir ) ) {
			return self::folder_error( $dir );
		}
		$guards = array(
			'index.php' => "<?php // Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		);
		foreach ( $guards as $name => $content ) {
			if ( ! file_exists( $dir . $name ) && false === file_put_contents( $dir . $name, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return self::folder_error( $dir );
			}
		}
		return $dir;
	}

	/**
	 * Keep a copy of an import under a random name in the folder.
	 *
	 * @param string $source Path of the file to keep.
	 * @param bool   $move   Delete the source once the copy is made (an upload).
	 * @return string|\WP_Error The stored file's path.
	 */
	public static function store_import( string $source, bool $move ) {
		$dir = self::uploads_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$target = $dir . 'import-' . wp_generate_password( 24, false ) . '.csv';
		if ( ! copy( $source, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			if ( file_exists( $target ) ) {
				wp_delete_file( $target );
			}
			return self::folder_error( $dir );
		}
		if ( $move ) {
			wp_delete_file( $source );
		}
		return $target;
	}

	/**
	 * Delete the imports in the folder except $keep (a file name or path); returns how many were deleted.
	 *
	 * @param string $keep The import to keep, if any.
	 */
	public static function clear_imports( string $keep = '' ): int {
		$keep  = basename( $keep );
		$count = 0;
		foreach ( (array) glob( self::folder() . 'import-*.csv' ) as $file ) {
			if ( basename( (string) $file ) !== $keep ) {
				wp_delete_file( (string) $file );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The folder's path with a trailing slash.
	 */
	private static function folder(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::FOLDER . '/';
	}

	/**
	 * The error for a folder that can't be written.
	 *
	 * @param string $dir The folder.
	 */
	private static function folder_error( string $dir ): \WP_Error {
		return new \WP_Error(
			'perfdecay_upload_dir',
			/* translators: %s: the uploads folder's path. */
			sprintf( __( "The plugin's uploads folder could not be created: %s", 'performant-content-decay-alerts' ), $dir ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Delete the uploads folder and its files, if there is one.
	 */
	private static function remove_folder(): void {
		$folder = untrailingslashit( self::folder() );
		if ( ! is_dir( $folder ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
