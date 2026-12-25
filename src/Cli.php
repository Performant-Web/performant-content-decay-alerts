<?php
/**
 * The `wp performant-decay` commands (SPEC §8 F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Export\CsvWriter;
use Performant\ContentDecayAlerts\Import\CsvReader;

/**
 * Check and list. A person at the shell counts as the owner; no command sends email, prints the key or the account's address.
 */
final class Cli {

	private const FORMATS = array( 'table', 'json', 'csv' );

	private const PAGE = 500;

	/**
	 * Run a check to the end in this process.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-decay check
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags (none).
	 */
	public function check( $args = array(), $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->ensure_table();
		if ( 'connected' !== Status::connection() ) {
			\WP_CLI::error( __( 'Google is not connected. Save a key on Tools → Content Decay → Connection.', 'performant-content-decay-alerts' ) );
			return;
		}
		$bar  = \WP_CLI\Utils\make_progress_bar( __( 'Checking', 'performant-content-decay-alerts' ), 5 );
		$seen = 0;
		$tick = static function ( array $progress ) use ( $bar, &$seen ): void {
			$phase = self::phase( $progress );
			while ( $seen < $phase ) {
				$bar->tick();
				++$seen;
			}
		};
		$out  = Jobs::run_to_end( 'check', array( 'trigger' => 'cli' ), $tick );
		if ( is_wp_error( $out ) ) {
			\WP_CLI::error( 'perfdecay_busy' === $out->get_error_code() ? __( 'Another check or import is running.', 'performant-content-decay-alerts' ) : $out->get_error_message() );
			return;
		}
		$bar->finish();
		$this->report_result( $out['result'] );
	}

