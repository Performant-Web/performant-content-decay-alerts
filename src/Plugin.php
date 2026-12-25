<?php
/**
 * Plugin entry point.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Core\Jobs::register_runner();
		Jobs\CheckJob::register();
		Jobs\ImportJob::register();
		Schedule::register();
		Rest::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
		if ( is_admin() ) {
			Admin\Screen::register();
			Admin\Download::register();
			add_filter( 'debug_information', array( Status::class, 'site_health' ) );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfdecay_loaded' );
	}
}
