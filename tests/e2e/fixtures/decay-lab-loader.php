<?php
/**
 * Must-use loader for the decay lab (test-only, SPEC §12). A Playwright spec copies it into the tests
 * site's wp-content/mu-plugins and removes it afterwards, with wp-content/perfdecay-lab.jsonl.
 *
 * Serves the set named by the option perfdecay_lab_set (default basic) and appends each answered request
 * to wp-content/perfdecay-lab.jsonl as a JSON line.
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Tests\DecayLab;

require WP_PLUGIN_DIR . '/performant-content-decay-alerts/tests/fixtures/decay-lab/DecayLab.php';

add_action(
	'muplugins_loaded',
	static function () {
		DecayLab::start(
			(string) get_option( 'perfdecay_lab_set', 'basic' ),
			static function ( array $request ) {
				file_put_contents( WP_CONTENT_DIR . '/perfdecay-lab.jsonl', wp_json_encode( $request ) . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		);
		DecayLab::token( (string) get_option( 'perfdecay_lab_token', 'issued' ) );
		DecayLab::sites( (string) get_option( 'perfdecay_lab_sites', 'domain' ) );
	}
);
