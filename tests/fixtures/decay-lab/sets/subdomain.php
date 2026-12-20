<?php
/**
 * Decay lab set `subdomain`: `basic` plus one page on another host, given as a full URL.
 *
 * @package Performant\ContentDecayAlerts
 */

$perfdecay_set  = require __DIR__ . '/basic.php';
$perfdecay_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$perfdecay_row  = array( 20, 200, 4.25 );

$perfdecay_set['pages'][ 'https://shop.' . $perfdecay_host . '/x' ] = array(
	'current'  => $perfdecay_row,
	'previous' => $perfdecay_row,
	'year'     => $perfdecay_row,
);

return $perfdecay_set;
