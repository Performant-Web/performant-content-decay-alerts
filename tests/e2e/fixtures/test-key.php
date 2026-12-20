<?php
/**
 * Prints a test service-account key (test-only, SPEC §12): wp eval-file, so no complete key is committed.
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Tests\TestKey;

require_once WP_PLUGIN_DIR . '/performant-content-decay-alerts/tests/fixtures/google/TestKey.php';

echo TestKey::json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A test fixture on the CLI.
