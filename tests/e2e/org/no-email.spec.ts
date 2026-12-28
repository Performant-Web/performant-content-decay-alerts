import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, runDueCron, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, SPEC §6.6, §8 F5): with the weekly email switch off (the default),
// nothing the plugin does sends mail: the main flow, Check now (POST /performant-decay/v1/check), the due
// cron events and the WP-CLI check. The test-only mu-plugin tests/e2e/fixtures/mail-recorder.php notes each
// wp_mail() call and sends nothing.
// "At most one email per weekly check, with the switch on" is not asserted here: counting the sends of a
// weekly check is PHPUnit's job (it can fake the day and the mail). It stays with PHPUnit:
// EmailTest::test_the_weekly_check_sends_one_email_naming_the_pages and
// CliTest::test_check_sends_no_email_even_with_both_switches_on.
const PLUGIN_DIR = 'wp-content/plugins/performant-content-decay-alerts/tests/e2e/fixtures';
const FIXTURE = `${ PLUGIN_DIR }/mail-recorder.php`;
const LOG = 'wp-content/perfdecay-mail.jsonl';

type Mail = { to: string; subject: string };

function mailRecorder( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? `mkdir -p wp-content/mu-plugins && cp ${ FIXTURE } wp-content/mu-plugins/perfdecay-mail.php && rm -f ${ LOG }`
			: `rm -f wp-content/mu-plugins/perfdecay-mail.php ${ LOG }`
	);
}

/** The wp_mail() calls the recorder has seen so far, then emptied. */
function mailsSent(): Mail[] {
	const lines = testsCli( `cat ${ LOG } 2>/dev/null || true; rm -f ${ LOG }` );
	return lines
		.split( '\n' )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => JSON.parse( line ) as Mail );
}

test.describe( 'Org pain suite: no email unless switched on', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils, baseURL } ) => {
		mailRecorder( 'on' );
		// The recorder works: a deliberate wp_mail() through WP-CLI is noted, then the log is cleared.
		wpCli( `eval 'wp_mail( "control@example.invalid", "Recorder control", "control" );'` );
		expect( mailsSent(), 'the recorder notes a wp_mail() call' ).toEqual( [ { to: 'control@example.invalid', subject: 'Recorder control' } ] );

		// Connect to the decay lab (SPEC §12, as weekly.spec does), so Check now and the CLI check really read
		// Search Console's answer rather than stopping at "not connected".
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PLUGIN_DIR }/decay-lab-loader.php wp-content/mu-plugins/perfdecay-lab.php && rm -f wp-content/perfdecay-lab.jsonl && wp option update perfdecay_lab_sites domain` );
		await requestUtils.rest( { method: 'POST', path: '/performant-decay/v1/google/key', data: { key: testsCli( `wp eval-file ${ PLUGIN_DIR }/test-key.php` ) } } );
		const host = new URL( baseURL ?? 'http://localhost' ).hostname;
		await requestUtils.rest( { method: 'POST', path: '/performant-decay/v1/google/property', data: { siteUrl: `sc-domain:${ host }` } } );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( 'rm -f wp-content/mu-plugins/perfdecay-lab.php wp-content/perfdecay-lab.jsonl; wp option delete perfdecay_lab_sites perfdecay_google_key perfdecay_google_property perfdecay_weekly perfdecay_email; wp cron event delete perfdecay_weekly_check || true' );
		mailRecorder( 'off' );
		await setPluginStatus( requestUtils, 'active' );
	} );

	test( 'with the email switch off, the main flow, Check now, cron and WP-CLI send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'wp option delete perfdecay_email || true' );
		mailsSent();

		await mainFlow( { browser, page, admin, editor, requestUtils } );
		expect( mailsSent(), 'wp_mail() calls during the main flow' ).toEqual( [] );

		const started = await requestUtils.rest( { method: 'POST', path: '/performant-decay/v1/check' } );
		expect( started, 'Check now starts a job' ).toBeTruthy();
		await expect
			.poll( async () => ( await requestUtils.rest( { method: 'GET', path: '/performant-decay/v1/status' } ) ).job ?? null, { timeout: 120_000 } )
			.toBeNull();
		expect( mailsSent(), 'wp_mail() calls from Check now' ).toEqual( [] );

		runDueCron();
		expect( mailsSent(), 'wp_mail() calls from due cron events' ).toEqual( [] );

		wpCli( 'performant-decay check' );
		expect( mailsSent(), 'wp_mail() calls from the WP-CLI check' ).toEqual( [] );
	} );
} );
