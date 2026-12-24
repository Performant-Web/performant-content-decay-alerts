import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F3/F4/F7's main flow (SPEC §8): Check now on the lab's `basic` set, the list in order with 4 requests,
// Ignore, Stop ignoring. The batches are driven by WP-CLI: the sandbox's loopback to wp-cron.php isn't guaranteed.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts/tests/e2e/fixtures';

function labRequests(): number {
	const log = testsCli( 'cat wp-content/perfdecay-lab.jsonl 2>/dev/null || true' );
	return ( log.match( /searchAnalytics\\?\/query/g ) ?? [] ).length;
}

// One batch of the running job per call, through WP-CLI. The scheduler (cron or Action Scheduler) is
// proven in Core/JobsTest; here only the check's own batches matter.
const BATCH = `wp eval '$j = \\Performant\\ContentDecayAlerts\\Core\\Jobs::status(); if ( ! $j ) { echo "idle"; } else { \\Performant\\ContentDecayAlerts\\Core\\Jobs::run_batch( $j["id"], $j["batch"] ); }'`;

function runOneBatch(): void {
	testsCli( BATCH );
}

function runBatches(): void {
	for ( let i = 0; i < 40; i++ ) {
		if ( testsCli( BATCH ).includes( 'idle' ) ) {
			return;
		}
	}
}

test.describe( 'Check now', () => {
	test.afterAll( () => {
		testsCli( 'rm -f wp-content/mu-plugins/perfdecay-lab.php wp-content/perfdecay-lab.jsonl; wp option delete perfdecay_lab_sites perfdecay_google_key perfdecay_google_property perfdecay_job; wp eval "\\Performant\\ContentDecayAlerts\\Core\\Jobs::stop_all();"' );
	} );

	test( 'checks, lists the losing pages, ignores and stops ignoring', async ( { page } ) => {
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/decay-lab-loader.php wp-content/mu-plugins/perfdecay-lab.php && rm -f wp-content/perfdecay-lab.jsonl && wp option update perfdecay_lab_sites domain` );
		const key = testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` );
		await page.goto( SCREEN + '&tab=connection' );
		await page.getByLabel( 'Service account key (JSON)' ).fill( key );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfdecay-connection' ) ).toContainText( /Connected as/ );
		const before = labRequests();

		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '#perfdecay-progress' ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Cancel' } ) ).toBeVisible();
		runBatches();
		await page.goto( SCREEN );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 4 );
		for ( const [ i, path ] of [ '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ].entries() ) {
			await expect( rows.nth( i ) ).toContainText( path );
		}
		expect( labRequests() - before ).toBe( 4 );

		await rows.filter( { hasText: '/gone/' } ).getByRole( 'button', { name: 'Ignore', exact: true } ).click();
		await expect( rows ).toHaveCount( 3 );
		await expect( page.locator( '.notice-success' ) ).toContainText( '3' );

		await page.goto( SCREEN + '&tab=all&status=ignored' );
		await page.getByRole( 'button', { name: 'Stop ignoring' } ).click();
		await expect( page.locator( 'table.wp-list-table' ) ).toContainText( 'No pages match' );
		await page.goto( SCREEN );
		await expect( rows.filter( { hasText: '/gone/' } ) ).toContainText( 'Losing clicks' );
		expect( labRequests() - before ).toBe( 4 );
	} );

	test( 'Cancel stops a running check and keeps the previous report', async ( { page } ) => {
		await page.goto( SCREEN );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 4 );
		const previous = await rows.allTextContents();

		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.getByRole( 'button', { name: 'Cancel', exact: true } ) ).toBeVisible();
		runOneBatch();
		await page.getByRole( 'button', { name: 'Cancel', exact: true } ).click();
		// Cancel only flags the job; the next batch stops it (Jobs::cancel), so the line reads Cancelling until then.
		await expect( page.locator( '#perfdecay-progress' ) ).toContainText( 'Cancelling' );
		runOneBatch();
		await page.goto( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Check now' } ) ).toBeVisible();
		expect( testsCli( 'wp eval \'echo \\Performant\\ContentDecayAlerts\\Core\\Jobs::status() ? "running" : "idle";\'' ) ).toContain( 'idle' );

		await expect( rows ).toHaveCount( 4 );
		expect( await rows.allTextContents() ).toEqual( previous );
	} );
} );
