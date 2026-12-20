import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// The screen's main flow (SPEC §8 F4): the seeded `basic` report, the Losing clicks rows in order, then All pages and a search.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

test.describe( 'Content Decay screen', () => {
	test.beforeAll( () => {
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
	} );
} );
