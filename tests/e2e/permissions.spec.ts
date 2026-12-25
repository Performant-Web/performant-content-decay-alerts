import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { testsCli } from './utils/debug-log';

// F7: a subscriber or a logged-out request gets 403 or 401 from the screen and every route (SPEC §12).
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const BASE = '/wp-json/performant-decay/v1';
const ROUTES: Array< [ string, string ] > = [
	[ 'POST', '/google/key' ],
	[ 'DELETE', '/google/key' ],
	[ 'GET', '/google/properties' ],
	[ 'POST', '/google/property' ],
	[ 'POST', '/check' ],
	[ 'POST', '/import' ],
	[ 'POST', '/check/cancel' ],
	[ 'GET', '/status' ],
	[ 'POST', '/settings' ],
	[ 'POST', '/pages/ignore' ],
];

const BODY = { key: 'x', siteUrl: 'x', ids: [ 1 ], ignored: true, compared_with: 'previous' };

test.describe( 'Permissions', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'wp user create perm_sub perm_sub@example.com --role=subscriber --user_pass=password || true' );
	} );

	test( 'a subscriber gets no screen, no menu entry and 403 from every route', async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: undefined } );
		const page = await context.newPage();
		await page.goto( '/wp-login.php' );
		await page.waitForFunction( () => [ 'user_login', 'user_pass' ].includes( document.activeElement?.id ?? '' ) );
		await page.locator( '#user_login' ).fill( 'perm_sub' );
		await page.locator( '#user_pass' ).fill( 'password' );
		await Promise.all( [ page.waitForNavigation( { waitUntil: 'domcontentloaded' } ), page.locator( '#wp-submit' ).click( { noWaitAfter: true } ) ] );

		expect( ( await page.goto( SCREEN ) )?.status() ).toBe( 403 );
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#adminmenu' ) ).not.toContainText( 'Content Decay' );

		const nonce = await ( await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
		for ( const [ method, path ] of ROUTES ) {
			const response = await page.request.fetch( `${ BASE }${ path }`, { method, headers: { 'X-WP-Nonce': nonce }, data: BODY } );
			expect( response.status(), `${ method } ${ path }` ).toBe( 403 );
		}
		await context.close();
	} );

	test( 'a request with no cookie gets 401 from every route', async ( { playwright, baseURL } ) => {
		const anon = await playwright.request.newContext( { baseURL } );
		for ( const [ method, path ] of ROUTES ) {
			const response = await anon.fetch( `${ BASE }${ path }`, { method, data: BODY } );
			expect( response.status(), `${ method } ${ path }` ).toBe( 401 );
		}
		await anon.dispose();
	} );
} );
