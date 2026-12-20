<?php
/**
 * Decay lab set `large`: 1,200 pages, 10 clicks and 100 impressions in every period (all steady).
 *
 * @package Performant\ContentDecayAlerts
 */

$perfdecay_pages = array();
for ( $perfdecay_i = 1; $perfdecay_i <= 1200; $perfdecay_i++ ) {
	$perfdecay_row = array( 10, 100, 4.25 );

	$perfdecay_pages[ sprintf( '/p/%04d/', $perfdecay_i ) ] = array(
		'current'  => $perfdecay_row,
		'previous' => $perfdecay_row,
		'year'     => $perfdecay_row,
	);
}

return array( 'pages' => $perfdecay_pages );
