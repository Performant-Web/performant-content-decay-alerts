import { readFileSync } from 'fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// The Download CSV button's main flow (SPEC §8 F9): the seeded `basic` report, the Losing clicks file, then All pages with the dip filter.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

async function lines( download: import( '@playwright/test' ).Download ): Promise< string[] > {
	const text = readFileSync( ( await download.path() ) as string, 'utf8' );
	return text.replace( /^﻿/, '' ).split( '\n' ).filter( Boolean );
}

test.describe( 'Download CSV', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The seed calls the plugin's classes, so the plugin must be active first (#163).
		await setPluginStatus( requestUtils, 'active' );
		seed( 'basic' );
	} );
	test.afterAll( () => {
		seed( 'clear' );
	} );

	test( 'downloads the losing pages and a filtered list', async ( { page } ) => {
		await page.goto( SCREEN );
		const [ losing ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'link', { name: 'Download CSV' } ).first().click() ] );
		expect( losing.suggestedFilename() ).toMatch( /^content-decay-.+-\d{4}-\d{2}-\d{2}\.csv$/ );
		expect( await lines( losing ) ).toHaveLength( 5 );

		await page.goto( SCREEN + '&tab=all&status=dip' );
		const [ dip ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'link', { name: 'Download CSV' } ).first().click() ] );
		expect( await lines( dip ) ).toHaveLength( 2 );
	} );
} );
