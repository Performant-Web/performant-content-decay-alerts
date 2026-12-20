<?php
/**
 * Plugin Name:       Performant Content Decay Alerts
 * Description:       See which pages are losing clicks in Google Search, and which to refresh first. A weekly list from your own Search Console. No account.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-content-decay-alerts
 *
 * @package Performant\ContentDecayAlerts
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFDECAY_VERSION', '0.1.0' );
define( 'PERFDECAY_FILE', __FILE__ );
define( 'PERFDECAY_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\ContentDecayAlerts\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\ContentDecayAlerts\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\ContentDecayAlerts\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\ContentDecayAlerts\Plugin::class, 'boot' ) );

register_activation_hook( __FILE__, array( Performant\ContentDecayAlerts\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\ContentDecayAlerts\Lifecycle::class, 'deactivate' ) );
