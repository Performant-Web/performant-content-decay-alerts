<?php
/**
 * Tools → Content Decay: the screen, its tabs and the status header (SPEC §8 F4, F7).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Admin;

use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Rule;
use Performant\ContentDecayAlerts\Status;

/**
 * The one screen. Server-rendered; one script on this screen only, and nothing runs on any other admin screen.
 */
final class Screen {

	public const SLUG = 'performant-content-decay-alerts';

	/**
	 * What Lifecycle::ensure() returned on this visit.
	 *
	 * @var string
	 */
	private static string $table_error = '';

	/**
	 * Hook the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * The capability that opens the screen (SPEC §8).
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfdecay_capability', 'manage_options' );
	}

	/**
	 * Add Tools → Content Decay.
	 */
	public static function add_menu(): void {
		$hook = add_management_page(
			__( 'Content Decay', 'performant-content-decay-alerts' ),
			__( 'Content Decay', 'performant-content-decay-alerts' ),
			self::capability(),
			self::SLUG,
			array( self::class, 'page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * The screen's script, on our screen only (§10: no asset on other admin screens).
	 *
	 * @param string $hook The admin page's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_script( 'perfdecay-screen', plugins_url( 'assets/screen.js', PERFDECAY_FILE ), array( 'wp-api-fetch' ), PERFDECAY_VERSION, true );
	}

	/**
	 * On our screen only: make sure the table exists, then read the saved state once.
	 */
	public static function load(): void {
		self::$table_error = Lifecycle::ensure();
		Status::prime();
	}

	/**
	 * The tabs: slug => label.
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		return array(
			'losing'     => __( 'Losing clicks', 'performant-content-decay-alerts' ),
			'all'        => __( 'All pages', 'performant-content-decay-alerts' ),
			'connection' => __( 'Connection', 'performant-content-decay-alerts' ),
		);
	}

	/**
	 * The screen's address, for a tab.
	 *
	 * @param string $tab Tab slug.
	 */
	public static function url( string $tab = 'losing' ): string {
		$args = array( 'page' => self::SLUG );
		if ( 'losing' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * The menu's callback: print the screen for this request.
	 */
	public static function page(): void {
		self::render();
	}

	/**
	 * Print the screen.
	 *
	 * @param array<string,mixed>|null $query The request arguments; $_GET when null.
	 */
	public static function render( ?array $query = null ): void {
		$query = null === $query ? wp_unslash( $_GET ) : $query; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a tab and filters only.
		$tabs  = self::tabs();
		$tab   = isset( $query['tab'] ) && isset( $tabs[ $query['tab'] ] ) ? (string) $query['tab'] : 'losing';

		echo '<div class="wrap"><h1>' . esc_html__( 'Content Decay', 'performant-content-decay-alerts' ) . '</h1>';
		self::header_box();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		if ( 'connection' === $tab ) {
			ConnectionTab::render();
		}
		$report = Pages::report();
		if ( 'connection' !== $tab && $report ) {
			self::report_line( $report );
			self::table( $report, $query, 'all' === $tab );
		}
		echo '</div>';
	}

	/**
	 * The list, in its form.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @param array<string,mixed> $query  The request arguments.
	 * @param bool                $all    True for All pages.
	 */
	private static function table( array $report, array $query, bool $all ): void {
		$table = new PagesTable( $report, $query, $all );
		$table->prepare_items();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $all ? 'all' : 'losing' ) . '" />';
		if ( $all ) {
			$table->search_box( __( 'Search URLs', 'performant-content-decay-alerts' ), 'perfdecay-search' );
		}
		$table->display();
		echo '</form>';
	}

	/**
	 * The status header, with the links the grey states need.
	 */
	private static function header_box(): void {
		$line    = Status::header( self::$table_error );
		$classes = array(
			'green' => 'success',
			'amber' => 'warning',
			'red'   => 'error',
			'grey'  => 'info',
		);
		echo '<div class="notice notice-' . esc_attr( $classes[ $line['colour'] ] ?? 'info' ) . ' inline"><p>' . esc_html( $line['text'] ) . '</p>';
		if ( '' !== $line['fix'] ) {
			echo '<p>' . esc_html( $line['fix'] ) . '</p>';
		}
		if ( 'grey' === $line['colour'] ) {
			$connection = Status::connection();
			if ( 'none' === $connection ) {
				echo '<p>' . self::connection_link( __( 'Connect Search Console', 'performant-content-decay-alerts' ) ) . ' | ' . self::connection_link( __( 'Upload an export', 'performant-content-decay-alerts' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			} elseif ( 'key' === $connection ) {
				echo '<p>' . self::connection_link( __( 'Open the Connection tab', 'performant-content-decay-alerts' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			}
		}
		echo '</div>';
	}

	/**
	 * A link to the Connection tab.
	 *
	 * @param string $text Link text.
	 */
	private static function connection_link( string $text ): string {
		return '<a href="' . esc_url( self::url( 'connection' ) ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * The line stating the report, and "How this list is made".
	 *
	 * @param array<string,mixed> $report The stored report.
	 */
	private static function report_line( array $report ): void {
		if ( 'import' === ( $report['source'] ?? '' ) ) {
			$sentence = sprintf(
				/* translators: %s: the date of the upload. */
				__( 'From the export you uploaded on %s: two periods, as you chose them in Search Console.', 'performant-content-decay-alerts' ),
				self::date( (string) ( $report['day'] ?? '' ) )
			);
		} else {
			$sentence = sprintf(
				/* translators: %s: the last day counted. */
				__( 'Clicks from Google web search, 28 days to %s, against the 28 days before and the same 28 days a year earlier.', 'performant-content-decay-alerts' ),
				self::date( (string) ( $report['end'] ?? '' ) )
			);
		}
		$rule = self::rule( $report )->numbers();
		$how  = sprintf(
			/* translators: 1: minimum clicks, 2: minimum percentage lost, 3: standard deviations. */
			__( 'A page is listed when, against an earlier 28 days, it had at least %1$s clicks, lost at least %2$s%% of them, and lost more than chance explains (a fall of at least %3$s standard deviations). It is compared with the 28 days before and with the same 28 days a year earlier. A page that is down on the 28 days before but level with a year ago looks seasonal and is not listed. A page with fewer than %1$s clicks in each earlier period reads "Too few clicks to judge". The list is ordered by clicks lost.', 'performant-content-decay-alerts' ),
			number_format_i18n( $rule['min_clicks'] ),
			self::plain( $rule['min_drop'] ),
			self::plain( $rule['noise'] )
		);
		echo '<p>' . esc_html( $sentence ) . '</p><details><summary>' . esc_html__( 'How this list is made', 'performant-content-decay-alerts' ) . '</summary><p>' . esc_html( $how ) . '</p></details>';
	}

	/**
	 * A whole number without decimals, else as it is.
	 *
	 * @param int|float $value The number.
	 */
	private static function plain( $value ): string {
		return (string) $value;
	}

	/**
	 * The rule a report was judged with.
	 *
	 * @param array<string,mixed> $report The stored report.
	 */
	public static function rule( array $report ): Rule {
		$r = $report['rules'] ?? null;
		if ( is_array( $r ) && isset( $r['min_clicks'], $r['min_drop'], $r['noise'] ) ) {
			return Rule::from_numbers( $r['min_clicks'], $r['min_drop'], $r['noise'] );
		}
		return Rule::from_filters();
	}

	/**
	 * A Y-m-d day in the site's date format; '' when it isn't one.
	 *
	 * @param string $day Y-m-d.
	 */
	public static function date( string $day ): string {
		$date = date_create_immutable( $day . ' 12:00', wp_timezone() );
		return $date ? (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() ) : '';
	}
}
