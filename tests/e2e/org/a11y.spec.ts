import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, accessibility (QUALITY §3, #165): axe-core on Tools → Content Decay, each tab, with no
// report and with the seeded `basic` report, failing on any violation of impact serious or critical.
// Moderate and minor ones are attached to the test's report, not failed on.
//
// axe-core is the copy already in node_modules (a dependency of @wordpress/scripts), put into the page
// with addScriptTag: no new dependency. A missing copy fails the test, never skips it.
//
// Only our screen's .wrap is checked: WordPress core's chrome around it (admin bar, menu, footer) isn't
// ours to fix.
const SCREEN = OUR_SCREEN ?? '/wp-admin/tools.php?page=performant-content-decay-alerts';
// WCAG 2.1 A and AA, as click-to-load-embeds' a11y spec: 2.2's target-size flags the list table's
// row actions (the page link, Ignore), core's WP_List_Table pattern, which core's own tables share.
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const TABS = [ 'losing', 'all', 'history', 'connection' ];
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

function axePath(): string {
	try {
		return require.resolve( 'axe-core/axe.min.js' );
	} catch {
		throw new Error( 'axe-core/axe.min.js is not in node_modules: the accessibility check cannot run (it is a dependency of @wordpress/scripts)' );
	}
}

async function axeViolations( page: Page ): Promise< Violation[] > {
	await page.addScriptTag( { path: axePath() } );
	return page.evaluate( async ( tags ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: [ [ '.wrap' ] ] }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, TAGS );
}

async function expectAccessible( page: Page, name: string ): Promise< void > {
	const violations = await axeViolations( page );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

async function visitTab( page: Page, tab: string ): Promise< void > {
	await page.goto( 'losing' === tab ? SCREEN : `${ SCREEN }&tab=${ tab }` );
	await expect( page.getByRole( 'heading', { level: 1, name: 'Content Decay' } ) ).toBeVisible();
	await expect( page.locator( '.nav-tab-active' ) ).toHaveCount( 1 );
	// The diagnostics too: open, so its label and textarea are checked.
	await page.getByText( 'Copy diagnostics', { exact: true } ).click();
	await expect( page.locator( '#perfdecay-diagnostics' ) ).toBeVisible();
}

test.describe( 'Org pain suite: accessibility', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The seed calls the plugin's classes, so the plugin must be active first (#163).
		await setPluginStatus( requestUtils, 'active' );
	} );

	test.afterAll( () => {
		seed( 'clear' );
	} );

	for ( const state of [ 'empty', 'seeded' ] as const ) {
		for ( const tab of TABS ) {
			test( `Tools → Content Decay, ${ tab } tab, ${ state }`, async ( { page } ) => {
				seed( 'empty' === state ? 'clear' : 'basic' );
				await visitTab( page, tab );
				if ( 'seeded' === state && ( 'losing' === tab || 'all' === tab ) ) {
					await expect( page.locator( 'table.wp-list-table tbody tr' ).first() ).toBeVisible();
				}
				await expectAccessible( page, `${ tab }-${ state }` );
			} );
		}
	}
} );
