<?php
/**
 * The status header: the coloured line above the tabs, and the run state behind it (SPEC §8 F7, §9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;

/**
 * Decides which line of F7's table shows, and what Copy diagnostics and Site Health → Info say (CORE C8).
 * Reads state that the check, import and schedule write; writes none.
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
		Events::OPTION,
		Jobs::OPTION,
	);

	private const GOOGLE = array(
		'none'      => 'no key',
		'key'       => 'key saved',
		'connected' => 'connected',
	);

	/**
	 * Whether the pages table failed to answer while the diagnostics were read.
	 *
	 * @var bool
	 */
	private static bool $table_error = false;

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
		$found = self::problem( $table_error );
		if ( $found['line'] ) {
			return $found['line'];
		}
		$report = Pages::report();
		return $report ? self::green( $report ) : self::grey();
	}

	/**
	 * The first problem line of the table with its fixed code, or no line when the header is green or grey.
	 *
	 * @param string $table_error What Lifecycle::ensure() returned, or ''.
	 * @return array{code:string,line:array{colour:string,text:string,fix:string}|null}
	 */
	private static function problem( string $table_error ): array {
		if ( '' !== $table_error ) {
			/* translators: %s: the database error. */
			$line = self::line( 'red', sprintf( __( "The plugin's table could not be created: %s", 'performant-content-decay-alerts' ), $table_error ) );
			return array(
				'code' => 'table-error',
				'line' => $line,
			);
		}
		$state  = self::state();
		$report = Pages::report();
		$reason = (string) ( $state['failure']['reason'] ?? '' );
		$lines  = array(
			'' !== $reason ? $reason : (string) ( $state['last_import_result']['result'] ?? '' ) => self::key_line( $reason ) ?? self::amber_stop( $reason, $state ),
			'weekly-late'  => self::weekly_line( $state ),
			'email-failed' => empty( $state['email_failed'] ) ? null : self::line( 'amber', __( 'The weekly email could not be sent. Check that this site can send mail.', 'performant-content-decay-alerts' ) ),
			'site-down'    => self::site_down_line( $report ),
			'cut'          => self::cut_line( $report ),
		);
		foreach ( $lines as $code => $line ) {
			if ( $line ) {
				return array(
					'code' => (string) $code,
					'line' => $line,
				);
			}
		}
		return array(
			'code' => 'none',
			'line' => null,
		);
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
	 * Line 4: the weekly check that doesn't run.
	 *
	 * @param array<string,mixed> $state The run state.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function weekly_line( array $state ): ?array {
		$since = max( (int) $state['last_tried_at'], (int) $state['weekly_on_at'] );
		if ( get_option( 'perfdecay_weekly' ) && $since > 0 && time() - $since > 8 * DAY_IN_SECONDS ) {
			return self::line(
				'amber',
				/* translators: %s: a date. */
				sprintf( __( "The weekly check hasn't run since %s. WordPress's scheduler may not be running on this site.", 'performant-content-decay-alerts' ), wp_date( get_option( 'date_format' ), $since ) ),
				__( 'Site Health → Status lists scheduler problems. Check now runs it by hand.', 'performant-content-decay-alerts' )
			);
		}
		return null;
	}

	/**
	 * Line 6: clicks down across the whole site.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function site_down_line( array $report ): ?array {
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
		return null;
	}

	/**
	 * Line 7: a period was cut at the row limit.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array{colour:string,text:string,fix:string}|null
	 */
	private static function cut_line( array $report ): ?array {
		if ( self::cut_periods( $report ) ) {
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
		$when = self::date( (string) ( $report['day'] ?? '' ) );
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
	 * Copy diagnostics (CORE C8): ordered label => value pairs, plain strings. Never the key, an address, the property or a page URL.
	 *
	 * @return array<string,string>
	 */
	public static function diagnostics(): array {
		$pairs = array();
		foreach ( self::fields() as $field ) {
			$pairs[ $field['label'] ] = $field['value'];
		}
		return array_merge( $pairs, self::site_extras() );
	}

	/**
	 * The block as text: one `Label: value` line per pair, then the log.
	 */
	public static function diagnostics_text(): string {
		$lines = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$log = self::log_lines();
		return implode( "\n", $lines ) . "\nLog:\n" . ( $log ? implode( "\n", $log ) : 'none' ) . "\n";
	}

	/**
	 * Our section in Site Health → Info: the fields without the plugin and theme lists core shows already.
	 *
	 * @param mixed $info Core's sections; another plugin's filter may have broken it.
	 * @return array<string,mixed>
	 */
	public static function site_health( $info ): array {
		$info = is_array( $info ) ? $info : array();
		$log  = self::log_lines();

		$fields        = self::fields();
		$fields['log'] = array(
			'label' => 'Log',
			'value' => $log ? implode( "\n", $log ) : 'none',
		);

		$info['performant-content-decay-alerts'] = array(
			'label'  => 'Performant Content Decay Alerts',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Pairs 1 to 6 of the block, keyed for Site Health. Three queries at most: the primed options, the counts, nothing else.
	 *
	 * @return array<string,array{label:string,value:string}>
	 */
	private static function fields(): array {
		self::prime();
		$state  = self::state();
		$report = Pages::report();
		$rules  = (array) ( $report['rules'] ?? array() );
		$values = array_merge(
			self::environment(),
			array(
				'report_source' => array( 'Report source', $report ? (string) ( $report['source'] ?? 'none' ) : 'none' ),
				'report_date'   => array( 'Report date', $report && self::date( (string) ( $report['day'] ?? '' ) ) ? self::date( (string) $report['day'] ) : 'none' ),
			),
			self::page_counts( $report ),
			array(
				'periods_cut'    => array( 'Periods cut', self::cut_periods( $report ) ? implode( ', ', self::cut_periods( $report ) ) : 'none' ),
				'skipped'        => array( 'Skipped rows', (string) (int) ( $report['skipped'] ?? 0 ) ),
				'rules'          => array( 'M, D, K', $rules ? sprintf( 'M %s, D %s, K %s', $rules['min_clicks'] ?? '?', $rules['min_drop'] ?? '?', $rules['noise'] ?? '?' ) : 'none' ),
				'google'         => array( 'Google', self::GOOGLE[ self::connection() ] ),
				'weekly'         => array( 'Weekly check', self::on( get_option( 'perfdecay_weekly' ) ) ),
				'email'          => array( 'Email', self::on( get_option( 'perfdecay_email' ) ) ),
				'keep_data'      => array( 'Keep data', self::on( get_option( 'perfdecay_keep_data' ) ) ),
				'next_run'       => array( 'Next weekly check', self::when( (int) wp_next_scheduled( Lifecycle::CRON_HOOK ), 'not scheduled' ) ),
				'cron_disabled'  => array( 'DISABLE_WP_CRON', self::yes( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ),
				'job'            => array( 'Running job', self::job() ),
				'last_check'     => array( 'Last check', self::outcome( $state['last_check'] ) ),
				'last_import'    => array( 'Last import', self::outcome( $state['last_import_result'] ) ),
				'cant_read_sent' => array( "Can't read email sent", self::yes( ! empty( $state['cant_read_sent'] ) ) ),
				'email_failed'   => array( 'Last email failed', self::yes( ! empty( $state['email_failed'] ) ) ),
				'problem'        => array( 'Problem', self::problem_code() ),
			)
		);
		return array_map(
			static fn( array $pair ): array => array(
				'label' => $pair[0],
				'value' => $pair[1],
			),
			$values
		);
	}

	/**
	 * Pair 1: versions and the server. The site is the home URL's scheme and host only.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function environment(): array {
		global $wpdb;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home   = wp_parse_url( home_url() );
		return array(
			'plugin_version' => array( 'Plugin version', PERFDECAY_VERSION ),
			'wp_version'     => array( 'WordPress version', (string) get_bloginfo( 'version' ) ),
			'php_version'    => array( 'PHP version', PHP_VERSION ),
			'db_server'      => array( 'Database server', (string) $wpdb->db_server_info() ),
			'web_server'     => array( 'Web server', '' !== $server ? $server : 'unknown' ),
			'site'           => array( 'Site', ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ) ),
			'multisite'      => array( 'Multisite', self::yes( is_multisite() ) ),
			'openssl'        => array( 'PHP openssl', self::yes( extension_loaded( 'openssl' ) ) ),
		);
	}

	/**
	 * Pair 2's counts, from the live table so an Ignore shows at once. Remembers whether the table answered.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function page_counts( array $report ): array {
		global $wpdb;
		$wpdb->flush(); // Clears last_error, so it is the count's own error that is read below.
		$counts            = Pages::count_by_status();
		self::$table_error = '' !== $wpdb->last_error;
		if ( ! $report || self::$table_error ) {
			return array( 'counts' => array( 'Pages', 'no report' ) );
		}
		$parts = array();
		foreach ( array( 'declining', 'recent', 'slow', 'dip', 'low', 'steady', 'ignored' ) as $status ) {
			$parts[] = $status . ' ' . (int) ( $counts[ $status ] ?? 0 );
		}
		return array( 'counts' => array( 'Pages', implode( ', ', $parts ) ) );
	}

	/**
	 * Pair 6: the header's colour and a fixed code, never its text (several texts carry the address or a database error).
	 */
	private static function problem_code(): string {
		$found = self::problem( self::$table_error ? 'table' : '' );
		if ( $found['line'] ) {
			return $found['line']['colour'] . ' ' . $found['code'];
		}
		return ( Pages::report() && ! self::$table_error ? 'green' : 'grey' ) . ' none';
	}

	/**
	 * Pair 7, for the screen's block only: active plugins and the theme.
	 *
	 * @return array<string,string>
	 */
	private static function site_extras(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$lines = array();
		foreach ( get_plugins() as $file => $plugin ) {
			if ( in_array( $file, $active, true ) ) {
				$lines[] = $plugin['Name'] . ' ' . $plugin['Version'];
			}
		}
		$theme = wp_get_theme();
		return array(
			'Active plugins' => $lines ? "\n" . implode( "\n", $lines ) : 'none',
			'Theme'          => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		);
	}

	/**
	 * The last 20 log lines, newest first: time (UTC), kind, code, result. Never a URL or the entry's data.
	 *
	 * @return array<int,string>
	 */
	private static function log_lines(): array {
		$lines = array();
		foreach ( Events::for_diagnostics( 20 ) as $entry ) {
			$lines[] = implode( ' ', array( gmdate( 'Y-m-d\TH:i:s\Z', (int) $entry['time'] ), $entry['kind'], $entry['code'], $entry['result'] ) );
		}
		return $lines;
	}

	/**
	 * The running job's name and step, or none. Reads the option, so a diagnostics view never reschedules anything.
	 */
	private static function job(): string {
		$job = get_option( Jobs::OPTION );
		if ( ! is_array( $job ) || ! isset( $job['name'] ) ) {
			return 'none';
		}
		$step = (string) ( $job['progress']['step'] ?? '' );
		return trim( $job['name'] . ' ' . $step );
	}

	/**
	 * A stored result as "result reason, time", or none.
	 *
	 * @param mixed $outcome An array with result, reason and time, or null.
	 */
	private static function outcome( $outcome ): string {
		if ( ! is_array( $outcome ) || empty( $outcome['result'] ) ) {
			return 'none';
		}
		$what = trim( $outcome['result'] . ' ' . ( $outcome['reason'] ?? '' ) );
		return $what . ', ' . self::when( (int) ( $outcome['time'] ?? 0 ), 'time unknown' );
	}

	/**
	 * The names of the periods cut at the row limit.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @return array<int,string>
	 */
	private static function cut_periods( array $report ): array {
		return array_map( 'strval', array_keys( array_filter( (array) ( $report['cut'] ?? array() ) ) ) );
	}

	/**
	 * A Y-m-d day in the site's date format, or ''.
	 *
	 * @param string $day The day.
	 */
	private static function date( string $day ): string {
		$d = date_create_immutable( $day . ' 12:00', wp_timezone() );
		return $d ? (string) wp_date( get_option( 'date_format' ), $d->getTimestamp() ) : '';
	}

	/**
	 * A timestamp in the site's date and time format, or the fallback.
	 *
	 * @param int    $time     The timestamp.
	 * @param string $fallback For 0.
	 */
	private static function when( int $time, string $fallback ): string {
		return $time > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : $fallback;
	}

	/**
	 * Yes or no.
	 *
	 * @param bool $value The value.
	 */
	private static function yes( bool $value ): string {
		return $value ? 'yes' : 'no';
	}

	/**
	 * On or off.
	 *
	 * @param mixed $value An option.
	 */
	private static function on( $value ): string {
		return $value ? 'on' : 'off';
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
