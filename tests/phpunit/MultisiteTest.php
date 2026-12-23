<?php
/**
 * Each site on a network keeps its own key, table, switches and report; older and deleted sites follow SPEC §11.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Cli;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Schedule;
use Performant\ContentDecayAlerts\Status;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';
require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';
require_once dirname( __DIR__ ) . '/fixtures/wp-cli-fake.php';

/**
 * Runs only on multisite (the ms-required group).
 *
 * @group ms-required
 */
class MultisiteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		\WP_CLI::reset();
	}

	public function tear_down() {
		delete_site_option( Lifecycle::CLEANED_OPTION );
		parent::tear_down();
	}

	/**
	 * Whether a site has its perfdecay_pages table.
	 *
	 * @param int $blog_id The site.
	 */
	private function has_table( int $blog_id ): bool {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . 'perfdecay_pages';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Run a callback with the given site switched in.
	 *
	 * @param int      $blog_id  The site.
	 * @param callable $callback What to run there.
	 * @return mixed What the callback returns.
	 */
	private function on( int $blog_id, callable $callback ) {
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Store a Google key and a property on the site, so it is connected.
	 *
	 * @param int $blog_id The site.
	 */
	private function connect( int $blog_id ): void {
		$this->on(
			$blog_id,
			static function () {
				Credentials::store(
					array(
						'client_email' => 'reader@example.test',
						'private_key'  => 'not-a-real-key',
					)
				);
				update_option( Credentials::PROPERTY_OPTION, 'https://example.test/', false );
			}
		);
	}

	/**
	 * Put a site in the state of one created before network activation: no table, no version.
	 *
	 * @param int $blog_id The site.
	 */
	private function make_older( int $blog_id ): void {
		global $wpdb;
		$this->on(
			$blog_id,
			static function () use ( $wpdb ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				delete_option( Lifecycle::VERSION_OPTION );
			}
		);
	}

	/**
	 * Seed the basic decay set on a site and return its live row count.
	 *
	 * @param int $blog_id The site.
	 */
	private function seed( int $blog_id ): int {
		return $this->on(
			$blog_id,
			static function () {
				perfdecay_test_seed_report( 'basic' );
				return array_sum( Pages::count_by_status() );
			}
		);
	}

	public function test_a_key_on_one_site_does_not_connect_another() {
		$first  = self::factory()->blog->create();
		$second = self::factory()->blog->create();

		$this->connect( $first );

		$this->assertSame( 'connected', $this->on( $first, array( Status::class, 'connection' ) ) );
		$this->assertSame( 'none', $this->on( $second, array( Status::class, 'connection' ) ) );
	}

	public function test_rows_and_report_on_one_site_are_not_seen_by_another() {
		$first  = self::factory()->blog->create();
		$second = self::factory()->blog->create();

		$this->assertGreaterThan( 0, $this->seed( $first ) );

		$this->assertSame( 0, array_sum( $this->on( $second, array( Pages::class, 'count_by_status' ) ) ) );
		$this->assertSame( array(), $this->on( $second, array( Pages::class, 'report' ) ) );
		$this->assertNotEmpty( $this->on( $first, array( Pages::class, 'report' ) ) );
	}

	public function test_the_weekly_switch_is_on_for_the_connected_site_only() {
		$first  = self::factory()->blog->create();
		$second = self::factory()->blog->create();
		$this->connect( $first );

		$this->assertTrue( $this->on( $first, array( Schedule::class, 'switch_on' ) ) );

		$this->assertNotFalse( $this->on( $first, static fn() => wp_next_scheduled( Lifecycle::CRON_HOOK ) ) );
		$this->assertFalse( $this->on( $second, static fn() => wp_next_scheduled( Lifecycle::CRON_HOOK ) ) );
	}

	public function test_an_older_site_gets_its_table_on_the_admin_screen() {
		$older = self::factory()->blog->create();
		$this->make_older( $older );
		$this->assertFalse( $this->has_table( $older ) );

		$this->on(
			$older,
			static function () {
				Screen::load();
			}
		);

		$this->assertTrue( $this->has_table( $older ) );
	}

	public function test_an_older_site_gets_its_table_from_the_cli_and_a_front_end_request_creates_none() {
		$cli_site = self::factory()->blog->create();
		$this->make_older( $cli_site );
		$this->on(
			$cli_site,
			static function () {
				( new Cli() )->list_();
			}
		);
		$this->assertTrue( $this->has_table( $cli_site ) );

		$front = self::factory()->blog->create();
		$this->make_older( $front );
		$this->on(
			$front,
			static function () {
				// A front-end request fires init then wp; template_redirect would send headers in a test.
				do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				do_action( 'wp' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			}
		);
		$this->assertFalse( $this->has_table( $front ) );
	}

	public function test_deleting_a_site_leaves_no_table_and_keeps_the_others() {
		$gone = self::factory()->blog->create();
		$kept = self::factory()->blog->create();
		$this->seed( $gone );
		$this->seed( $kept );

		wp_delete_site( $gone );

		$this->assertFalse( $this->has_table( $gone ) );
		$this->assertTrue( $this->has_table( $kept ) );
		$this->assertGreaterThan( 0, array_sum( $this->on( $kept, array( Pages::class, 'count_by_status' ) ) ) );
	}

	public function test_network_deactivation_unschedules_every_site_and_keeps_its_data() {
		$first  = self::factory()->blog->create();
		$second = self::factory()->blog->create();
		foreach ( array( $first, $second ) as $blog_id ) {
			$this->connect( $blog_id );
			$this->on( $blog_id, array( Schedule::class, 'switch_on' ) );
			$this->seed( $blog_id );
		}

		Lifecycle::deactivate( true );

		foreach ( array( $first, $second ) as $blog_id ) {
			$this->assertFalse( $this->on( $blog_id, static fn() => wp_next_scheduled( Lifecycle::CRON_HOOK ) ) );
			$this->assertTrue( $this->has_table( $blog_id ) );
			$this->assertNotEmpty( $this->on( $blog_id, array( Pages::class, 'report' ) ) );
			$this->assertSame( 'connected', $this->on( $blog_id, array( Status::class, 'connection' ) ) );
		}
	}
}
