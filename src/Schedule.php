<?php
/**
 * The weekly check: the recurring event, its one retry, and the skip while busy (SPEC §8 F5, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Jobs\CheckJob;

/**
 * One hook carries both the weekly event and the retry (argument 'retry'), so wp_unschedule_hook() removes both.
 */
final class Schedule {

	/**
	 * Hook the weekly event.
	 */
	public static function register(): void {
		add_action( Lifecycle::CRON_HOOK, array( self::class, 'run' ), 10, 1 );
	}

	/**
	 * Switch the weekly check on. Returns false, and does nothing, when the site isn't connected.
	 */
	public static function switch_on(): bool {
		if ( 'connected' !== Status::connection() ) {
			return false;
		}
		update_option( 'perfdecay_weekly', 1, false );
		Status::update_state( array( 'weekly_on_at' => time() ) );
		self::schedule_recurring();
		return true;
	}

	/**
	 * Switch the weekly check, and with it the email, off; the event and any retry go.
	 */
	public static function switch_off(): void {
		update_option( 'perfdecay_weekly', 0, false );
		update_option( 'perfdecay_email', 0, false );
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
	}

	/**
	 * (Re)schedule the recurring event: seven days after the last finished check, or now.
	 */
	public static function schedule_recurring(): void {
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
		$last  = (int) ( Status::state()['last_finished_check_at'] ?? 0 );
		$first = $last + WEEK_IN_SECONDS;
		wp_schedule_event( $first > time() ? $first : time(), 'weekly', Lifecycle::CRON_HOOK );
	}

	/**
	 * The event fired.
	 *
	 * @param string $kind weekly, or retry for the single retry event.
	 */
	public static function run( $kind = 'weekly' ): void {
		$kind = 'retry' === $kind ? 'retry' : 'weekly';
		if ( ! get_option( 'perfdecay_weekly' ) || 'connected' !== Status::connection() ) {
			Events::record( 'weekly', 'off', 'skipped' );
			if ( ! get_option( 'perfdecay_weekly' ) ) {
				wp_unschedule_hook( Lifecycle::CRON_HOOK );
			}
			return;
		}
		if ( null !== Jobs::status() ) {
			Events::record( 'weekly', 'skipped-busy', 'skipped' );
			if ( 'weekly' === $kind ) {
				self::schedule_retry();
			}
			return;
		}
		CheckJob::start( $kind );
	}

	/**
	 * A weekly check ended: when it stopped for quota or unreachable, try once more.
	 *
	 * @param string $trigger The check's trigger.
	 * @param string $result  finished or the stop reason.
	 */
	public static function after_check( string $trigger, string $result ): void {
		if ( 'weekly' === $trigger && in_array( $result, array( 'quota', 'unreachable' ), true ) ) {
			self::schedule_retry();
		}
	}

	/**
	 * One retry an hour later, at most once a week.
	 */
	private static function schedule_retry(): void {
		$week = wp_date( 'o-W' );
		if ( Status::state()['retry_used_week'] === $week ) {
			return;
		}
		Status::update_state( array( 'retry_used_week' => $week ) );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, Lifecycle::CRON_HOOK, array( 'retry' ) );
	}
}
