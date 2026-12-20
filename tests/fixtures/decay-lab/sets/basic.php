<?php
/**
 * Decay lab set `basic`: the eight pages of the SPEC §12 table.
 *
 * Each period is [ clicks, impressions, position ] or null (absent). Positions are the lab's own:
 * 4.25 everywhere, but 7.5 now for the two `shown-less` pages that have a current row.
 *
 * @package Performant\ContentDecayAlerts
 */

return array(
	'pages'    => array(
		'/guide-a/'  => array(
			'current'  => array( 61, 1500, 7.5 ),
			'previous' => array( 100, 2800, 4.25 ),
			'year'     => array( 120, 3000, 4.25 ),
		),
		'/guide-b/'  => array(
			'current'  => array( 62, 2450, 4.25 ),
			'previous' => array( 100, 2500, 4.25 ),
			'year'     => array( 120, 2500, 4.25 ),
		),
		'/seasonal/' => array(
			'current'  => array( 45, 900, 4.25 ),
			'previous' => array( 180, 3600, 4.25 ),
			'year'     => array( 50, 1000, 4.25 ),
		),
		'/new-post/' => array(
			'current'  => array( 24, 400, 7.5 ),
			'previous' => array( 50, 1000, 4.25 ),
			'year'     => null,
		),
		'/tiny/'     => array(
			'current'  => array( 1, 30, 4.25 ),
			'previous' => array( 9, 200, 4.25 ),
			'year'     => array( 8, 150, 4.25 ),
		),
		'/steady/'   => array(
			'current'  => array( 95, 2000, 4.25 ),
			'previous' => array( 100, 2100, 4.25 ),
			'year'     => array( 90, 1900, 4.25 ),
		),
		'/gone/'     => array(
			'current'  => null,
			'previous' => array( 40, 800, 4.25 ),
			'year'     => array( 60, 1200, 4.25 ),
		),
		'/growing/'  => array(
			'current'  => array( 500, 9000, 4.25 ),
			'previous' => array( 200, 4000, 4.25 ),
			'year'     => array( 100, 2000, 4.25 ),
		),
	),
	'expected' => array(
		'/guide-a/'  => array(
			'status' => 'declining',
			'lost'   => 59,
			'hint'   => 'shown-less',
		),
		'/guide-b/'  => array(
			'status' => 'slow',
			'lost'   => 58,
			'hint'   => 'clicked-less',
		),
		'/seasonal/' => array(
			'status' => 'dip',
			'lost'   => 0,
			'hint'   => null,
		),
		'/new-post/' => array(
			'status' => 'recent',
			'lost'   => 26,
			'hint'   => 'shown-less',
		),
		'/tiny/'     => array(
			'status' => 'low',
			'lost'   => 0,
			'hint'   => null,
		),
		'/steady/'   => array(
			'status' => 'steady',
			'lost'   => 0,
			'hint'   => null,
		),
		'/gone/'     => array(
			'status' => 'declining',
			'lost'   => 60,
			'hint'   => 'shown-less',
		),
		'/growing/'  => array(
			'status' => 'steady',
			'lost'   => 0,
			'hint'   => null,
		),
	),
);
