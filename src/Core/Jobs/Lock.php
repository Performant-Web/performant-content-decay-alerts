<?php
/**
 * The per-job lock: one batch at a time, and a lock from a killed batch is taken over (CORE C5).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Core\Jobs;

use Performant\ContentDecayAlerts\Core\Jobs;

/**
 * The lock is the option Jobs::LOCK holding the time it was taken.
 * It stays live for the job's time limit plus a minute's grace.
 */
final class Lock {

	private const GRACE = 60;

	/**
	 * Take the lock; a lock from a killed batch is taken over.
	 *
	 * @param int $time_limit The job's time limit in seconds.
	 */
	public static function take( int $time_limit ): bool {
		if ( add_option( Jobs::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( self::is_live( $time_limit ) ) {
			return false;
		}
		delete_option( Jobs::LOCK );
		return (bool) add_option( Jobs::LOCK, time(), '', false );
	}

	/**
	 * Release the lock with one query (delete_option() would read the row first).
	 */
	public static function release(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => Jobs::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( Jobs::LOCK, 'options' );
	}

	/**
	 * Whether a lock exists and is younger than the time limit plus a minute.
	 *
	 * @param int $time_limit The job's time limit in seconds.
	 */
	public static function is_live( int $time_limit ): bool {
		$taken = get_option( Jobs::LOCK, false );
		return false !== $taken && self::expiry( $time_limit ) > time();
	}

	/**
	 * When the current lock stops counting as live.
	 *
	 * @param int $time_limit The job's time limit in seconds.
	 */
	public static function expiry( int $time_limit ): int {
		return (int) get_option( Jobs::LOCK, time() ) + $time_limit + self::GRACE;
	}
}
