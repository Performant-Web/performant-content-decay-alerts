<?php
/**
 * Uninstall: every site of a network, in pages of 100 (SPEC §14); the list lives in Lifecycle::uninstall().
 *
 * @package Performant\ContentDecayAlerts
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin never ran on this server, so it created nothing.
if ( ! Performant\ContentDecayAlerts\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\ContentDecayAlerts\Autoloader::register( __DIR__ . '/src' );

if ( is_multisite() ) {
	Performant\ContentDecayAlerts\Lifecycle::each_site( array( Performant\ContentDecayAlerts\Lifecycle::class, 'uninstall' ) );
} else {
	Performant\ContentDecayAlerts\Lifecycle::uninstall();
}
