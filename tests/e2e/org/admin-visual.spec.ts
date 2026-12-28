import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { muFixture, testsCli } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, admin-visual (QUALITY §3, #165): Tools → Content Decay with the seeded `basic` report,
// left-to-right and right-to-left. Baselines are made in the dev image by the visual-baselines workflow
// (the `update-baselines` label on a PR); playwright.config.ts keeps them in
// tests/e2e/admin-visual.spec.ts-snapshots/, where that workflow takes them from.
//
// Right-to-left without a language pack: tests/e2e/fixtures/rtl.php, copied into mu-plugins, turns the
// locale rtl while the option perfdecay_e2e_rtl is 1. What changes from run to run is held still: the
// seed dates the report today, so every date in the screen is written as one fixed date, and other
// plugins' notices are hidden.
const SHOT = { maxDiffPixelRatio: 0.01, threshold: 0.05, animations: 'disabled' } as const;
const SCREEN = OUR_SCREEN ?? '/wp-admin/tools.php?page=performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

function option( name: string ): string {
	return testsCli( `wp option get ${ name } 2>/dev/null || true` ).trim();
}

function rtl( on: boolean ): void {
	testsCli( on ? 'wp option update perfdecay_e2e_rtl 1 --autoload=no >/dev/null' : 'wp option delete perfdecay_e2e_rtl >/dev/null 2>&1 || true' );
}

async function shoot( page: Page, name: string ): Promise< void > {
	const wrap = page.locator( '.wrap' ).first();
	await expect( page.getByRole( 'heading', { level: 1, name: 'Content Decay' } ) ).toBeVisible();
	await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 4 );
	// Only our screen's own content: other plugins' notices are not ours to shoot.
	await page.addStyleTag( { content: '.wrap > .notice:not(.inline), .wrap .updated, .wrap > .error { display: none !important; }' } );
	await page.evaluate( () => {
		// Every date (the site's date_format, F j, Y by default) as one fixed date.
		const walker = document.createTreeWalker( document.querySelector( '.wrap' ) as Node, NodeFilter.SHOW_TEXT );
		const date = /\b(January|February|March|April|May|June|July|August|September|October|November|December) \d{1,2}, \d{4}\b/g;
		for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
			node.textContent = ( node.textContent ?? '' ).replace( date, 'January 1, 2026' );
		}
		( document.activeElement as HTMLElement | null )?.blur();
	} );
	// The admin bar's empty middle: a corner would open its account menu in one direction or the other.
	await page.mouse.move( ( page.viewportSize()?.width ?? 1280 ) / 2, 4 );
	await page.evaluate( () => document.fonts.ready );
	await expect( wrap ).toHaveScreenshot( name, SHOT );
}

test.describe( 'Org pain suite: admin screens, visual', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		muFixture( 'rtl', true );
		// The seed calls the plugin's classes, so the plugin must be active first (#163).
		await setPluginStatus( requestUtils, 'active' );
		seed( 'basic' );
	} );

	test.afterEach( () => rtl( false ) );

	test.afterAll( () => {
		rtl( false );
		muFixture( 'rtl', false );
		seed( 'clear' );
		expect( option( 'perfdecay_e2e_rtl' ), 'nothing of the spec stays behind' ).toBe( '' );
	} );

	test( 'Tools → Content Decay, left-to-right', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
		await shoot( page, 'screen-ltr.png' );
	} );

	test( 'Tools → Content Decay, right-to-left', async ( { page } ) => {
		rtl( true );
		await page.goto( SCREEN );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
		await shoot( page, 'screen-rtl.png' );
	} );
} );
