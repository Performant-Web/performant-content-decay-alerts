import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { setPluginStatus } from './utils/main-flow';

// Accuracy (QUALITY §9.2, the lead's audit #160): every count the screen shows is compared with the pages table it is made from.
// The expected numbers are read from the table through WP-CLI, never from this file's constants.
const SCREEN = '/wp-admin/tools.php?page=performant-content-decay-alerts';
const seed = ( set: string ) => testsCli( `wp eval-file wp-content/plugins/performant-content-decay-alerts/tests/fixtures/seed-report.php ${ set }` );
const wpEval = < T >( php: string ): T => JSON.parse( testsCli( `wp eval '${ php }'` ) ) as T;

type Counts = Record< string, number >;
type Row = { url: string; status: string; lost: string; cur_clicks: string | null; prev_clicks: string | null; year_clicks: string | null };

const LOSING = [ 'declining', 'recent', 'slow' ];
const STEADY_OR_DIP = [ 'steady', 'dip' ];

// Numbers as the screen formats them (en_US, number_format_i18n).
const fmt = ( n: number | string | null ): string => ( null === n ? '—' : Number( n ).toLocaleString( 'en-US' ) );

const counts = (): Counts => wpEval< Counts >( 'echo wp_json_encode( \\Performant\\ContentDecayAlerts\\Pages::count_by_status() );' );

// The PHP goes in single quotes in the shell, so it uses double quotes and placeholders only.
const losingRows = (): Row[] =>
	wpEval< Row[] >(
		`global $wpdb; echo wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT url, status, lost, cur_clicks, prev_clicks, year_clicks FROM %i WHERE gen = 0 AND status IN (%s,%s,%s)", \\Performant\\ContentDecayAlerts\\Lifecycle::table(), "declining", "recent", "slow" ), ARRAY_A ) );`
	);

const sum = ( c: Counts, statuses: string[] ) => statuses.reduce( ( total, s ) => total + ( c[ s ] ?? 0 ), 0 );

test.describe( 'Content Decay screen: counts match the table', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The seed calls the plugin's classes, so the plugin must be active first (#163).
		await setPluginStatus( requestUtils, 'active' );
		seed( 'basic' );
	} );
	test.afterAll( () => {
		seed( 'clear' );
	} );

	test( 'the report header and the Losing clicks rows match the table', async ( { page } ) => {
		const c = counts();
		const losing = sum( c, LOSING );
		const steady = sum( c, STEADY_OR_DIP );
		const low = c.low ?? 0;
		expect( losing ).toBeGreaterThan( 0 );

		await page.goto( SCREEN );
		const header = await page.locator( '.notice-success p' ).first().textContent();
		const m = /: (\d+) pages losing clicks, (\d+) steady, (\d+) too few clicks to judge\./.exec( header ?? '' );
		expect( m, `header text: ${ header }` ).not.toBeNull();
		expect( [ Number( m?.[ 1 ] ), Number( m?.[ 2 ] ), Number( m?.[ 3 ] ) ] ).toEqual( [ losing, steady, low ] );

		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( losing );

		for ( const r of losingRows() ) {
			const path = new URL( r.url ).pathname;
			const row = rows.filter( { hasText: path } );
			await expect( row, `row for ${ path }` ).toHaveCount( 1 );
			await expect( row.locator( 'td.column-lost' ) ).toHaveText( fmt( r.lost ) );
			const cur = fmt( r.cur_clicks );
			const clicks =
				'recent' === r.status
					? `${ cur }, was ${ fmt( r.prev_clicks ) } in the 28 days before`
					: `${ cur }, was ${ fmt( r.year_clicks ) } a year ago`;
			await expect( row.locator( 'td.column-clicks' ) ).toHaveText( clicks );
		}
	} );

	test( 'the empty Losing clicks line counts the steady and too-few pages', async ( { page } ) => {
		try {
			// No page is losing clicks now: move the losing rows to steady, then read the counts again.
			testsCli(
				`wp eval 'global $wpdb; $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s WHERE gen = 0 AND status IN (%s,%s,%s)", \\Performant\\ContentDecayAlerts\\Lifecycle::table(), "steady", "declining", "recent", "slow" ) );'`
			);
			const c = counts();
			expect( sum( c, LOSING ) ).toBe( 0 );

			await page.goto( SCREEN );
			await expect( page.locator( 'table.wp-list-table tbody tr.no-items td' ) ).toHaveText(
				`No page is losing clicks by this rule. ${ sum( c, STEADY_OR_DIP ) } are steady, ${ c.low ?? 0 } have too few clicks to judge.`
			);
		} finally {
			seed( 'basic' );
		}
	} );
} );
