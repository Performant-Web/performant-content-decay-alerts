import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// The screen's main flow (SPEC §8 F4): the seeded `basic` report, the Losing clicks rows in order, then All pages and a search.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

test.describe( 'Content Decay screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The seed calls the plugin's classes, so the plugin must be active first (#163).
		await setPluginStatus( requestUtils, 'active' );
		seed( 'basic' );
	} );
	test.afterAll( () => {
		seed( 'clear' );
	} );

	test( 'lists the pages losing clicks and searches all pages', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 4 );
		for ( const [ i, path ] of [ '/gone/', '/guide-a/', '/guide-b/', '/new-post/' ].entries() ) {
			await expect( rows.nth( i ) ).toContainText( path );
		}
		await page.locator( 'a.nav-tab', { hasText: 'All pages' } ).click();
		await page.getByLabel( 'Search URLs' ).fill( 'guide' );
		await page.getByRole( 'button', { name: 'Search URLs' } ).click();
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );

		await page.context().grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
		await page.getByText( 'Copy diagnostics', { exact: true } ).click();
		await page.getByRole( 'button', { name: 'Copy to clipboard' } ).click();
		await expect( page.getByRole( 'status' ).filter( { hasText: 'Copied.' } ) ).toBeVisible();
		const copied = await page.evaluate( () => navigator.clipboard.readText() );
		expect( copied ).toBe( await page.locator( '#perfdecay-diagnostics' ).inputValue() );
	} );
} );
