<?php
/**
 * Test-only mail recorder (tests/e2e/org/no-email.spec.ts, SPEC §6.6).
 * tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it, and its log,
 * afterwards. On `pre_wp_mail` it notes each wp_mail() call's recipient and subject to
 * wp-content/perfdecay-mail.jsonl, one JSON object per line, and returns true so nothing is sent.
 *
 * @package Performant\ContentDecayAlerts
 */

add_filter(
	'pre_wp_mail',
	static function ( $preempt, $atts ) {
		$line = array(
			'to'      => is_array( $atts['to'] ?? null ) ? implode( ', ', $atts['to'] ) : (string) ( $atts['to'] ?? '' ),
			'subject' => (string) ( $atts['subject'] ?? '' ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfdecay-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return true;
	},
	PHP_INT_MAX,
	2
);
