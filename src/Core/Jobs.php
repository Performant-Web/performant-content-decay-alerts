<?php
/**
 * The job runner: one job at a time, in time-limited batches, with progress, Cancel and resume (CORE C5, SPEC §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Core;

/**
 * Knows nothing about Google, pages or files: a job's own callbacks do the work and the clean-up.
 * Runs on Action Scheduler when it is loaded, otherwise on WP-Cron.
 */
final class Jobs {

	public const HOOK = 'perfdecay_job_batch';

	public const OPTION = 'perfdecay_job';

	public const LOCK = 'perfdecay_job_lock';

	public const CANCEL = 'perfdecay_job_cancel';

	private const DEFAULT_TIME_LIMIT = 20;

	private const LOCK_GRACE = 60;

	/**
	 * Registered job definitions, by name.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $jobs = array();

	/**
	 * Hook the batch action (cron and Action Scheduler requests run it; a page load only adds the callback).
	 */
	public static function register_runner(): void {
		add_action( self::HOOK, array( self::class, 'run_batch' ), 10, 2 );
	}

	/**
	 * Register a job.
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $def  batch, cleanup and time_limit.
	 */
	public static function register( string $name, array $def ): void {
		self::$jobs[ $name ] = $def;
	}

	/**
	 * Start a job. Only one runs at a time.
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $args Arguments passed to every callback.
	 * @return string|\WP_Error The job id.
	 */
	public static function start( string $name, array $args = array() ) {
		if ( ! isset( self::$jobs[ $name ] ) ) {
			return new \WP_Error( 'perfdecay_unknown_job', __( 'That job does not exist.', 'performant-content-decay-alerts' ) );
		}
		$job = array(
			'id'       => wp_generate_uuid4(),
			'name'     => $name,
			'args'     => $args,
			'cursor'   => array(),
			'progress' => array(),
			'started'  => time(),
			'batch'    => 0,
		);
		if ( ! add_option( self::OPTION, $job, '', false ) ) {
			return self::busy();
		}
		delete_option( self::CANCEL );
		self::schedule( $job, time() );
		return $job['id'];
	}

	/**
	 * Ask the running job to stop at the start of its next batch.
	 *
	 * @return bool Whether a job was running.
	 */
	public static function cancel(): bool {
		if ( null === self::current() ) {
			return false;
		}
		add_option( self::CANCEL, time(), '', false );
		return true;
	}

	/**
	 * The running job, or null. Heals a chain whose batch was killed.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function status(): ?array {
		$job = self::current();
		if ( null === $job ) {
			return null;
		}
		if ( ! self::is_scheduled( $job ) && ! self::lock_is_live( $job ) ) {
			self::schedule( $job, time() );
		}
		return array(
			'id'         => $job['id'],
			'name'       => $job['name'],
			'progress'   => $job['progress'],
			'started'    => $job['started'],
			'batch'      => $job['batch'],
			'cancelling' => false !== get_option( self::CANCEL, false ),
		);
	}

	/**
	 * The batch action's handler.
	 *
	 * @param string $id    The job id the event was scheduled for.
	 * @param int    $batch The batch number it was scheduled for.
	 */
	public static function run_batch( $id = '', $batch = 0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$job = self::current();
		if ( null === $job || $job['id'] !== $id ) {
			return;
		}
		$step = self::step( $job );
		if ( 'locked' === $step['state'] ) {
			self::schedule( $job, self::lock_expiry( $job ) );
		} elseif ( 'more' === $step['state'] ) {
			self::schedule( $step['job'], time() );
		}
	}

	/**
	 * Run a job to the end in this process (WP-CLI).
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $args Arguments for the callbacks.
	 * @param callable|null        $tick Called with the progress after each batch.
	 * @return array<string, string>|\WP_Error
	 */
	public static function run_to_end( string $name, array $args = array(), ?callable $tick = null ) {
		$id = self::start( $name, $args );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::unschedule();
		do {
			$job = self::current();
			if ( null === $job ) {
				return array( 'result' => 'cancelled' );
			}
			$step = self::step( $job );
			if ( 'locked' === $step['state'] ) {
				return self::busy();
			}
			if ( $tick && 'cancelled' !== $step['state'] ) {
				call_user_func( $tick, $step['progress'] );
			}
		} while ( 'more' === $step['state'] );
		return array( 'result' => $step['result'] );
	}

	/**
	 * Deactivation: clean up and end a running job.
	 */
	public static function stop_all(): void {
		$job = self::current();
		if ( null === $job ) {
			return;
		}
		self::cleanup( $job, 'deactivated' );
		self::end( $job );
	}

