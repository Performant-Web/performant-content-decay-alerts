import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F8's main flow (SPEC §8): two checks on the lab, two rows on the History tab, newest first.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts/tests/e2e/fixtures';
const BATCH = `wp eval '$j = \\Performant\\ContentDecayAlerts\\Core\\Jobs::status(); if ( ! $j ) { echo "idle"; } else { \\Performant\\ContentDecayAlerts\\Core\\Jobs::run_batch( $j["id"], $j["batch"] ); }'`;

function runBatches(): void {
	for ( let i = 0; i < 40; i++ ) {
		if ( testsCli( BATCH ).includes( 'idle' ) ) {
			return;
		}
	}
}

test.describe( 'History tab', () => {
	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perfdecay-lab.php wp-content/perfdecay-lab.jsonl; wp option delete perfdecay_lab_sites perfdecay_lab_set perfdecay_google_key perfdecay_google_property perfdecay_job perfdecay_report; wp eval "\\Performant\\ContentDecayAlerts\\Core\\Jobs::stop_all();"' );
	} );

	test( 'lists each check, newest first', async ( { page } ) => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/decay-lab-loader.php wp-content/mu-plugins/perfdecay-lab.php && wp option delete perfdecay_report && wp option update perfdecay_lab_sites domain && wp option update perfdecay_lab_set basic` );
		const key = testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` );
		await page.goto( SCREEN + '&tab=connection' );
		await page.getByLabel( 'Service account key (JSON)' ).fill( key );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfdecay-connection' ) ).toContainText( /Connected as/ );

		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '#perfdecay-progress' ) ).toBeVisible();
		runBatches();
		await page.goto( SCREEN + '&tab=history' );
		const rows = page.locator( 'table.perfdecay-history tbody tr' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first().locator( 'td' ).nth( 3 ) ).toHaveText( '4' );
		await expect( rows.first().locator( 'td' ).nth( 4 ) ).toHaveText( '—' );

		testsCli( 'wp option update perfdecay_lab_set basic-2' );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '#perfdecay-progress' ) ).toBeVisible();
		runBatches();
		await page.goto( SCREEN + '&tab=history' );
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.first().locator( 'td' ).nth( 3 ) ).toHaveText( '5' );
		await expect( rows.first().locator( 'td' ).nth( 4 ) ).toHaveText( '+1' );
	} );
} );
