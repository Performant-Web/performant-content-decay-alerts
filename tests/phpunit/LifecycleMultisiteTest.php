<?php
/**
 * Lifecycle on a network (SPEC §11).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\Lifecycle;
use WP_UnitTestCase;

/**
 * Runs only on multisite.
 *
 * @group ms-required
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	private function exists( int $blog_id ): bool {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . 'perfdecay_pages';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_new_site_gets_its_table_and_loses_it_on_delete() {
		$id = self::factory()->blog->create();
		$this->assertTrue( $this->exists( $id ) );

		wp_delete_site( $id );
		$this->assertFalse( $this->exists( $id ) );
	}

	public function test_network_activation_installs_nothing() {
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		delete_option( Lifecycle::VERSION_OPTION );
		restore_current_blog();
		$this->assertFalse( (bool) get_blog_option( $id, Lifecycle::VERSION_OPTION ) );
		Lifecycle::activate( true );
		$this->assertFalse( (bool) get_blog_option( $id, Lifecycle::VERSION_OPTION ) );
	}

	public function test_uninstall_walks_every_site() {
		$id = self::factory()->blog->create();
		$this->assertTrue( $this->exists( $id ) );

		Lifecycle::each_site( array( Lifecycle::class, 'uninstall' ) );

		$this->assertFalse( $this->exists( $id ) );
		$this->assertFalse( $this->exists( 1 ) );
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $site_id ) {
			$this->assertFalse( $this->exists( (int) $site_id ) );
		}
	}
}
