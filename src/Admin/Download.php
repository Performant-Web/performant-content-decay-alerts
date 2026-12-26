<?php
/**
 * The Download CSV request: checks, headers and the streamed file (SPEC §8 F9).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Admin;

use Performant\ContentDecayAlerts\Export\CsvWriter;
use Performant\ContentDecayAlerts\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the live rows 1,000 at a time and writes them as they come, so memory stays flat. Changes nothing.
 */
final class Download {

	public const ACTION = 'perfdecay_download';

	private const CHUNK = 1000;

	/**
	 * Hook the handler for logged-in and logged-out requests; both reach the capability check.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The link of the Download CSV button for a screen's request arguments.
	 *
	 * @param array<string,mixed> $query tab, status, s, orderby, order.
	 */
	public static function url( array $query ): string {
		$args = array( 'action' => self::ACTION );
		foreach ( array( 'tab', 'status', 's', 'orderby', 'order' ) as $key ) {
			if ( isset( $query[ $key ] ) && '' !== (string) $query[ $key ] ) {
				$args[ $key ] = (string) $query[ $key ];
			}
		}
		$args['_wpnonce'] = wp_create_nonce( self::ACTION );
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * The request: capability, nonce, then the file.
	 */
	public static function handle(): void {
		if ( ! current_user_can( Screen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to download this report.', 'performant-content-decay-alerts' ), '', array( 'response' => 403 ) );
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to download this report.', 'performant-content-decay-alerts' ), '', array( 'response' => 403 ) );
		}
		$args = array();
		foreach ( array( 'tab', 'status', 's', 'orderby', 'order' ) as $key ) {
			$args[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $out ) {
			wp_die( esc_html( self::message( 500 ) ), '', array( 'response' => 500 ) );
		}
		$status = self::stream( $args, $out, array( self::class, 'send_headers' ), true );
		if ( 200 !== $status ) {
			wp_die( esc_html( self::message( $status ) ), '', array( 'response' => (int) $status ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Write the file into a handle.
	 *
	 * @param array<string,mixed> $args   tab, status, s, orderby, order.
	 * @param resource            $handle An open stream.
	 * @param callable|null       $before Called once, just before the first byte is written.
	 * @param bool                $flush  Whether to flush output after each chunk.
	 * @return int 200, 400 (arguments) or 409 (no live rows); nothing is written for those two.
	 */
	public static function stream( array $args, $handle, ?callable $before = null, bool $flush = false ): int {
		$query = self::query( $args );
		if ( null === $query ) {
			return 400;
		}
		$rows = Pages::chunk( $query, 0, self::CHUNK + 1 );
		if ( ! $rows && ! Pages::has_live_rows() ) {
			return 409;
		}
		if ( null !== $before ) {
			$before();
		}
		CsvWriter::start( $handle );
		$has_year = ! empty( Pages::report()['has_year'] );
		$offset   = 0;
		while ( true ) {
			$more = count( $rows ) > self::CHUNK;
			CsvWriter::write( $handle, array_slice( $rows, 0, self::CHUNK ), $has_year );
			if ( $flush ) {
				flush();
			}
			if ( ! $more ) {
				return 200;
			}
			$offset += self::CHUNK;
			$rows    = Pages::chunk( $query, $offset, self::CHUNK + 1 );
		}
	}

	/**
	 * The list arguments of a request, or null when one is not valid.
	 *
	 * @param array<string,mixed> $args tab, status, s, orderby, order.
	 * @return array<string,string>|null
	 */
	private static function query( array $args ): ?array {
		$tab     = (string) ( $args['tab'] ?? '' );
		$status  = (string) ( $args['status'] ?? '' );
		$orderby = (string) ( $args['orderby'] ?? '' );
		$order   = (string) ( $args['order'] ?? '' );
		if ( ! in_array( $tab, array( 'losing', 'all' ), true )
			|| ! in_array( $status, array_merge( array( '', 'flagged' ), Pages::STATUSES ), true )
			|| ! in_array( $orderby, array( '', 'lost', 'cur_clicks' ), true )
			|| ! in_array( $order, array( '', 'asc', 'desc' ), true ) ) {
			return null;
		}
		if ( 'losing' === $tab ) {
			return array( 'status' => 'flagged' );
		}
		return array(
			'status'  => $status,
			'search'  => (string) ( $args['s'] ?? '' ),
			'orderby' => $orderby,
			'order'   => $order,
		);
	}

	/**
	 * The refusal's text.
	 *
	 * @param int $status 400, 409 or 500.
	 */
	private static function message( int $status ): string {
		if ( 500 === $status ) {
			return __( 'The download could not be started. Please try again.', 'performant-content-decay-alerts' );
		}
		return 409 === $status
			? __( 'There is no report to download yet.', 'performant-content-decay-alerts' )
			: __( "This download link isn't valid. Open the screen and press Download CSV again.", 'performant-content-decay-alerts' );
	}

	/**
	 * The file's headers.
	 */
	public static function send_headers(): void {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$day  = (string) ( Pages::report()['day'] ?? '' );
		$name = sanitize_file_name( 'content-decay-' . $host . '-' . $day . '.csv' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
	}
}
