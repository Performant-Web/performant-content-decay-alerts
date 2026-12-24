<?php
/**
 * Records Action Scheduler's unschedule call for LifecycleTest, for a test site where Action Scheduler is not loaded.
 *
 * @package Performant\ContentDecayAlerts
 */

// The global namespace on purpose: Queue calls the function unqualified, so only a global one is found.
if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
	function as_unschedule_all_actions( $hook, $args = null, $group = '' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Action Scheduler's name, on purpose.
		$GLOBALS['perfdecay_as_calls'][] = array( $hook, $args, $group );
	}
}
