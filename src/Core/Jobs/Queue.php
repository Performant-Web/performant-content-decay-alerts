<?php
/**
 * Where a job's next batch waits: Action Scheduler when it is loaded, otherwise WP-Cron (CORE C5).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Core\Jobs;

/**
 * Schedules, finds and removes batch events, and empties our Action Scheduler group on uninstall.
 */
final class Queue {

	public const GROUP = 'perfdecay';

	private const PAGE = 100;

	/**
	 * Schedule one event. The args make each event unique.
	 *
	 * @param string            $hook The batch action.
	 * @param array<int, mixed> $args The event's arguments.
	 * @param int               $time When to run.
	 * @phpstan-param list<mixed> $args
	 */
	public static function schedule( string $hook, array $args, int $time ): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $time, $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( $time, $hook, $args );
	}

	/**
	 * Whether an event is scheduled: any of ours on Action Scheduler, the one with these args on WP-Cron.
	 *
	 * @param string            $hook The batch action.
	 * @param array<int, mixed> $args The event's arguments.
	 * @phpstan-param list<mixed> $args
	 */
	public static function is_scheduled( string $hook, array $args ): bool {
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( $hook, null, self::GROUP );
		}
		return false !== wp_next_scheduled( $hook, $args );
	}

	/**
	 * Remove every pending event of the hook.
	 *
	 * @param string $hook The batch action.
	 */
	public static function unschedule( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, null, self::GROUP );
		}
		wp_unschedule_hook( $hook );
	}

	/**
	 * Uninstall: drop every Action Scheduler action of ours, finished ones too, and then the group.
	 * Action Scheduler has no call to delete a group, so that one row goes with a query.
	 */
	public static function purge(): void {
		if ( ! class_exists( 'ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return;
		}
		$store = \ActionScheduler::store();
		$query = array(
			'group'    => self::GROUP,
			'per_page' => self::PAGE,
		);
		do {
			$ids = $store->query_actions( $query );
			foreach ( $ids as $action_id ) {
				$store->delete_action( $action_id );
			}
			// A delete that fails would repeat for ever: stop when a page cannot be emptied.
			$left = $ids ? $store->query_actions( $query ) : array();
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
			$wpdb->delete( $table, array( 'slug' => self::GROUP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}
