<?php
/**
 * The status header: the coloured line above the tabs, and the run state behind it (SPEC §8 F7, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Decides which line of F7's table shows. Reads state that the check, import and schedule write; writes none.
 */
final class Status {

	public const STATE_OPTION = 'perfdecay_state';

	private const OPTIONS = array(
		Pages::REPORT_OPTION,
		self::STATE_OPTION,
		'perfdecay_weekly',
		'perfdecay_email',
		'perfdecay_keep_data',
		'perfdecay_google_key',
		'perfdecay_google_property',
	);

	/**
	 * Load every option the header reads in one query.
	 */
	public static function prime(): void {
		wp_prime_option_caches( self::OPTIONS );
	}

	/**
	 * The three connection states of F2: none, key, connected.
	 */
	public static function connection(): string {
		if ( empty( self::key() ) ) {
			return 'none';
		}
		return '' === (string) get_option( 'perfdecay_google_property', '' ) ? 'key' : 'connected';
	}

	/**
	 * The stored run state with every key present.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$decoded = json_decode( (string) get_option( self::STATE_OPTION, '' ), true );
		return array_merge(
			array(
				'last_check'             => null,
				'failure'                => null,
				'last_finished_check_at' => null,
				'last_import_result'     => null,
				'retry_used_week'        => null,
				'last_tried_at'          => null,
				'weekly_on_at'           => null,
				'cant_read_sent'         => false,
				'email_failed'           => false,
			),
			is_array( $decoded ) ? $decoded : array()
		);
	}

	/**
	 * Merge changes into the run state and save it as one JSON string, autoload off. The only writer of the option.
	 *
	 * @param array<string,mixed> $changes Keys to set.
	 */
	public static function update_state( array $changes ): void {
		update_option( self::STATE_OPTION, (string) wp_json_encode( array_merge( self::state(), $changes ) ), false );
	}

	/**
	 * The first matching line of the header table.
	 *
	 * @param string $table_error What Lifecycle::ensure() returned on this visit.
	 * @return array{colour:string,text:string,fix:string}
	 */
	public static function header( string $table_error = '' ): array {
		if ( '' !== $table_error ) {
			/* translators: %s: the database error. */
			return self::line( 'red', sprintf( __( "The plugin's table could not be created: %s", 'performant-content-decay-alerts' ), $table_error ) );
		}
		$state  = self::state();
		$report = Pages::report();
		$reason = (string) ( $state['failure']['reason'] ?? '' );

		$line = self::key_line( $reason );
		$line = $line ? $line : self::amber_stop( $reason, $state );
		$line = $line ? $line : self::schedule_line( $state );
		$line = $line ? $line : self::report_warning( $report );
		if ( $line ) {
			return $line;
		}
		return $report ? self::green( $report ) : self::grey();
	}

