<?php
/**
 * The list of pages on the Losing clicks and All pages tabs (SPEC §8 F4).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Admin;

use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Hints;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Rule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * WordPress's own list table: server-rendered, 50 a page, no script.
 */
final class PagesTable extends \WP_List_Table {

	private const PER_PAGE = 50;

	/**
	 * The stored report.
	 *
	 * @var array<string,mixed>
	 */
	private array $report;

	/**
	 * The request arguments.
	 *
	 * @var array<string,mixed>
	 */
	private array $query;

	/**
	 * Whether this is the All pages tab.
	 *
	 * @var bool
	 */
	private bool $all;

	/**
	 * The rule the report was judged with.
	 *
	 * @var Rule
	 */
	private Rule $rule;

	/**
	 * Live rows per status.
	 *
	 * @var array<string,int>
	 */
	private array $counts = array();

	/**
	 * The running job, or null.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $job;

	/**
	 * Posts of this page of rows, by id.
	 *
	 * @var array<int,\WP_Post>
	 */
	private array $posts = array();

	/**
	 * Build the table.
	 *
	 * @param array<string,mixed> $report The stored report.
	 * @param array<string,mixed> $query  The request arguments.
	 * @param bool                $all    True for All pages.
	 */
	public function __construct( array $report, array $query, bool $all ) {
		parent::__construct(
			array(
				'singular' => 'page',
				'plural'   => 'pages',
				'screen'   => 'perfdecay-' . ( $all ? 'all' : 'losing' ),
			)
		);
		$this->report = $report;
		$this->query  = $query;
		$this->all    = $all;
		$this->rule   = Screen::rule( $report );
		$this->job    = Jobs::status();
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'          => '<input type="checkbox" />',
			'page'        => __( 'Page', 'performant-content-decay-alerts' ),
			'status'      => __( 'Status', 'performant-content-decay-alerts' ),
			'what'        => __( 'What changed', 'performant-content-decay-alerts' ),
			'clicks'      => __( 'Clicks', 'performant-content-decay-alerts' ),
			'lost'        => __( 'Clicks lost', 'performant-content-decay-alerts' ),
			'impressions' => __( 'Impressions', 'performant-content-decay-alerts' ),
			'position'    => __( 'Position', 'performant-content-decay-alerts' ),
			'flagged'     => __( 'Flagged since', 'performant-content-decay-alerts' ),
		);
	}

	/**
	 * Bulk actions; assets/screen.js sends them to POST /pages/ignore (at most 50 rows a page).
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		return array(
			'ignore'   => __( 'Ignore', 'performant-content-decay-alerts' ),
			'unignore' => __( 'Stop ignoring', 'performant-content-decay-alerts' ),
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_cb( $item ): string {
		$id = 'perfdecay-cb-' . (int) $item['id'];
		/* translators: %s: the page's address. */
		$name = sprintf( __( 'Select %s', 'performant-content-decay-alerts' ), (string) $item['url'] );
		return '<label class="label-covers-full-cell" for="' . esc_attr( $id ) . '"><span class="screen-reader-text">' . esc_html( $name ) . '</span></label>'
			. '<input type="checkbox" name="ids[]" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) $item['id'] ) . '" />';
	}

	/**
	 * The Ignore or Stop ignoring row action; disabled while a job runs.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	private function ignore_action( array $item ): string {
		$ignored = 'ignored' === $item['status'];
		$busy    = null !== $this->job;
		return $this->row_actions(
			array(
				'ignore' => sprintf(
					'<button type="button" class="button-link perfdecay-ignore" data-id="%d" data-ignored="%d"%s>%s</button>',
					(int) $item['id'],
					$ignored ? 0 : 1,
					$busy ? ' disabled title="' . esc_attr__( 'A check is running', 'performant-content-decay-alerts' ) . '"' : '',
					esc_html( $ignored ? __( 'Stop ignoring', 'performant-content-decay-alerts' ) : __( 'Ignore', 'performant-content-decay-alerts' ) )
				),
			),
			true
		);
	}

	/**
	 * Sortable columns, on All pages only.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		if ( ! $this->all ) {
			return array();
		}
		return array(
			'clicks' => array( 'cur_clicks', true ),
			'lost'   => array( 'lost', true ),
		);
	}

	/**
	 * Read this page of rows.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'page' );
		$paged                 = max( 1, (int) ( $this->query['paged'] ?? 1 ) );
		if ( $this->all ) {
			$result = Pages::all(
				array(
					'status'   => (string) ( $this->query['status'] ?? '' ),
					'search'   => (string) ( $this->query['s'] ?? '' ),
					'orderby'  => (string) ( $this->query['orderby'] ?? '' ),
					'order'    => (string) ( $this->query['order'] ?? '' ),
					'paged'    => $paged,
					'per_page' => self::PER_PAGE,
				)
			);
		} else {
			$result = Pages::flagged( $paged, self::PER_PAGE );
		}
		$this->items = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
		$this->prime_posts();
	}

	/**
	 * One cache call for the page's posts.
	 */
	private function prime_posts(): void {
		$ids = array();
		foreach ( $this->items as $row ) {
			if ( (int) $row['object_id'] > 0 ) {
				$ids[] = (int) $row['object_id'];
			}
		}
		if ( ! $ids ) {
			return;
		}
		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$this->posts[ $id ] = $post;
			}
		}
	}

	/**
	 * The tools above the table: the All pages status filter and the Download CSV button.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		if ( $this->all ) {
			$this->status_filter();
		}
		if ( $this->get_pagination_arg( 'total_items' ) > 0 ) {
			echo '<div class="alignleft actions"><a class="button" href="' . esc_url( Download::url( $this->download_query() ) ) . '">' . esc_html__( 'Download CSV', 'performant-content-decay-alerts' ) . '</a></div>';
		}
	}

	/**
	 * The screen's arguments the file follows.
	 *
	 * @return array<string,mixed>
	 */
	private function download_query(): array {
		$query = array( 'tab' => $this->all ? 'all' : 'losing' );
		if ( $this->all ) {
			foreach ( array( 'status', 's', 'orderby', 'order' ) as $key ) {
				$query[ $key ] = (string) ( $this->query[ $key ] ?? '' );
			}
		}
		return $query;
	}

	/**
	 * The status dropdown above the All pages table.
	 */
	private function status_filter(): void {
		$current = (string) ( $this->query['status'] ?? '' );
		$options = array(
			''        => __( 'All', 'performant-content-decay-alerts' ),
			'flagged' => __( 'Flagged', 'performant-content-decay-alerts' ),
		);
		foreach ( Pages::STATUSES as $status ) {
			$options[ $status ] = $this->rule->label( $status );
		}
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="perfdecay-status">' . esc_html__( 'Filter by status', 'performant-content-decay-alerts' ) . '</label><select name="status" id="perfdecay-status">';
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'performant-content-decay-alerts' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * The text of the empty table.
	 */
	public function no_items(): void {
		$this->counts = Pages::count_by_status();
		if ( 0 === array_sum( $this->counts ) ) {
			esc_html_e( 'Search Console shows no pages for this site in these periods.', 'performant-content-decay-alerts' );
		} elseif ( $this->all ) {
			esc_html_e( 'No pages match.', 'performant-content-decay-alerts' );
		} else {
			echo esc_html(
				sprintf(
					/* translators: 1: steady pages, 2: pages with too few clicks. */
					__( 'No page is losing clicks by this rule. %1$d are steady, %2$d have too few clicks to judge.', 'performant-content-decay-alerts' ),
					( $this->counts['steady'] ?? 0 ) + ( $this->counts['dip'] ?? 0 ),
					$this->counts['low'] ?? 0
				)
			);
		}
	}

	/**
	 * Page column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_page( $item ): string {
		$url  = (string) $item['url'];
		$post = $this->posts[ (int) $item['object_id'] ] ?? null;
		if ( ! $post ) {
			return esc_html( $url ) . '<br /><a href="' . esc_url( $url ) . '">' . esc_html__( 'View', 'performant-content-decay-alerts' ) . '</a>' . $this->ignore_action( $item );
		}
		$title = get_the_title( $post );
		$out   = '<strong>' . esc_html( '' !== $title ? $title : __( '(no title)', 'performant-content-decay-alerts' ) ) . '</strong><br />';
		$links = array();
		$edit  = current_user_can( 'edit_post', $post->ID ) ? get_edit_post_link( $post->ID ) : '';
		if ( $edit ) {
			$links[] = '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'performant-content-decay-alerts' ) . '</a>';
		}
		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'View', 'performant-content-decay-alerts' ) . '</a>';
		$out    .= implode( ' | ', $links ) . '<br />' . esc_html( $url ) . '<br />';
		$out    .= esc_html(
			sprintf(
				/* translators: %s: the post's last-updated date. */
				__( 'Updated %s', 'performant-content-decay-alerts' ),
				mysql2date( (string) get_option( 'date_format' ), $post->post_modified )
			)
		);
		if ( $this->modified_in_period( $post ) ) {
			$out .= esc_html__( ' (inside the period: its effect may not show yet)', 'performant-content-decay-alerts' );
		}
		return $out . $this->ignore_action( $item );
	}

	/**
	 * Whether the post changed inside the current period of a Google report.
	 *
	 * @param \WP_Post $post The post.
	 */
	private function modified_in_period( \WP_Post $post ): bool {
		$current = $this->report['periods']['current'] ?? null;
		if ( 'google' !== ( $this->report['source'] ?? '' ) || ! is_array( $current ) || count( $current ) < 2 ) {
			return false;
		}
		$day = substr( $post->post_modified, 0, 10 );
		return $day >= $current[0] && $day <= $current[1];
	}

	/**
	 * Status column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_status( $item ): string {
		$out = esc_html( $this->rule->label( (string) $item['status'] ) );
		if ( ! empty( $item['flagged_since'] ) && ( $this->report['day'] ?? null ) === $item['flagged_since'] ) {
			$out .= ' <strong>' . esc_html__( 'new', 'performant-content-decay-alerts' ) . '</strong>';
		}
		$note = $this->rule->note( (string) $item['status'], (int) $item['year_clicks'] );
		return '' === $note ? $out : $out . '<br /><span class="description">' . esc_html( $note ) . '</span>';
	}

	/**
	 * What changed column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_what( $item ): string {
		if ( ! Rule::is_flagged( (string) $item['status'] ) ) {
			return '—';
		}
		$hint = (string) ( $item['hint'] ?? '' );
		if ( '' === $hint ) {
			return esc_html__( 'Below the pages read: impressions unknown', 'performant-content-decay-alerts' );
		}
		$out   = '<strong>' . esc_html( Hints::label( $hint ) ) . '</strong><br />' . esc_html( Hints::fix( $hint ) );
		$guide = Hints::guide( $hint );
		return $guide ? $out . ' <a href="' . esc_url( $guide ) . '">' . esc_html__( 'Learn more', 'performant-content-decay-alerts' ) . '</a>' : $out;
	}

	/**
	 * Clicks column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_clicks( $item ): string {
		return esc_html( $this->compare( $item, 'clicks', 0, true ) );
	}

	/**
	 * Clicks lost column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_lost( $item ): string {
		return esc_html( number_format_i18n( (int) $item['lost'] ) );
	}

	/**
	 * Impressions column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_impressions( $item ): string {
		return esc_html( $this->compare( $item, 'impr', 0, false ) );
	}

	/**
	 * Position column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_position( $item ): string {
		return esc_html( $this->compare( $item, 'pos', 1, false ) );
	}

	/**
	 * Flagged since column.
	 *
	 * @param array<string,mixed> $item The row.
	 */
	public function column_flagged( $item ): string {
		$date = empty( $item['flagged_since'] ) ? '' : Screen::date( (string) $item['flagged_since'] );
		return '' === $date ? '—' : esc_html( $date );
	}

	/**
	 * "current, was reference" for one measure.
	 *
	 * @param array<string,mixed> $row      The row.
	 * @param string              $measure  clicks, impr or pos.
	 * @param int                 $decimals Decimals shown.
	 * @param bool                $worded   Whether to say which period (the Clicks column).
	 */
	private function compare( array $row, string $measure, int $decimals, bool $worded ): string {
		$ref = Rule::reference( (string) $row['status'] );
		if ( null === $ref ) {
			$ref = empty( $this->report['periods']['previous'] ) ? 'year' : 'previous';
		}
		$cur = $this->number( $row[ 'cur_' . $measure ] ?? null, $decimals );
		$was = $this->number( $row[ ( 'year' === $ref ? 'year_' : 'prev_' ) . $measure ] ?? null, $decimals );
		if ( ! $worded ) {
			/* translators: 1: the number now, 2: the earlier number. */
			return '—' === $was ? $cur : sprintf( __( '%1$s, was %2$s', 'performant-content-decay-alerts' ), $cur, $was );
		}
		if ( 'previous' === $ref ) {
			/* translators: 1: clicks now, 2: clicks in the 28 days before. */
			return sprintf( __( '%1$s, was %2$s in the 28 days before', 'performant-content-decay-alerts' ), $cur, $was );
		}
		if ( 'import' === ( $this->report['source'] ?? '' ) ) {
			/* translators: 1: clicks now, 2: clicks a year earlier. */
			return sprintf( __( '%1$s, was %2$s a year earlier', 'performant-content-decay-alerts' ), $cur, $was );
		}
		/* translators: 1: clicks now, 2: clicks a year ago. */
		return sprintf( __( '%1$s, was %2$s a year ago', 'performant-content-decay-alerts' ), $cur, $was );
	}

	/**
	 * A number for display; a null is a dash.
	 *
	 * @param mixed $value    The stored value.
	 * @param int   $decimals Decimals.
	 */
	private function number( $value, int $decimals ): string {
		return null === $value ? '—' : number_format_i18n( (float) $value, $decimals );
	}
}
