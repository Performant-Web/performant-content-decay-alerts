import { createHash } from 'node:crypto';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { submitLoginForm } from './utils/login';
import { testsCli, wpCli } from './utils/debug-log';

// F7: a subscriber or a logged-out request gets 403 or 401 from the screen and every route (SPEC §12).
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const BASE = '/wp-json/performant-decay/v1';
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file ${ PLUGIN_DIR }/tests/fixtures/seed-report.php ${ set }` );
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
const WRONG_NONCE = '0123456789';

// A hash of what the plugin stores (its options and its pages table), so a failure never prints the Google key.
// wpCli() returns empty output when WP-CLI fails, so both reads are checked before they are hashed.
function storedState(): string {
	const options = wpCli( "option list --search='perfdecay_*' --format=json" ).trim();
	const pages = wpCli(
		`eval 'echo $GLOBALS["wpdb"]->get_var("SELECT COUNT(*) FROM " . $GLOBALS["wpdb"]->prefix . "perfdecay_pages");'`
	).trim();
	expect( options.startsWith( '[' ) && options !== '[]', 'perfdecay_* options were read' ).toBe( true );
	expect( pages, 'pages row count was read' ).toMatch( /^\d+$/ );
	return createHash( 'sha256' ).update( options + '|' + pages ).digest( 'hex' );
}

test.describe( 'Permissions', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'wp user create perm_sub perm_sub@example.com --role=subscriber --user_pass=password || true' );
	} );

	test( 'a subscriber gets no screen, no menu entry and 403 from every route', async ( { browser, baseURL } ) => {
		const context = await browser.newContext( { baseURL, storageState: undefined } );
		try {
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
		} finally {
			await context.close();
		}
	} );

	test( 'a request with no cookie gets 401 from every route', async ( { playwright, baseURL } ) => {
		const anon = await playwright.request.newContext( { baseURL } );
		try {
			for ( const [ method, path ] of ROUTES ) {
				const response = await anon.fetch( `${ BASE }${ path }`, { method, data: BODY } );
				expect( response.status(), `${ method } ${ path }` ).toBe( 401 );
			}
		} finally {
			await anon.dispose();
		}
	} );

	test( 'an administrator with no nonce or a wrong nonce gets 401 or 403 from every route and stores nothing', async ( { browser, baseURL } ) => {
		// storedState() needs something to read: seed the basic report, and clear it whatever happens.
		seed( 'basic' );
		const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		try {
			const page = await context.newPage();
			await submitLoginForm( page, process.env.WP_USERNAME ?? 'admin', process.env.WP_PASSWORD ?? 'password' );
			const before = storedState();

			for ( const [ method, path ] of ROUTES ) {
				const missing = await page.request.fetch( `${ BASE }${ path }`, { method, data: BODY } );
				expect( missing.status(), `${ method } ${ path } with no nonce` ).toBe( 401 );
				const wrong = await page.request.fetch( `${ BASE }${ path }`, { method, headers: { 'X-WP-Nonce': WRONG_NONCE }, data: BODY } );
				expect( wrong.status(), `${ method } ${ path } with a wrong nonce` ).toBe( 403 );
			}
			expect( storedState() ).toBe( before );
		} finally {
			await context.close();
			seed( 'clear' );
		}
	} );
} );
