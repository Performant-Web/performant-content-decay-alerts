<?php
/**
 * Core\Jobs: one job at a time, batches, Cancel, crash, lock, resume (CORE C5, SPEC §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests\Core;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Lifecycle;
use WP_UnitTestCase;

/**
 * A test job counts to 3.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * Why cleanup was called, in order.
	 *
	 * @var string[]
	 */
	private array $cleaned = array();

	/**
	 * Batches called.
	 *
	 * @var int
	 */
	private int $calls = 0;

	public function set_up() {
		parent::set_up();
		$this->reset();
		Jobs::register(
			'count',
			array(
				'batch'   => function ( array $cursor ) {
					++$this->calls;
					$n = ( $cursor['n'] ?? 0 ) + 1;
					return array(
						'done'     => $n >= 3,
						'cursor'   => array( 'n' => $n ),
						'progress' => array( 'n' => $n ),
						'result'   => 'finished',
					);
				},
				'cleanup' => function ( array $cursor, array $args, string $why ) {
					$this->cleaned[] = $why;
				},
			)
		);
		Jobs::register(
			'boom',
			array(
				'batch'   => function () {
					throw new \RuntimeException( 'https://secret.example/' );
				},
				'cleanup' => function ( array $cursor, array $args, string $why ) {
					$this->cleaned[] = $why;
				},
			)
		);
	}

	public function tear_down() {
		$this->reset();
		parent::tear_down();
	}

	private function reset(): void {
		foreach ( array( Jobs::OPTION, Jobs::LOCK, Jobs::CANCEL, Events::OPTION ) as $o ) {
			delete_option( $o );
		}
		wp_unschedule_hook( Jobs::HOOK );
	}

	private function events(): int {
		$n = 0;
		foreach ( _get_cron_array() as $hooks ) {
			$n += isset( $hooks[ Jobs::HOOK ] ) ? count( $hooks[ Jobs::HOOK ] ) : 0;
		}
		return $n;
	}

	private function assert_ended(): void {
		$this->assertFalse( get_option( Jobs::OPTION ) );
		$this->assertFalse( get_option( Jobs::LOCK ) );
		$this->assertFalse( get_option( Jobs::CANCEL ) );
		$this->assertSame( 0, $this->events() );
	}

	public function test_runs_three_batches_and_ends() {
		$id = Jobs::start( 'count' );
		$this->assertIsString( $id );
		$this->assertSame( 1, $this->events() );
		for ( $i = 0; $i < 3; $i++ ) {
			Jobs::run_batch( $id, $i );
		}
		$this->assertSame( 3, $this->calls );
		$this->assert_ended();
		$this->assertNull( Jobs::status() );
	}

	public function test_second_start_answers_409_and_changes_nothing() {
		Jobs::start( 'count' );
		$before = get_option( Jobs::OPTION );
		$err    = Jobs::start( 'boom' );
		$this->assertWPError( $err );
		$this->assertSame( 'perfdecay_busy', $err->get_error_code() );
		$this->assertSame( 409, $err->get_error_data()['status'] );
		$this->assertSame( $before, get_option( Jobs::OPTION ) );
	}

	public function test_unknown_job() {
		$this->assertSame( 'perfdecay_unknown_job', Jobs::start( 'nope' )->get_error_code() );
	}

	public function test_cancel_calls_cleanup_not_batch() {
		$this->assertFalse( Jobs::cancel() );
		$this->assertFalse( get_option( Jobs::CANCEL ) );
		$id = Jobs::start( 'count' );
		$this->assertTrue( Jobs::cancel() );
		Jobs::run_batch( $id, 0 );
		$this->assertSame( array( 'cancelled' ), $this->cleaned );
		$this->assertSame( 0, $this->calls );
		$this->assert_ended();
	}

	public function test_exception_is_logged_cleaned_and_ends() {
		$id = Jobs::start( 'boom' );
		Jobs::run_batch( $id, 0 );
		$lines = Events::lines();
		$this->assertCount( 1, $lines );
		$this->assertSame( 'job', $lines[0]['kind'] );
		$this->assertSame( 'exception', $lines[0]['code'] );
		$this->assertSame( 'failed', $lines[0]['result'] );
		$this->assertSame( array( 'crashed' ), $this->cleaned );
		$this->assert_ended();
	}

	public function test_live_lock_skips_and_old_lock_is_taken_over() {
		$id = Jobs::start( 'count' );
		add_option( Jobs::LOCK, time(), '', false );
		Jobs::run_batch( $id, 0 );
		$this->assertSame( 0, $this->calls );
		$this->assertNotFalse( get_option( Jobs::OPTION ) );

		update_option( Jobs::LOCK, time() - 90, false );
		Jobs::run_batch( $id, 0 );
		$this->assertSame( 1, $this->calls );
		$this->assertFalse( get_option( Jobs::LOCK ) );
	}

	public function test_status_resumes_a_killed_chain_from_the_saved_cursor() {
		$id = Jobs::start( 'count' );
		Jobs::run_batch( $id, 0 );
		wp_unschedule_hook( Jobs::HOOK );
		$this->assertSame( 0, $this->events() );

		$status = Jobs::status();
		$this->assertSame( 1, $status['batch'] );
		$this->assertFalse( $status['cancelling'] );
		$this->assertSame( array( 'n' => 1 ), $status['progress'] );
		$this->assertSame( 1, $this->events() );

		Jobs::run_batch( $id, 1 );
		Jobs::run_batch( $id, 2 );
		$this->assertSame( 3, $this->calls );
		$this->assert_ended();
	}

	public function test_run_to_end_ticks_each_batch() {
		$ticks = 0;
		$res   = Jobs::run_to_end(
			'count',
			array(),
			function () use ( &$ticks ) {
				++$ticks;
			}
		);
		$this->assertSame( 3, $ticks );
		$this->assertSame( array( 'result' => 'finished' ), $res );
		$this->assert_ended();
	}

	public function test_deactivation_cleans_up_a_running_job() {
		Jobs::start( 'count' );
		Lifecycle::deactivate_site();
		$this->assertSame( array( 'deactivated' ), $this->cleaned );
		$this->assert_ended();
	}

	public function test_empty_batch_costs_at_most_5_queries() {
		global $wpdb;
		Jobs::register(
			'empty',
			array(
				'batch' => function () {
					return array( 'done' => false, 'cursor' => array(), 'progress' => array(), 'result' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
				},
			)
		);
		$id     = Jobs::start( 'empty' );
		$before = $wpdb->num_queries;
		Jobs::run_batch( $id, 0 );
		$this->assertLessThanOrEqual( 5, $wpdb->num_queries - $before, substr( wp_json_encode( wp_list_pluck( $wpdb->queries, 0 ) ), 0, 1500 ) );
	}

	public function test_options_are_not_autoloaded_and_uninstall_removes_them() {
		Jobs::start( 'count' );
		Jobs::cancel();
		add_option( Jobs::LOCK, time(), '', false );
		foreach ( array( Jobs::OPTION, Jobs::LOCK, Jobs::CANCEL ) as $o ) {
			$this->assertArrayNotHasKey( $o, wp_load_alloptions() );
		}
		Lifecycle::uninstall();
		$this->assert_ended();
	}

	public function test_action_scheduler_start_and_cancel() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded on this test site: it is not a dependency (AGENTS.md). The release gate loads it with WooCommerce and reports whether this ran.' );
		}
		$id = Jobs::start( 'count' );
		$this->assertNotFalse( as_next_scheduled_action( Jobs::HOOK, array( $id, 0 ), 'perfdecay' ) );
		Jobs::cancel();
		Jobs::run_batch( $id, 0 );
		$this->assertFalse( as_next_scheduled_action( Jobs::HOOK, null, 'perfdecay' ) );
	}

	public function test_uninstall_removes_action_scheduler_actions_and_the_group() {
		global $wpdb;
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded on this test site: it is not a dependency (AGENTS.md). The release gate loads it with WooCommerce and reports whether this ran.' );
		}
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		$id     = Jobs::start( 'count' );
		Jobs::cancel();
		Jobs::run_batch( $id, 0 ); // A canceled action stays in the table: it must go too.
		$found = static function () use ( $wpdb, $groups ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE slug = %s", 'perfdecay' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		$this->assertSame( 1, $found(), 'the group exists once a batch is scheduled' );

		Lifecycle::uninstall();

		$this->assertSame( 0, $found(), 'nothing with our prefix after uninstall' );
		$this->assertSame( array(), as_get_scheduled_actions( array( 'group' => 'perfdecay' ), 'ids' ) );
	}
}
