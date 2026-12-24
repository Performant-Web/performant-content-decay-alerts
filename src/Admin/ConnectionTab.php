<?php
/**
 * The Connection tab: the key steps, Save key, Retry, the property picker's mount and Disconnect (SPEC §8 F2).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Admin;

use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Status;

/**
 * Server-rendered in three states. It never calls Google (Must never 7) and never prints the key (Must never 8);
 * assets/screen.js calls the routes of Rest.
 */
final class ConnectionTab {

	/**
	 * Print the tab for the saved state.
	 */
	public static function render(): void {
		$connection = Status::connection();
		echo '<div id="perfdecay-connection" class="perfdecay-connection" data-confirm="' . esc_attr__( 'Disconnect Google? The key is deleted from this site; the report stays.', 'performant-content-decay-alerts' ) . '" data-too-large="' . esc_attr__( 'This file is larger than 16 KB.', 'performant-content-decay-alerts' ) . '" data-max-bytes="' . esc_attr( (string) Credentials::MAX_BYTES ) . '" data-import-too-large="' . esc_attr__( 'This file is larger than 2 MB.', 'performant-content-decay-alerts' ) . '">';
		echo '<div id="perfdecay-notice" role="alert"></div>';
		if ( 'connected' === $connection ) {
			self::connected();
		} elseif ( 'key' === $connection ) {
			self::key_saved();
		} elseif ( ! Credentials::openssl_available() ) {
			echo '<p>' . esc_html__( "PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it.", 'performant-content-decay-alerts' ) . '</p>';
		} else {
			self::steps();
			self::key_form();
		}
		if ( 'none' === $connection && ! Jobs::status() ) {
			self::import_form();
		}
		echo '</div>';
	}

	/**
	 * Connected: who and which property, and Disconnect.
	 */
	private static function connected(): void {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: the service account's address, 2: the Search Console property. */
				__( 'Connected as %1$s to %2$s.', 'performant-content-decay-alerts' ),
				Credentials::client_email(),
				(string) get_option( Credentials::PROPERTY_OPTION, '' )
			)
		) . '</p>';
		self::disconnect_button();
	}

	/**
	 * Key saved, no property yet: the page load asks for Retry; the script shows Google's answer.
	 */
	private static function key_saved(): void {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: the service account's address. */
				__( 'Key saved for %s.', 'performant-content-decay-alerts' ),
				Credentials::client_email()
			)
		) . '</p>';
		echo '<p id="perfdecay-message">' . esc_html__( 'No Search Console property is chosen yet. Press Retry to look again.', 'performant-content-decay-alerts' ) . '</p>';
		echo '<div id="perfdecay-picker"></div>';
		echo '<p><button type="button" class="button button-primary" id="perfdecay-retry">' . esc_html__( 'Retry', 'performant-content-decay-alerts' ) . '</button> ';
		self::disconnect_button( false );
		echo '</p>';
	}

	/**
	 * The Disconnect button.
	 *
	 * @param bool $wrap Wrap it in its own paragraph.
	 */
	private static function disconnect_button( bool $wrap = true ): void {
		$button = '<button type="button" class="button" id="perfdecay-disconnect">' . esc_html__( 'Disconnect', 'performant-content-decay-alerts' ) . '</button>';
		echo $wrap ? '<p>' . $button . '</p>' : $button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from an escaped string.
	}

	/**
	 * The five numbered steps, with the names of Google's screens.
	 */
	private static function steps(): void {
		$steps = array(
			__( 'In Google Cloud console, open or create a project, then go to IAM & Admin → Service accounts → Create service account. No role is needed.', 'performant-content-decay-alerts' ),
			__( 'Open the new account, then Keys → Add key → Create new key → JSON. A file downloads.', 'performant-content-decay-alerts' ),
			__( 'Go to APIs & Services → Library, find Google Search Console API and press Enable.', 'performant-content-decay-alerts' ),
			__( 'In Search Console, open your property, then Settings → Users and permissions → Add user. Paste the service account\'s address (it ends in .iam.gserviceaccount.com) and choose Restricted.', 'performant-content-decay-alerts' ),
			__( 'Paste the downloaded file below, or choose it, and press Save key.', 'performant-content-decay-alerts' ),
		);
		echo '<ol>';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
	}

	/**
	 * The paste box, the file chooser and Save key.
	 */
	private static function key_form(): void {
		echo '<p><label for="perfdecay-key"><strong>' . esc_html__( 'Service account key (JSON)', 'performant-content-decay-alerts' ) . '</strong></label><br />';
		echo '<textarea id="perfdecay-key" class="large-text code" rows="8" autocomplete="off" spellcheck="false"></textarea></p>';
		echo '<p><label for="perfdecay-file">' . esc_html__( 'Or choose the file', 'performant-content-decay-alerts' ) . '</label> ';
		echo '<input type="file" id="perfdecay-file" accept=".json,application/json" /></p>';
		echo '<p><button type="button" class="button button-primary" id="perfdecay-save">' . esc_html__( 'Save key', 'performant-content-decay-alerts' ) . '</button></p>';
	}

	/**
	 * The export upload (SPEC §8 F6), offered in the no-key state only.
	 */
	private static function import_form(): void {
		$steps = array(
			__( 'In Search Console, open Performance → Search results.', 'performant-content-decay-alerts' ),
			__( 'In the date filter choose Compare, pick two ranges, then Apply.', 'performant-content-decay-alerts' ),
			__( 'Choose Export → Download CSV, unzip it and upload the Pages file here.', 'performant-content-decay-alerts' ),
		);
		echo '<div id="perfdecay-import"><h2>' . esc_html__( 'No Google key? Upload an export', 'performant-content-decay-alerts' ) . '</h2><ol>';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
		echo '<p><label for="perfdecay-import-file">' . esc_html__( 'Pages file (CSV, 2 MB at most)', 'performant-content-decay-alerts' ) . '</label> ';
		echo '<input type="file" id="perfdecay-import-file" accept=".csv,text/csv" /></p>';
		echo '<fieldset><legend>' . esc_html__( 'The newer range was compared with', 'performant-content-decay-alerts' ) . '</legend>';
		echo '<label><input type="radio" name="perfdecay-compared" value="previous" required /> ' . esc_html__( 'the period just before', 'performant-content-decay-alerts' ) . '</label><br />';
		echo '<label><input type="radio" name="perfdecay-compared" value="year" required /> ' . esc_html__( 'the same period a year earlier', 'performant-content-decay-alerts' ) . '</label></fieldset>';
		echo '<p><button type="button" class="button button-primary" id="perfdecay-import-button">' . esc_html__( 'Upload and build the report', 'performant-content-decay-alerts' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'The file stays on this site and is deleted once the report is made. Nothing is sent anywhere.', 'performant-content-decay-alerts' ) . '</p></div>';
	}
}
