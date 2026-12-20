import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F5's main flow (SPEC §8): the weekly switch schedules the event, the email switch follows it, switching weekly off clears both.
const TAB = '/wp-admin/tools.php?page=performant-content-decay-alerts&tab=connection';
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts/tests/e2e/fixtures';

test.describe( 'Switches', () => {
	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perfdecay-lab.php wp-content/perfdecay-lab.jsonl; wp option delete perfdecay_lab_sites perfdecay_google_key perfdecay_google_property perfdecay_weekly perfdecay_email; wp cron event delete perfdecay_weekly_check || true' );
	} );

	test( 'weekly schedules the event, email needs it, unticking clears both', async ( { page } ) => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/decay-lab-loader.php wp-content/mu-plugins/perfdecay-lab.php && wp option update perfdecay_lab_sites domain` );
		const key = testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` );
		await page.goto( TAB );
		await page.getByLabel( 'Service account key (JSON)' ).fill( key );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfdecay-connection' ) ).toContainText( /Connected as/ );

		const weekly = page.getByLabel( 'Check every week' );
		const email = page.getByLabel( 'Email me when pages start losing clicks' );
		await expect( email ).toBeDisabled();
		await weekly.check();
		await expect( email ).toBeEnabled();
		expect( testsCli( 'wp cron event list --format=csv' ) ).toContain( 'perfdecay_weekly_check' );
		await email.check();
		await expect( email ).toBeChecked();
		await weekly.uncheck();
		await expect( weekly ).not.toBeChecked();
		await expect( email ).not.toBeChecked();
		expect( testsCli( 'wp cron event list --format=csv' ) ).not.toContain( 'perfdecay_weekly_check' );
	} );
} );
