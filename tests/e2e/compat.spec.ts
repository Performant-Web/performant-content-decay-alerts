import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from './utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// SPEC §11: we run alongside Site Kit and Rank Math, and each keeps its own Google connection: nothing of
// theirs is read or written by us. Each is active in turn with ours. A plugin missing from the dev image is
// skipped with its reason, never downloaded (the sandbox has no network).
const OTHERS = [
	{ name: 'Site Kit by Google', file: 'google-site-kit/google-site-kit', options: 'googlesitekit_*' },
	{ name: 'Rank Math SEO', file: 'seo-by-rank-math/rank-math', options: 'rank_math_*' },
];

const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );

const isInstalled = ( slug: string ) => wpCli( `plugin is-installed ${ slug } && echo yes` ).trim() === 'yes';

/**
 * The other plugin's options, name → serialized value. The pattern is one of OTHERS' constants.
 * WP-CLI prints `[]` when nothing matches, so empty output means the command failed: throw, never read it as `{}`.
 */
function optionsMatching( pattern: string ): Record< string, string > {
	const raw = wpCli( `option list --search='${ pattern }' --fields=option_name,option_value --format=json` );
	let rows: { option_name: string; option_value: unknown }[];
	try {
		rows = JSON.parse( raw );
	} catch {
		throw new Error( `wp option list for ${ pattern } did not return JSON: ${ JSON.stringify( raw ) }` );
	}
	return rows.reduce( ( all: Record< string, string >, row ) => ( { ...all, [ row.option_name ]: JSON.stringify( row.option_value ) } ), {} );
}

test.describe( 'Alongside other Google plugins (SPEC §11)', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		seed( 'basic' );
	} );
	test.afterAll( () => {
		seed( 'clear' );
	} );

	for ( const other of OTHERS ) {
		const slug = other.file.split( '/' )[ 0 ];

		test( `with ${ other.name } active`, async ( { browser, page, admin, editor, requestUtils } ) => {
			test.skip( ! isInstalled( slug ), `${ other.name } (${ slug }) is not in the dev image; not downloaded` );

			await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ other.file }`, data: { status: 'active' } } );
			try {
				// The other plugin writes its own bookkeeping on its first admin loads: let it, then take the baseline.
				for ( const screen of [ 'index.php', 'plugins.php' ] ) {
					await admin.visitAdminPage( screen );
				}
				const before = optionsMatching( other.options );
				expect( Object.keys( before ).length, `${ other.name } has options to compare` ).toBeGreaterThan( 0 );
				clearDebugLog();

				await mainFlow( { browser, page, admin, editor, requestUtils } );
				await page.goto( OUR_SCREEN as string );
				await expect( page.locator( '.notice-success' ) ).toBeVisible();
				await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 4 );

				expect( ourLogLines( readDebugLog() ), 'no notice from our files' ).toEqual( [] );
				expect( optionsMatching( other.options ), `${ other.name }'s options untouched` ).toEqual( before );
			} finally {
				await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ other.file }`, data: { status: 'inactive' } } );
			}
		} );
	}
} );
