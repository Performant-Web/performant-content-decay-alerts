<?php
/**
 * Decay lab set `site-wide`: every `basic` page's current clicks halved, rounded down (392 against 779).
 *
 * @package Performant\ContentDecayAlerts
 */

$perfdecay_set = require __DIR__ . '/basic.php';

foreach ( $perfdecay_set['pages'] as $perfdecay_path => $perfdecay_periods ) {
	if ( null !== $perfdecay_periods['current'] ) {
		$perfdecay_set['pages'][ $perfdecay_path ]['current'][0] = intdiv( $perfdecay_periods['current'][0], 2 );
	}
}

return array( 'pages' => $perfdecay_set['pages'] );
