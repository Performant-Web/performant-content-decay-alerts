import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { testsCli } from '../utils/debug-log';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
// The first entry is WordPress's own index of our namespace: the probe lists it because it matches by prefix.
// The refusals for the REST routes are in tests/e2e/permissions.spec.ts (a subscriber 403, no cookie 401);
// the admin-post refusals are below.
const REST: string[] = [
	'/performant-decay/v1',
	'/performant-decay/v1/google/key',
	'/performant-decay/v1/google/properties',
	'/performant-decay/v1/google/property',
	'/performant-decay/v1/check',
	'/performant-decay/v1/import',
	'/performant-decay/v1/check/cancel',
	'/performant-decay/v1/status',
	'/performant-decay/v1/settings',
	'/performant-decay/v1/pages/ignore',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_nopriv_perfdecay_download', 'admin_post_perfdecay_download' ];
const DOWNLOAD = '/wp-admin/admin-post.php?action=perfdecay_download';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'the download refuses anonymous requests and a missing or wrong nonce, and sends no file', async ( { page, playwright, baseURL } ) => {
		const anon = await playwright.request.newContext( { baseURL } );
		const anonymous = await anon.get( DOWNLOAD );
		expect( anonymous.status(), 'anonymous' ).toBe( 403 );
		expect( anonymous.headers()[ 'content-type' ] ).not.toContain( 'text/csv' );
		await anon.dispose();

		for ( const query of [ '', '&_wpnonce=wrong' ] ) {
			const response = await page.request.get( DOWNLOAD + query );
			expect( response.status(), `administrator with nonce "${ query }"` ).toBe( 403 );
			expect( response.headers()[ 'content-type' ] ).not.toContain( 'text/csv' );
		}
	} );

	test( 'the download refuses a subscriber who has a valid nonce of their own', async ( { browser, baseURL } ) => {
		testsCli( 'wp user create sec_sub sec_sub@example.com --role=subscriber --user_pass=password || true' );
		const context = await browser.newContext( { baseURL, storageState: undefined } );
		const page = await context.newPage();
		await page.goto( '/wp-login.php' );
		await page.waitForFunction( () => [ 'user_login', 'user_pass' ].includes( document.activeElement?.id ?? '' ) );
		await page.locator( '#user_login' ).fill( 'sec_sub' );
		await page.locator( '#user_pass' ).fill( 'password' );
		await Promise.all( [ page.waitForNavigation( { waitUntil: 'domcontentloaded' } ), page.locator( '#wp-submit' ).click( { noWaitAfter: true } ) ] );

		const probe = ( await ( await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perfdecay_download' ) ).json() ) as Probe;
		expect( probe.nonce, 'the subscriber has a nonce' ).not.toBe( '' );
		const response = await page.request.get( `${ DOWNLOAD }&_wpnonce=${ probe.nonce }` );
		expect( response.status() ).toBe( 403 );
		expect( response.headers()[ 'content-type' ] ).not.toContain( 'text/csv' );
		await context.close();
	} );
} );
