import { readFileSync } from 'fs';
import { join } from 'path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// F6/F7's main flow (SPEC §8): with no key, upload the lab's two-period export and read the list; a one-period file is refused.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const EXPORTS = join( __dirname, '../fixtures/decay-lab/exports' );

const BATCH = `wp eval '$j = \\Performant\\ContentDecayAlerts\\Core\\Jobs::status(); if ( ! $j ) { echo "idle"; } else { \\Performant\\ContentDecayAlerts\\Core\\Jobs::run_batch( $j["id"], $j["batch"] ); }'`;

function runBatches(): void {
	for ( let i = 0; i < 40; i++ ) {
		if ( testsCli( BATCH ).includes( 'idle' ) ) {
			return;
		}
	}
}

function exportFile( name: string, home: string ) {
	const text = readFileSync( join( EXPORTS, name ), 'utf8' ).replace( /\{home\}/g, home );
	return { name, mimeType: 'text/csv', buffer: Buffer.from( text ) };
}

test.describe( 'Import an export', () => {
	test.afterAll( () => {
		testsCli( 'wp option delete perfdecay_job perfdecay_report; wp eval "\\Performant\\ContentDecayAlerts\\Core\\Jobs::stop_all();"' );
	} );

	test( 'builds the list from an export and refuses a one-period file', async ( { page } ) => {
		testsCli( 'wp option delete perfdecay_google_key perfdecay_google_property perfdecay_job' );
		const home = testsCli( 'wp option get home' ).trim().replace( /\/$/, '' );
		await page.goto( SCREEN + '&tab=connection' );
		await page.getByLabel( /Pages file/ ).setInputFiles( exportFile( 'export-previous.csv', home ) );
		await page.getByLabel( 'the period just before' ).check();
		await page.getByRole( 'button', { name: 'Upload and build the report' } ).click();
		await expect( page.locator( '#perfdecay-progress' ) ).toBeVisible();
		runBatches();
		await page.goto( SCREEN );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 4 );
		for ( const [ i, path ] of [ '/seasonal/', '/gone/', '/guide-a/', '/new-post/' ].entries() ) {
			await expect( rows.nth( i ) ).toContainText( path );
		}
		await expect( page.getByText( /From the export you uploaded on/ ) ).toBeVisible();

		await page.goto( SCREEN + '&tab=connection' );
		await page.getByLabel( /Pages file/ ).setInputFiles( exportFile( 'one-period.csv', home ) );
		await page.getByLabel( 'the period just before' ).check();
		await page.getByRole( 'button', { name: 'Upload and build the report' } ).click();
		await expect( page.locator( '#perfdecay-notice' ) ).toContainText( 'This file has one period' );
	} );
} );
