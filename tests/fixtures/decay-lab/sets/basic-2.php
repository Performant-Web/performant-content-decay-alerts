<?php
/**
 * Decay lab set `basic-2`: `basic`, with `/steady/` at 50 current clicks (declining, lost 40).
 *
 * @package Performant\ContentDecayAlerts
 */

$perfdecay_set = require __DIR__ . '/basic.php';

$perfdecay_set['pages']['/steady/']['current'] = array( 50, 2000, 4.25 );
$perfdecay_set['expected']['/steady/']         = array(
	'status' => 'declining',
	'lost'   => 40,
	'hint'   => null,
);

return $perfdecay_set;