	/**
	 * Make a report from a Search Console export already on this server (SPEC §8 F7).
	 *
	 * The file is checked as an upload is. A copy goes into the plugin's folder and only the copy is deleted when the import ends: the owner's file is never changed or moved.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The export's CSV file: the Pages table of a Search Console export.
	 *
	 * --compared-with=<period>
	 * : Required. previous or year: what the file's second period is compared with.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-decay import export-previous.csv --compared-with=previous
	 *
	 * @param array<int,string>   $args       The file.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function import( $args = array(), $assoc_args = array() ): void {
		$path = (string) ( $args[0] ?? '' );
		$ref  = (string) ( $assoc_args['compared-with'] ?? '' );
		if ( '' === $path || ! in_array( $ref, array( 'previous', 'year' ), true ) ) {
			$this->usage_error( __( 'Usage: wp performant-decay import <file> --compared-with=previous|year', 'performant-content-decay-alerts' ) );
			return;
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			/* translators: %s: the path that was given. */
			$this->usage_error( sprintf( __( "The file %s can't be opened.", 'performant-content-decay-alerts' ), $path ) );
			return;
		}
		$this->ensure_table();
		if ( 'none' !== Status::connection() ) {
			\WP_CLI::error( __( 'Disconnect Google first to import a file.', 'performant-content-decay-alerts' ) );
			return;
		}
		if ( null !== Jobs::status() ) {
			\WP_CLI::error( __( 'Another check or import is running.', 'performant-content-decay-alerts' ) );
			return;
		}
		$checked = CsvReader::check( $path );
		if ( is_wp_error( $checked ) ) {
			\WP_CLI::error( $checked->get_error_message() );
			return;
		}
		$stored = Lifecycle::store_import( $path, false );
		if ( is_wp_error( $stored ) ) {
			\WP_CLI::error( $stored->get_error_message() );
			return;
		}
		$lines = max( 1, substr_count( (string) file_get_contents( $stored ), "\n" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bar   = \WP_CLI\Utils\make_progress_bar( __( 'Reading', 'performant-content-decay-alerts' ), $lines );
		$seen  = 0;
		$tick  = static function ( array $progress ) use ( $bar, &$seen, $lines ): void {
			$read = min( $lines, (int) ( $progress['rows_read'] ?? 0 ) );
			while ( $seen < $read ) {
				$bar->tick();
				++$seen;
			}
		};
		$out   = Jobs::run_to_end(
			'import',
			array(
				'path'          => $stored,
				'compared_with' => $ref,
			),
			$tick
		);
		if ( is_wp_error( $out ) ) {
			wp_delete_file( $stored );
			\WP_CLI::error( 'perfdecay_busy' === $out->get_error_code() ? __( 'Another check or import is running.', 'performant-content-decay-alerts' ) : $out->get_error_message() );
			return;
		}
		$bar->finish();
		if ( 'finished' === $out['result'] ) {
			$this->report_made();
			return;
		}
		$this->report_result( $out['result'] );
	}

	/**
	 * List the pages of the last report.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : flagged (default), ignored, low, declining, dip, recent, slow or steady.
	 *
	 * [--format=<format>]
	 * : table (default), json or csv.
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function list_( $args = array(), $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->ensure_table();
		$status = (string) ( $assoc_args['status'] ?? 'flagged' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'flagged' !== $status && ! in_array( $status, Pages::STATUSES, true ) ) {
			/* translators: 1: what was typed, 2: the allowed statuses. */
			$this->usage_error( sprintf( __( 'Unknown status: %1$s. Use flagged or one of %2$s.', 'performant-content-decay-alerts' ), $status, implode( ', ', Pages::STATUSES ) ) );
			return;
		}
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			/* translators: 1: what was typed, 2: the allowed formats. */
			$this->usage_error( sprintf( __( 'Unknown format: %1$s. Use one of %2$s.', 'performant-content-decay-alerts' ), $format, implode( ', ', self::FORMATS ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $this->items( $status ), CsvWriter::FIELDS );
	}

	/**
	 * The counts of the last reports, newest first. Counts only: it asks Google nothing and sends nothing (SPEC §8 F8).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default), json or csv.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-decay history --format=csv
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function history( $args = array(), $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->ensure_table();
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			/* translators: 1: what was typed, 2: the allowed formats. */
			$this->usage_error( sprintf( __( 'Unknown format: %1$s. Use one of %2$s.', 'performant-content-decay-alerts' ), $format, implode( ', ', self::FORMATS ) ) );
			return;
		}
		$rows = array_map( array( History::class, 'row' ), History::read()['entries'] );
		\WP_CLI\Utils\format_items( $format, $rows, History::FIELDS );
	}

	/**
	 * Remove the plugin's data from every site of a network, 100 sites at a time (SPEC §14).
	 *
	 * Does for each site what uninstall does, honouring that site's "Keep data", then sets the network option that stops the plugin creating anything.
	 *
	 * ## OPTIONS
	 *
	 * --network
	 * : Required. Removes the data from every site of the network.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-decay cleanup --network
	 *
	 * @param array<int,string>   $args       Positional arguments (none).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function cleanup( $args = array(), $assoc_args = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! is_multisite() ) {
			$this->usage_error( __( 'This command is for multisite networks. On a single site, delete the plugin from the Plugins screen.', 'performant-content-decay-alerts' ) );
			return;
		}
		if ( empty( $assoc_args['network'] ) ) {
			$this->usage_error( __( "Add --network: this command removes the plugin's data from every site of the network.", 'performant-content-decay-alerts' ) );
			return;
		}
		$bar  = \WP_CLI\Utils\make_progress_bar( __( 'Removing', 'performant-content-decay-alerts' ), (int) get_sites( array( 'count' => true ) ) );
		$done = 0;
		$kept = 0;
		Lifecycle::each_site(
			static function () use ( $bar, &$done, &$kept ): void {
				if ( get_option( 'perfdecay_keep_data' ) ) {
					++$kept;
				}
				Lifecycle::deactivate_site();
				Lifecycle::uninstall();
				++$done;
				$bar->tick();
			}
		);
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		$bar->finish();
		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of sites, 2: number of sites that kept their data. */
				__( "Removed the plugin's data from %1\$d sites (%2\$d kept their data, as chosen on their screens). Delete the plugin now.", 'performant-content-decay-alerts' ),
				$done,
				$kept
			)
		);
	}

	/**
	 * Register the command.
	 */
	public static function register(): void {
		\WP_CLI::add_command(
			'performant-decay',
			self::class,
			array( 'shortdesc' => 'Check for pages losing clicks, and list them.' )
		);
	}

	/**
	 * The summary of an import that made a report: the same three counts as the status header, then the lines that could not be read.
	 */
	private function report_made(): void {
		$c    = Pages::count_by_status();
		$text = sprintf(
			/* translators: 1: pages losing clicks, 2: steady pages, 3: pages with too few clicks. */
			__( 'Report made: %1$d pages losing clicks, %2$d steady, %3$d too few clicks to judge.', 'performant-content-decay-alerts' ),
			$c['declining'] + $c['recent'] + $c['slow'],
			$c['steady'] + $c['dip'],
			$c['low']
		);
		$bad = (int) ( Pages::report()['bad_lines'] ?? 0 );
		if ( $bad > 0 ) {
			/* translators: %d: how many lines of the file could not be read. */
			$text .= ' ' . sprintf( __( '%d lines of the file could not be read.', 'performant-content-decay-alerts' ), $bad );
		}
		\WP_CLI::success( $text );
	}

	/**
	 * The phase a progress report is in, 1 to 5: dates, current, previous, year-ago, judging.
	 *
	 * @param array<string,mixed> $progress The job's progress.
	 */
	private static function phase( array $progress ): int {
		$step = (string) ( $progress['step'] ?? 'dates' );
		if ( 'dates' === $step ) {
			return 1;
		}
		if ( 'read' === $step ) {
			$order = array(
				'current'  => 2,
				'previous' => 3,
				'year'     => 4,
			);
			return $order[ (string) ( $progress['period'] ?? 'current' ) ] ?? 2;
		}
		return 5;
	}

	/**
	 * Say how the check ended, and exit 1 unless it finished.
	 *
	 * @param string $result finished, cancelled, crashed or a stop reason.
	 */
	private function report_result( string $result ): void {
		if ( 'finished' === $result ) {
			\WP_CLI::success( Status::header()['text'] );
			return;
		}
		if ( 'cancelled' === $result ) {
			\WP_CLI::error( __( 'The check was cancelled.', 'performant-content-decay-alerts' ) );
			return;
		}
		if ( 'crashed' === $result ) {
			\WP_CLI::error( __( 'The check stopped on an error; see Tools → Content Decay.', 'performant-content-decay-alerts' ) );
			return;
		}
		\WP_CLI::error( Status::header()['text'] );
	}

	/**
	 * Create the table if it's missing (an older multisite site gets it here), or stop.
	 */
	private function ensure_table(): void {
		if ( Lifecycle::cleaned() ) {
			\WP_CLI::error( Lifecycle::cleaned_message() );
		}
		$error = Lifecycle::ensure();
		if ( '' !== $error ) {
			/* translators: %s: the database error. */
			\WP_CLI::error( sprintf( __( "The plugin's table could not be created: %s", 'performant-content-decay-alerts' ), $error ) );
		}
	}

	/**
	 * A wrong argument: print the message, exit 2.
	 *
	 * @param string $message What to say.
	 */
	private function usage_error( string $message ): void {
		\WP_CLI::error( $message, false );
		\WP_CLI::halt( 2 );
	}

	/**
	 * The rows of a status, in report order, read a page at a time.
	 *
	 * @param string $status flagged or a stored status.
	 * @return array<int,array<string,mixed>>
	 */
	private function items( string $status ): array {
		$has_year = ! empty( Pages::report()['has_year'] );
		$items    = array();
		$paged    = 1;
		do {
			$page = Pages::all(
				array(
					'status'   => $status,
					'per_page' => self::PAGE,
					'paged'    => $paged,
				)
			)['rows'];
			foreach ( $page as $row ) {
				$items[] = CsvWriter::fields( $row, $has_year );
			}
			$short = count( $page ) < self::PAGE;
			++$paged;
		} while ( ! $short );
		return $items;
	}
}