	/**
	 * One batch: lock, cancel check, the job's callback, save. Never throws.
	 *
	 * @param array<string, mixed> $job The job state.
	 * @return array<string, mixed> state (locked, cancelled, crashed, done, more), result, progress, and the saved job when more.
	 */
	private static function step( array $job ): array {
		$out = array(
			'state'    => 'locked',
			'result'   => '',
			'progress' => $job['progress'],
		);
		if ( ! self::take_lock( $job ) ) {
			return $out;
		}
		try {
			if ( false !== get_option( self::CANCEL, false ) ) {
				self::cleanup( $job, 'cancelled' );
				self::end( $job );
				return array_merge( $out, array( 'state' => 'cancelled', 'result' => 'cancelled' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			}
			return self::call_batch( $job, $out );
		} catch ( \Throwable $e ) {
			Events::record( 'job', 'exception', 'failed', array( 'job' => $job['name'] ) );
			self::cleanup( $job, 'crashed' );
			self::end( $job );
			return array_merge( $out, array( 'state' => 'crashed', 'result' => 'crashed' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Call the job's batch and save its cursor and progress, or end the job.
	 *
	 * @param array<string, mixed> $job The job state.
	 * @param array<string, mixed> $out The result skeleton.
	 * @return array<string, mixed>
	 */
	private static function call_batch( array $job, array $out ): array {
		$def = self::$jobs[ $job['name'] ] ?? null;
		if ( null === $def ) {
			self::end( $job );
			return array_merge( $out, array( 'state' => 'crashed', 'result' => 'crashed' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		}
		$deadline = microtime( true ) + self::time_limit( $job );
		$res      = call_user_func( $def['batch'], $job['cursor'], $job['args'], $deadline );

		$job['cursor']   = (array) ( $res['cursor'] ?? array() );
		$job['progress'] = (array) ( $res['progress'] ?? array() );
		++$job['batch'];
		$out['progress'] = $job['progress'];

		if ( ! empty( $res['done'] ) ) {
			self::end( $job );
			$out['state']  = 'done';
			$out['result'] = (string) ( $res['result'] ?? '' );
			return $out;
		}
		update_option( self::OPTION, $job, false );
		$out['state'] = 'more';
		$out['job']   = $job;
		return $out;
	}

	/**
	 * Take the lock; a lock from a killed batch is taken over.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function take_lock( array $job ): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( self::lock_is_live( $job ) ) {
			return false;
		}
		delete_option( self::LOCK );
		return (bool) add_option( self::LOCK, time(), '', false );
	}

	/**
	 * Release the lock with one query (delete_option() would read the row first).
	 */
	private static function release_lock(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::LOCK, 'options' );
	}

	/**
	 * Whether a lock exists and is younger than the time limit plus a minute.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function lock_is_live( array $job ): bool {
		$taken = get_option( self::LOCK, false );
		return false !== $taken && self::lock_expiry( $job ) > time();
	}

	/**
	 * When the current lock stops counting as live.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function lock_expiry( array $job ): int {
		return (int) get_option( self::LOCK, time() ) + self::time_limit( $job ) + self::LOCK_GRACE;
	}

	/**
	 * The job's time limit in seconds.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function time_limit( array $job ): int {
		return (int) ( self::$jobs[ $job['name'] ]['time_limit'] ?? self::DEFAULT_TIME_LIMIT );
	}

	/**
	 * Run the job's clean-up; a failing clean-up never stops the job from ending.
	 *
	 * @param array<string, mixed> $job The job state.
	 * @param string               $why cancelled, crashed or deactivated.
	 */
	private static function cleanup( array $job, string $why ): void {
		$cleanup = self::$jobs[ $job['name'] ]['cleanup'] ?? null;
		if ( ! is_callable( $cleanup ) ) {
			return;
		}
		try {
			call_user_func( $cleanup, $job['cursor'], $job['args'], $why );
		} catch ( \Throwable $e ) {
			Events::record( 'job', 'cleanup-exception', 'failed', array( 'job' => $job['name'] ) );
		}
	}

	/**
	 * End the job: its state, flag, lock and pending batch go.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function end( array $job ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		delete_option( self::OPTION );
		delete_option( self::CANCEL );
		delete_option( self::LOCK );
		self::unschedule();
	}

	/**
	 * The stored job state, read together with the cancel flag in one query.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function current(): ?array {
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array( self::OPTION, self::CANCEL, self::LOCK ) );
		}
		$job = get_option( self::OPTION, false );
		return is_array( $job ) && isset( $job['id'], $job['name'] ) ? $job : null;
	}

	/**
	 * The 409 error.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error(
			'perfdecay_busy',
			__( 'A job is already running.', 'performant-content-decay-alerts' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Schedule the job's next batch. The id and batch make each event unique.
	 *
	 * @param array<string, mixed> $job  The job state.
	 * @param int                  $time When to run.
	 */
	private static function schedule( array $job, int $time ): void {
		$args = array( $job['id'], (int) $job['batch'] );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $time, self::HOOK, $args, 'perfdecay' );
			return;
		}
		wp_schedule_single_event( $time, self::HOOK, $args );
	}

	/**
	 * Whether the job's next batch is scheduled.
	 *
	 * @param array<string, mixed> $job The job state.
	 */
	private static function is_scheduled( array $job ): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( self::HOOK, null, 'perfdecay' );
		}
		return false !== wp_next_scheduled( self::HOOK, array( $job['id'], (int) $job['batch'] ) );
	}

	/**
	 * Remove the job's pending batch.
	 */
	private static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, null, 'perfdecay' );
		}
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Uninstall: drop every Action Scheduler action of ours, finished ones too, and then the group.
	 * Action Scheduler has no call to delete a group, so that one row goes with a query.
	 */
	public static function purge_scheduled(): void {
		if ( ! class_exists( 'ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return;
		}
		$store = \ActionScheduler::store();
		do {
			$ids = $store->query_actions(
				array(
					'group'    => 'perfdecay',
					'per_page' => 100,
				)
			);
			foreach ( $ids as $action_id ) {
				$store->delete_action( $action_id );
			}
			// A delete that fails would repeat for ever: stop when a page cannot be emptied.
			$left = $ids ? $store->query_actions(
				array(
					'group'    => 'perfdecay',
					'per_page' => 100,
				)
			) : array();
		} while ( $left && $left !== $ids );
		if ( ! $left ) {
			self::delete_group();
		}
	}

	/**
	 * Delete our group's row from Action Scheduler's groups table, when it has one.
	 */
	private static function delete_group(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_groups';
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $table, array( 'slug' => 'perfdecay' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
