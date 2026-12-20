<?php
/**
 * The two emails a weekly check may send (SPEC §8 F5): pages that started losing clicks, and "can't read Search Console".
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Google\Credentials;

/**
 * Called only by CheckJob, in the last batch of a weekly check or its retry: at most one wp_mail() call.
 */
final class Email {

	private const LISTED = 10;

	/**
	 * A weekly check finished: email the flagged pages nobody has been told about.
	 */
	public static function after_weekly_check(): void {
		$rows = Pages::to_notify();
		if ( array() === $rows ) {
			Status::update_state( array( 'email_failed' => false ) );
			return;
		}
		$total   = count( $rows );
		$subject = sprintf(
			/* translators: 1: the site name, 2: how many pages. */
			_n( '[%1$s] %2$s page started losing clicks', '[%1$s] %2$s pages started losing clicks', $total, 'performant-content-decay-alerts' ),
			self::site_name(),
			number_format_i18n( $total )
		);
		$sent = self::send( $subject, self::body( $rows ) );
		if ( $sent ) {
			Pages::mark_notified( array_column( $rows, 'id' ) );
			Events::record( 'email', 'sent', 'ok', array( 'pages' => $total ) );
		}
	}

	/**
	 * A weekly check stopped for lack of access: say so once, until a check has finished.
	 */
	public static function cant_read(): void {
		if ( ! empty( Status::state()['cant_read_sent'] ) ) {
			return;
		}
		$subject = sprintf(
			/* translators: %s: the site name. */
			__( "[%s] Content Decay Alerts can't read Search Console", 'performant-content-decay-alerts' ),
			self::site_name()
		);
		$property = (string) get_option( Credentials::PROPERTY_OPTION, '' );
		$key      = Credentials::get();
		$lines    = array(
			sprintf(
				/* translators: %s: the Search Console property. */
				__( 'The weekly check could not read Search Console: the key no longer has access to %s.', 'performant-content-decay-alerts' ),
				$property
			),
			sprintf(
				/* translators: 1: the service account's address, 2: the property. */
				__( 'In Search Console → Settings → Users and permissions, check that %1$s is a user of %2$s.', 'performant-content-decay-alerts' ),
				(string) ( $key['client_email'] ?? '' ),
				$property
			),
			'',
			self::footer(),
		);
		if ( self::send( $subject, implode( "\n", $lines ) ) ) {
			Status::update_state( array( 'cant_read_sent' => true ) );
		}
	}

	/**
	 * Send one plain-text message to the administration address; a failure is recorded, never raised.
	 *
	 * @param string $subject The subject.
	 * @param string $body    The body.
	 */
	private static function send( string $subject, string $body ): bool {
		$to = apply_filters( 'perfdecay_email_to', get_option( 'admin_email' ) );
		if ( ! is_string( $to ) || ! is_email( $to ) || ! wp_mail( $to, $subject, $body ) ) {
			Status::update_state( array( 'email_failed' => true ) );
			Events::record( 'email', 'wp-mail-false', 'failed' );
			return false;
		}
		Status::update_state( array( 'email_failed' => false ) );
		return true;
	}

	/**
	 * The "started losing clicks" body.
	 *
	 * @param array<int,array<string,mixed>> $rows Every page to tell about, biggest loss first.
	 */
	private static function body( array $rows ): string {
		$rule  = Rule::from_filters();
		$lines = array();
		foreach ( array_slice( $rows, 0, self::LISTED ) as $row ) {
			$lines[] = self::line( $rule, $row );
		}
		$more = count( $rows ) - self::LISTED;
		if ( $more > 0 ) {
			/* translators: %s: how many more pages. */
			$lines[] = sprintf( __( 'and %s more', 'performant-content-decay-alerts' ), number_format_i18n( $more ) );
		}
		$counts = Pages::count_by_status();
		$others = max( 0, $counts['declining'] + $counts['recent'] + $counts['slow'] - count( $rows ) );
		if ( $others > 0 ) {
			$lines[] = '';
			$lines[] = sprintf(
				/* translators: %s: how many pages. */
				_n( '%s other page is still losing clicks.', '%s other pages are still losing clicks.', $others, 'performant-content-decay-alerts' ),
				number_format_i18n( $others )
			);
		}
		$lines[] = '';
		/* translators: %s: the address of the screen. */
		$lines[] = sprintf( __( 'See the list: %s', 'performant-content-decay-alerts' ), Screen::url() );
		$lines[] = self::footer();
		return implode( "\n", $lines );
	}

	/**
	 * One page's line.
	 *
	 * @param Rule                $rule The rule, for the status label.
	 * @param array<string,mixed> $row  The page row.
	 */
	private static function line( Rule $rule, array $row ): string {
		$status = (string) $row['status'];
		$post   = (int) $row['object_id'] > 0 ? get_post( (int) $row['object_id'] ) : null;
		$title  = $post ? get_the_title( $post ) : '';
		$name   = '' !== $title ? wp_specialchars_decode( $title, ENT_QUOTES ) : (string) $row['url'];
		$year   = 'year' === Rule::reference( $status );
		$ref    = (int) ( $year ? $row['year_clicks'] : $row['prev_clicks'] );
		$cur    = (int) $row['cur_clicks'];
		$when   = $year
			? __( 'a year ago', 'performant-content-decay-alerts' )
			: __( 'in the 28 days before', 'performant-content-decay-alerts' );
		return '- ' . $name . ' (' . $rule->label( $status ) . '): '
			/* translators: 1: clicks now, 2: clicks in the reference period, 3: "a year ago" or "in the 28 days before". */
			. sprintf( __( '%1$s clicks, was %2$s %3$s', 'performant-content-decay-alerts' ), number_format_i18n( $cur ), number_format_i18n( $ref ), $when );
	}

	/**
	 * The line that says where to switch the email off.
	 */
	private static function footer(): string {
		return sprintf(
			/* translators: %s: the address of the Connection tab. */
			__( "To stop these emails, untick 'Email me when pages start losing clicks' on %s.", 'performant-content-decay-alerts' ),
			Screen::url( 'connection' )
		);
	}

	/**
	 * The site name as plain text.
	 */
	private static function site_name(): string {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
