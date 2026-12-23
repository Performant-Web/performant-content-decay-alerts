<?php
/**
 * The job runner: one job at a time, in time-limited batches, with progress, Cancel and resume (CORE C5, SPEC §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Core;

use Performant\ContentDecayAlerts\Core\Jobs\Lock;
use Performant\ContentDecayAlerts\Core\Jobs\Queue;

/**
 * Knows nothing about Google, pages or files: a job's own callbacks do the work and the clean-up.
 * Runs on Action Scheduler when it is loaded, otherwise on WP-Cron (Jobs\Queue); one batch at a time (Jobs\Lock).
 */
final class Jobs {

	public const HOOK   = 'perfdecay_job_batch';
	public const OPTION = 'perfdecay_job';
	public const LOCK   = 'perfdecay_job_lock';
	public const CANCEL = 'perfdecay_job_cancel';

	private const DEFAULT_TIME_LIMIT = 20;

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
		Queue::schedule( self::HOOK, self::event_args( $job ), time() );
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
		if ( ! Queue::is_scheduled( self::HOOK, self::event_args( $job ) ) && ! Lock::is_live( self::time_limit( $job ) ) ) {
			Queue::schedule( self::HOOK, self::event_args( $job ), time() );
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
			Queue::schedule( self::HOOK, self::event_args( $job ), Lock::expiry( self::time_limit( $job ) ) );
		} elseif ( 'more' === $step['state'] ) {
			Queue::schedule( self::HOOK, self::event_args( $step['job'] ), time() );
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
		Queue::unschedule( self::HOOK );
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
		if ( null !== $job ) {
			self::cleanup( $job, 'deactivated' );
			self::end();
		}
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
		if ( ! Lock::take( self::time_limit( $job ) ) ) {
			return $out;
		}
		try {
			if ( false !== get_option( self::CANCEL, false ) ) {
				self::cleanup( $job, 'cancelled' );
				self::end();
				return array_merge( $out, array( 'state' => 'cancelled', 'result' => 'cancelled' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			}
			return self::call_batch( $job, $out );
		} catch ( \Throwable $e ) {
			Events::record( 'job', 'exception', 'failed', array( 'job' => $job['name'] ) );
			self::cleanup( $job, 'crashed' );
			self::end();
			return array_merge( $out, array( 'state' => 'crashed', 'result' => 'crashed' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		} finally {
			Lock::release();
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
			self::end();
			return array_merge( $out, array( 'state' => 'crashed', 'result' => 'crashed' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		}
		$deadline = microtime( true ) + self::time_limit( $job );
		$res      = call_user_func( $def['batch'], $job['cursor'], $job['args'], $deadline );

		$job['cursor']   = (array) ( $res['cursor'] ?? array() );
		$job['progress'] = (array) ( $res['progress'] ?? array() );
		++$job['batch'];
		$out['progress'] = $job['progress'];

		if ( ! empty( $res['done'] ) ) {
			self::end();
			return array_merge( $out, array( 'state' => 'done', 'result' => (string) ( $res['result'] ?? '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		}
		update_option( self::OPTION, $job, false );
		return array_merge( $out, array( 'state' => 'more', 'job' => $job ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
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
	 */
	private static function end(): void {
		delete_option( self::OPTION );
		delete_option( self::CANCEL );
		delete_option( self::LOCK );
		Queue::unschedule( self::HOOK );
	}

	/**
	 * The stored job state, read together with the cancel flag in one query.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function current(): ?array {
		wp_prime_option_caches( array( self::OPTION, self::CANCEL, self::LOCK ) );
		$job = get_option( self::OPTION, false );
		return is_array( $job ) && isset( $job['id'], $job['name'] ) ? $job : null;
	}

	/**
	 * The 409 error.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error( 'perfdecay_busy', __( 'A job is already running.', 'performant-content-decay-alerts' ), array( 'status' => 409 ) );
	}

	/**
	 * The arguments of the job's next batch event. The id and batch make each event unique.
	 *
	 * @param array<string, mixed> $job The job state.
	 * @return list<mixed>
	 */
	private static function event_args( array $job ): array {
		return array( $job['id'], (int) $job['batch'] );
	}
}
