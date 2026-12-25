import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F2's main flow (SPEC §8): paste the test key, Save key, connected, no key in the page, Disconnect; then a site Google can't see.
const TAB = '/wp-admin/tools.php?page=performant-content-decay-alerts&tab=connection';
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts/tests/e2e/fixtures';
// The setup steps are the first list; the export upload (#perfdecay-import) has its own.
const STEPS = '.perfdecay-connection > ol > li';
const MESSAGE = /can't see/i;

function lab( on: boolean, sites = 'domain' ): void {
	if ( on ) {
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/decay-lab-loader.php wp-content/mu-plugins/perfdecay-lab.php && wp option update perfdecay_lab_sites ${ sites }` );
	} else {
		testsCli( 'rm -f wp-content/mu-plugins/perfdecay-lab.php wp-content/perfdecay-lab.jsonl; wp option delete perfdecay_lab_sites; wp option delete perfdecay_google_key perfdecay_google_property' );
	}
}

test.describe( 'Connection tab', () => {
	test.afterAll( () => lab( false ) );

	test( 'connects with a pasted key, never shows it, and disconnects', async ( { page } ) => {
		lab( true );
		const key = testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` );
		await page.goto( TAB );
		await expect( page.locator( STEPS ) ).toHaveCount( 5 );
		await page.getByLabel( 'Service account key (JSON)' ).fill( key );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfdecay-connection' ) ).toContainText( /Connected as decay-lab@decay-lab\.iam\.gserviceaccount\.com to sc-domain:/ );
		expect( await page.content() ).not.toContain( 'PRIVATE KEY' );

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( page.locator( STEPS ) ).toHaveCount( 5 );
	} );

	test( 'a site Google cannot see shows the key saved state', async ( { page } ) => {
		lab( true, 'none' );
		const key = testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` );
		await page.goto( TAB );
		await page.getByLabel( 'Service account key (JSON)' ).fill( key );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfdecay-connection' ) ).toContainText( 'Key saved for decay-lab@decay-lab.iam.gserviceaccount.com' );
		await expect( page.locator( '#perfdecay-message' ) ).toContainText( MESSAGE );
		await expect( page.getByRole( 'button', { name: 'Retry' } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Disconnect' } ) ).toBeVisible();
	} );
} );
