<?php
/**
 * The import: a stored Search Console export read into staging rows, judged and swapped (SPEC §8 F6).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Jobs;

use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Finalizer;
use Performant\ContentDecayAlerts\Import\CsvReader;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\PageMatcher;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Rule;
use Performant\ContentDecayAlerts\Status;

/**
 * The job. It makes no request and sends no email; the file is deleted however the job ends.
 */
final class ImportJob {

	private const LINES = 500;

	/**
	 * Register the job with the runner.
	 */
	public static function register(): void {
		Jobs::register(
			'import',
			array(
				'batch'      => array( self::class, 'batch' ),
				'cleanup'    => array( self::class, 'cleanup' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * Start an import of a stored file. Any refusal deletes the file.
	 *
	 * @param string $path          The stored file.
	 * @param string $compared_with previous or year.
	 * @return string|\WP_Error The job id.
	 */
	public static function start( string $path, string $compared_with ) {
		$error = null;
		if ( ! in_array( $compared_with, array( 'previous', 'year' ), true ) ) {
			$error = new \WP_Error( 'rest_invalid_param', __( 'Choose what the file compares with.', 'performant-content-decay-alerts' ), array( 'status' => 400 ) );
		} elseif ( 'none' !== Status::connection() ) {
			$error = new \WP_Error( 'perfdecay_has_key', __( 'Disconnect Google first to import a file.', 'performant-content-decay-alerts' ), array( 'status' => 409 ) );
		} else {
			$id = Jobs::start(
				'import',
				array(
					'path'          => $path,
					'compared_with' => $compared_with,
				)
			);
			if ( ! is_wp_error( $id ) ) {
				return $id;
			}
			$error = $id;
		}
		wp_delete_file( $path );
		return $error;
	}

	/**
	 * One batch of the job.
	 *
	 * @param array<string,mixed> $cursor The saved cursor.
	 * @param array<string,mixed> $args   path and compared_with.
	 * @return array<string,mixed> cursor, progress, done and result.
	 */
	public static function batch( array $cursor, array $args = array() ): array {
		$path = (string) ( $args['path'] ?? '' );
		$ref  = (string) ( $args['compared_with'] ?? 'previous' );
		$step = (string) ( $cursor['step'] ?? 'clean' );

		if ( 'clean' === $step ) {
			$cursor = self::clean( $path, $ref );
		} elseif ( 'read' === $step ) {
			$cursor = self::read( $cursor, $path, $ref );
		} elseif ( 'judge' === $step ) {
			$cursor = Finalizer::judge_batch( $cursor );
			if ( ! empty( $cursor['done'] ) ) {
				$cursor['step'] = 'swap';
			}
			unset( $cursor['done'] );
		} else {
			self::swap( $cursor, $ref );
			return self::ended( $cursor, $path, 'finished' );
		}
		if ( isset( $cursor['stop'] ) ) {
			Pages::delete_staging();
			return self::ended( $cursor, $path, (string) $cursor['stop'] );
		}
		return array(
			'cursor'   => $cursor,
			'progress' => self::progress( $cursor ),
		);
	}

	/**
	 * Clean-up when the job is cancelled, crashes or the plugin is deactivated: no staging rows, no file.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param array<string,mixed> $args   The job's arguments.
	 * @param string              $why    cancelled, crashed or deactivated.
	 */
	public static function cleanup( array $cursor = array(), array $args = array(), string $why = 'crashed' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		Pages::delete_staging();
		if ( ! empty( $args['path'] ) ) {
			wp_delete_file( (string) $args['path'] );
		}
		if ( 'cancelled' === $why ) {
			Events::record( 'import', 'cancelled', 'cancelled' );
		}
	}

	/**
	 * Step 1: remove what a dead job left and fix the day and the rules.
	 *
	 * @param string $path The stored file.
	 * @param string $ref  previous or year.
	 * @return array<string,mixed>
	 */
	private static function clean( string $path, string $ref ): array {
		Pages::delete_staging();
		Lifecycle::clear_imports( $path );
		return array(
			'step'     => 'read',
			'offset'   => 0,
			'lines'    => 0,
			'kept'     => 0,
			'skipped'  => 0,
			'bad'      => 0,
			'cut'      => array(
				'current' => false,
				$ref      => false,
			),
			'day'      => wp_date( 'Y-m-d' ),
			'rules'    => Rule::from_filters()->numbers(),
			'after_id' => 0,
			'periods'  => array( 'current', $ref ),
			'has_year' => false,
		);
	}

	/**
	 * Step 2: up to 500 lines, kept and staged in both periods.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param string              $path   The stored file.
	 * @param string              $ref    previous or year.
	 * @return array<string,mixed>
	 */
	private static function read( array $cursor, string $path, string $ref ): array {
		if ( ! is_file( $path ) ) {
			$cursor['stop'] = 'file-lost';
			return $cursor;
		}
		$max  = Pages::max_rows();
		$read = CsvReader::read( $path, (int) $cursor['offset'], min( self::LINES, $max - (int) $cursor['lines'] ) );

		$current = array();
		$other   = array();
		foreach ( $read['rows'] as $row ) {
			if ( ! PageMatcher::on_this_site( $row['url'] ) ) {
				++$cursor['skipped'];
			} elseif ( ! apply_filters( 'perfdecay_skip_url', false, $row['url'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName
				$current[] = self::numbers( $row, 'cur' );
				$other[]   = self::numbers( $row, 'ref' );
			}
		}
		Pages::stage( 'current', $current );
		Pages::stage( $ref, $other );

		$cursor['kept']  += count( $current );
		$cursor['bad']   += $read['bad'];
		$cursor['lines'] += count( $read['rows'] ) + $read['bad'];
		$cursor['offset'] = $read['offset'];
		$cursor['max']    = $max;

		$capped = $cursor['lines'] >= $max;
		if ( $capped && ! $read['eof'] ) {
			$cursor['cut'] = array(
				'current' => true,
				$ref      => true,
			);
		}
		if ( ! $read['eof'] && ! $capped ) {
			return $cursor;
		}
		if ( 0 === $cursor['kept'] ) {
			$cursor['stop'] = 'no-pages';
		} else {
			$cursor['step'] = 'judge';
		}
		return $cursor;
	}

	/**
	 * One period's numbers of a row, in the shape Pages::stage() takes.
	 *
	 * @param array<string,mixed> $row    A row from CsvReader.
	 * @param string              $prefix cur or ref.
	 * @return array<string,mixed>
	 */
	private static function numbers( array $row, string $prefix ): array {
		return array(
			'url'         => $row['url'],
			'clicks'      => $row[ "{$prefix}_clicks" ],
			'impressions' => $row[ "{$prefix}_impr" ],
			'position'    => $row[ "{$prefix}_pos" ],
		);
	}

	/**
	 * Step 4: the report's facts, then the swap.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param string              $ref    previous or year.
	 * @throws \RuntimeException When the swap fails.
	 */
	private static function swap( array $cursor, string $ref ): void {
		$report = Finalizer::report(
			$cursor,
			array(
				'source'        => 'import',
				'end'           => null,
				'periods'       => null,
				'compared_with' => $ref,
				'max_rows'      => (int) ( $cursor['max'] ?? Pages::max_rows() ),
				'skipped'       => $cursor['skipped'],
				'bad_lines'     => $cursor['bad'],
			)
		);
		if ( ! Pages::swap( $report ) ) {
			throw new \RuntimeException( 'The report could not be swapped in.' );
		}
	}

	/**
	 * The job is over: record the result, delete the file, tell the runner.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @param string              $path   The stored file.
	 * @param string              $result finished, no-pages or file-lost.
	 * @return array<string,mixed>
	 */
	private static function ended( array $cursor, string $path, string $result ): array {
		wp_delete_file( $path );
		$changes = array(
			'last_import_result' => array(
				'result' => $result,
				'time'   => time(),
			),
		);
		if ( 'finished' === $result ) {
			$changes['failure'] = null;
		}
		Status::update_state( $changes );
		Events::record(
			'import',
			$result,
			'finished' === $result ? 'ok' : 'failed',
			array(
				'kept'    => (int) $cursor['kept'],
				'skipped' => (int) $cursor['skipped'],
				'bad'     => (int) $cursor['bad'],
			)
		);
		return array(
			'cursor'   => $cursor,
			'progress' => self::progress( $cursor ),
			'done'     => true,
			'result'   => $result,
		);
	}

	/**
	 * What GET /status shows.
	 *
	 * @param array<string,mixed> $cursor The cursor.
	 * @return array<string,mixed>
	 */
	private static function progress( array $cursor ): array {
		return array(
			'step'        => $cursor['step'] ?? 'clean',
			'period'      => 'current',
			'rows_read'   => (int) ( $cursor['lines'] ?? 0 ),
			'rows_judged' => (int) ( $cursor['after_id'] ?? 0 ),
		);
	}
}