	/**
	 * Line 2: a key that can't be used.
	 *
	 * @param string $reason The stored failure reason.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function key_line( string $reason ): ?array {
		if ( 'no-openssl' === $reason ) {
			return self::line( 'red', __( "PHP's openssl extension is missing on this server, so the Google key can't be used. Ask your host to enable it.", 'performant-content-decay-alerts' ) );
		}
		if ( 'access' !== $reason ) {
			return null;
		}
		return self::line(
			'red',
			__( 'The key no longer has access to this property', 'performant-content-decay-alerts' ),
			sprintf(
				/* translators: 1: the service account's address, 2: the property. */
				__( 'In Search Console → Settings → Users and permissions, check that %1$s is a user of %2$s.', 'performant-content-decay-alerts' ),
				self::client_email(),
				(string) get_option( 'perfdecay_google_property', '' )
			)
		);
	}

	/**
	 * Line 3: a check or an import that stopped.
	 *
	 * @param string              $reason The stored failure reason.
	 * @param array<string,mixed> $state  The run state.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function amber_stop( string $reason, array $state ): ?array {
		switch ( $reason ) {
			case 'quota':
				return self::line( 'amber', __( "Google's limit for this property is used up for now. Try again in 15 minutes.", 'performant-content-decay-alerts' ) );
			case 'unreachable':
				return self::line( 'amber', __( "Google isn't answering. Try again later.", 'performant-content-decay-alerts' ) );
			case 'no-data':
				return self::line( 'amber', __( 'Search Console has no data for this property yet. A new property can take up to a week.', 'performant-content-decay-alerts' ) );
			case 'refused':
				/* translators: %s: the start of Google's message. */
				return self::line( 'amber', sprintf( __( 'Google refused the request: %s', 'performant-content-decay-alerts' ), mb_substr( (string) ( $state['failure']['message'] ?? '' ), 0, 200 ) ) );
		}
		$import = (string) ( $state['last_import_result']['result'] ?? '' );
		if ( 'no-pages' === $reason || 'no-pages' === $import ) {
			/* translators: %s: the site's home URL. */
			return self::line( 'amber', sprintf( __( 'No page in the uploaded file belongs to %s.', 'performant-content-decay-alerts' ), home_url() ) );
		}
		if ( 'file-lost' === $reason || 'file-lost' === $import ) {
			return self::line( 'amber', __( 'The uploaded file could not be read any more. Upload it again.', 'performant-content-decay-alerts' ) );
		}
		return null;
	}

	/**
	 * Lines 4 and 5: the weekly check that doesn't run, the email that isn't sent.
	 *
	 * @param array<string,mixed> $state The run state.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function schedule_line( array $state ): ?array {
		$since = max( (int) $state['last_tried_at'], (int) $state['weekly_on_at'] );
		if ( get_option( 'perfdecay_weekly' ) && $since > 0 && time() - $since > 8 * DAY_IN_SECONDS ) {
			return self::line(
				'amber',
				/* translators: %s: a date. */
				sprintf( __( "The weekly check hasn't run since %s. WordPress's scheduler may not be running on this site.", 'performant-content-decay-alerts' ), wp_date( get_option( 'date_format' ), $since ) ),
				__( 'Site Health → Status lists scheduler problems. Check now runs it by hand.', 'performant-content-decay-alerts' )
			);
		}
		if ( ! empty( $state['email_failed'] ) ) {
			return self::line( 'amber', __( 'The weekly email could not be sent. Check that this site can send mail.', 'performant-content-decay-alerts' ) );
		}
		return null;
	}

	/**
	 * Lines 6 and 7: the report's own warnings.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function report_warning( array $report ): ?array {
		$down = (string) ( $report['site_down'] ?? 'none' );
		if ( in_array( $down, array( 'previous', 'year' ), true ) ) {
			$totals = (array) ( $report['totals'] ?? array() );
			return self::line(
				'amber',
				sprintf(
					/* translators: 1: clicks now, 2: clicks before, 3: "in the 28 days before" or "a year ago". */
					__( 'Clicks are down across the whole site: %1$s in the last 28 days against %2$s %3$s.', 'performant-content-decay-alerts' ),
					number_format_i18n( (int) ( $totals['current'] ?? 0 ) ),
					number_format_i18n( (int) ( $totals[ $down ] ?? 0 ) ),
					'previous' === $down ? __( 'in the 28 days before', 'performant-content-decay-alerts' ) : __( 'a year ago', 'performant-content-decay-alerts' )
				),
				__( 'When most pages fall together, look for one cause first (a Google update, a technical problem, the season) before refreshing single pages.', 'performant-content-decay-alerts' )
			);
		}
		if ( in_array( true, array_map( 'boolval', (array) ( $report['cut'] ?? array() ) ), true ) ) {
			return self::line(
				'amber',
				sprintf(
					/* translators: %s: the most rows read per period. */
					__( 'This site has more pages with search data than are read (%s per period). The pages with the most clicks were read, so pages with few clicks may be missing from the list.', 'performant-content-decay-alerts' ),
					number_format_i18n( (int) ( $report['max_rows'] ?? 0 ) )
				)
			);
		}
		return null;
	}

	/**
	 * Line 8: the report's counts, from the live table.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array{colour:string,text:string,fix:string}
	 */
	private static function green( array $report ): array {
		$c    = Pages::count_by_status();
		$day  = date_create_immutable( (string) ( $report['day'] ?? '' ) . ' 12:00', wp_timezone() );
		$when = $day ? wp_date( get_option( 'date_format' ), $day->getTimestamp() ) : '';
		$text = sprintf(
			/* translators: 1: the report's date, 2: pages losing clicks, 3: steady pages, 4: pages with too few clicks. */
			__( 'Report of %1$s: %2$d pages losing clicks, %3$d steady, %4$d too few clicks to judge.', 'performant-content-decay-alerts' ),
			$when,
			$c['declining'] + $c['recent'] + $c['slow'],
			$c['steady'] + $c['dip'],
			$c['low']
		);
		if ( empty( $report['has_year'] ) ) {
			$text .= ' ' . __( "No data from a year ago, so a seasonal dip can't be told apart yet.", 'performant-content-decay-alerts' );
		}
		return self::line( 'green', $text );
	}

	/**
	 * Line 9: no report yet.
	 *
	 * @return array{colour:string,text:string,fix:string}
	 */
	private static function grey(): array {
		switch ( self::connection() ) {
			case 'key':
				return self::line( 'grey', __( 'Finish connecting on the Connection tab: choose the property, or press Retry.', 'performant-content-decay-alerts' ) );
			case 'connected':
				return self::line( 'grey', __( 'Connected. Press Check now for the first report.', 'performant-content-decay-alerts' ) );
		}
		return self::line( 'grey', __( 'No report yet. Connect Search Console to check each week, or upload an export for a first look. Nothing is sent anywhere until you do.', 'performant-content-decay-alerts' ) );
	}

	/**
	 * One header line.
	 *
	 * @param string $colour red, amber, green or grey.
	 * @param string $text   The line.
	 * @param string $fix    What to do, or ''.
	 * @return array{colour:string,text:string,fix:string}
	 */
	private static function line( string $colour, string $text, string $fix = '' ): array {
		return array(
			'colour' => $colour,
			'text'   => $text,
			'fix'    => $fix,
		);
	}

	/**
	 * The saved key, an array or ''. Only client_email is ever read from it.
	 *
	 * @return array<string,mixed>
	 */
	private static function key(): array {
		$key = get_option( 'perfdecay_google_key', '' );
		return is_array( $key ) ? $key : array();
	}

	/**
	 * The service account's address: the only part of the key that is shown.
	 */
	private static function client_email(): string {
		return (string) ( self::key()['client_email'] ?? '' );
	}
}
