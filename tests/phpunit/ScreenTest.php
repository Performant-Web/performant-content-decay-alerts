<?php
/**
 * The screen: Tools → Content Decay (SPEC §8 F4, F7).
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Tests\TestKey;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Status;

require_once dirname( __DIR__ ) . '/fixtures/seed-report.php';

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short fixtures read better on one line.

/**
 * Renders the screen on seeded reports.
 */
class ScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		Lifecycle::install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( Pages::REPORT_OPTION );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfdecay_google_key' );
		delete_option( Credentials::PROPERTY_OPTION );
	}

	public function tear_down() {
		Jobs::stop_all();
		delete_option( Pages::REPORT_OPTION );
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function render( array $query = array() ): string {
		ob_start();
		Screen::render( $query );
		return (string) ob_get_clean();
	}

	private function before( string $html, string $a, string $b ): bool {
		$x = strpos( $html, $a );
		$y = strpos( $html, $b );
		return false !== $x && false !== $y && $x < $y;
	}

	/**
	 * The table row that shows $path: from its `<tr` to its `</tr>`. Empty when the page is missing.
	 *
	 * @param string $html The rendered screen.
	 * @param string $path The page's path, as the report stores it.
	 */
	private function row( string $html, string $path ): string {
		$at = strpos( $html, home_url( $path ) );
		if ( false === $at ) {
			return '';
		}
		$start = strrpos( substr( $html, 0, $at ), '<tr' );
		$end   = strpos( $html, '</tr>', $at );
		return ( false === $start || false === $end ) ? '' : substr( $html, $start, $end - $start );
	}

	/**
	 * The first data row of the table, so an ordering test can name the row that comes first.
	 *
	 * @param string $html The rendered screen.
	 */
	private function first_row( string $html ): string {
		$body  = strpos( $html, '<tbody' );
		$start = false === $body ? false : strpos( $html, '<tr', $body );
		if ( false === $start ) {
			return '';
		}
		$end = strpos( $html, '</tr>', $start );
		return false === $end ? '' : substr( $html, $start, $end - $start );
	}

	public function test_losing_clicks_lists_the_flagged_pages_in_order() {
		perfdecay_test_seed_report( 'basic' );
		$html = $this->render();
		$this->assertTrue( $this->before( $html, '/gone/', '/guide-a/' ) );
		$this->assertTrue( $this->before( $html, '/guide-a/', '/guide-b/' ) );
		$this->assertTrue( $this->before( $html, '/guide-b/', '/new-post/' ) );
		$this->assertStringNotContainsString( '/steady/', $html );
		$this->assertSame( 3, substr_count( $html, 'Shown less often in search</strong>' ) );
		$this->assertSame( 1, substr_count( $html, 'Shown as often, clicked less</strong>' ) );
		$this->assertStringContainsString( 'Guide A', $html );
		$this->assertStringContainsString( 'Updated ', $html );
		$this->assertStringContainsString( 'post.php?post=', $html );
		$this->assertStringContainsString( '61, was 120 a year ago', $html );
		$this->assertStringContainsString( '24, was 50 in the 28 days before', $html );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'How this list is made', $html );
	}

	public function test_each_flagged_row_shows_its_own_hint() {
		perfdecay_test_seed_report( 'basic' );
		$html = $this->render();
		foreach ( array( '/gone/', '/guide-a/', '/new-post/' ) as $path ) {
			$row = $this->row( $html, $path );
			$this->assertStringContainsString( 'Shown less often in search</strong>', $row, $path );
			$this->assertStringNotContainsString( 'Shown as often, clicked less', $row, $path );
		}
		$row = $this->row( $html, '/guide-b/' );
		$this->assertStringContainsString( 'Shown as often, clicked less</strong>', $row );
		$this->assertStringNotContainsString( 'Shown less often in search', $row );
	}

	public function test_a_page_without_a_post_has_no_edit_link() {
		perfdecay_test_seed_report( 'basic' );
		$html = $this->render();
		$gone = substr( $html, (int) strpos( $html, '/gone/' ), 300 );
		$this->assertStringNotContainsString( 'post.php', $gone );
	}

	public function test_new_marks_rows_flagged_on_the_report_day() {
		perfdecay_test_seed_report( 'basic' );
		$this->assertStringContainsString( '<strong>new</strong>', $this->render() );
		perfdecay_test_seed_report( 'basic', array( 'day' => '2026-12-19' ) );
		$report        = Pages::report();
		$report['day'] = '2026-12-20';
		update_option( Pages::REPORT_OPTION, wp_json_encode( $report ), false );
		$this->assertStringNotContainsString( '<strong>new</strong>', $this->render() );
	}

	public function test_all_pages_filters_searches_and_sorts() {
		perfdecay_test_seed_report( 'basic' );
		$low = $this->render( array( 'tab' => 'all', 'status' => 'low' ) );
		$this->assertStringContainsString( '/tiny/', $low );
		$this->assertStringContainsString( "Fewer than 10 clicks in each earlier period, so a change can't be told from chance.", html_entity_decode( $low, ENT_QUOTES ) );
		$search = $this->render( array( 'tab' => 'all', 's' => 'guide' ) );
		$this->assertSame( 2, substr_count( $search, 'data-colname="Page"' ) );
		$sorted = $this->render( array( 'tab' => 'all', 'orderby' => 'cur_clicks', 'order' => 'desc' ) );
		$this->assertStringContainsString( '/growing/', $this->first_row( $sorted ) );
		$this->assertStringContainsString( 'No pages match.', $this->render( array( 'tab' => 'all', 's' => 'zzz' ) ) );
	}

	public function test_empty_states() {
		perfdecay_test_seed_report( 'basic' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'steady', lost = 0, flagged_since = NULL", Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertStringContainsString( 'No page is losing clicks by this rule. 8 are steady, 0 have too few', $this->render() );
		perfdecay_test_empty_table();
		$this->assertStringContainsString( 'Search Console shows no pages for this site in these periods.', $this->render() );
	}

	public function test_no_report_shows_the_grey_line_with_links() {
		$html = $this->render();
		$this->assertStringContainsString( 'No report yet.', $html );
		$this->assertStringContainsString( 'tab=connection', $html );
		$this->assertStringNotContainsString( '<table', $html );
	}

	public function test_no_key_and_no_report_links_the_empty_state_to_the_import_form() {
		$html = $this->render();
		$this->assertStringContainsString( 'No report yet.', $html );
		$this->assertStringContainsString( 'tab=connection#perfdecay-import', $html );
	}

	public function test_the_import_link_is_absent_once_a_key_is_saved_or_connected() {
		Credentials::store( Credentials::parse( TestKey::json() ) );
		$this->assertStringNotContainsString( '#perfdecay-import', $this->render() );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$this->assertStringNotContainsString( '#perfdecay-import', $this->render() );
	}

	public function test_download_button_is_on_both_list_tabs_with_live_rows_only() {
		perfdecay_test_seed_report( 'basic' );
		foreach ( array( 'losing', 'all' ) as $tab ) {
			$html = $this->render( array( 'tab' => $tab ) );
			$this->assertSame( 1, substr_count( $html, 'action=perfdecay_download' ), $tab );
			$this->assertStringContainsString( '_wpnonce=', $html );
		}
		perfdecay_test_empty_table();
		foreach ( array( 'losing', 'all' ) as $tab ) {
			$this->assertStringNotContainsString( 'perfdecay_download', $this->render( array( 'tab' => $tab ) ), $tab );
		}
	}

	public function test_render_stays_within_eight_queries() {
		global $wpdb;
		perfdecay_test_seed_report( 'basic' );
		perfdecay_test_seed_rows( 120 );
		wp_get_current_user();
		Screen::load(); // Primes the options, as the real page does before it renders.
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}

	public function test_render_with_a_running_job_stays_within_eight_queries() {
		global $wpdb;
		perfdecay_test_seed_report( 'basic' );
		perfdecay_test_seed_rows( 120 );
		$this->connect();
		Jobs::register(
			'count',
			array(
				'batch'   => static fn() => array( 'done' => true ),
				'cleanup' => static function () {},
			)
		);
		Jobs::start( 'count' );
		wp_get_current_user();
		Screen::load();
		$before = $wpdb->num_queries;
		$html   = $this->render( array( 'tab' => 'losing' ) );
		$this->assertStringContainsString( 'perfdecay-cancel', $html ); // Positive control: the job box is in the render.
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}

	public function test_a_subscriber_gets_no_menu_entry_and_no_capability() {
		global $submenu, $menu;
		$menu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		// Positive control: an administrator gets the entry, so the empty result below means something.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Screen::add_menu();
		$this->assertContains( Screen::SLUG, wp_list_pluck( $submenu['tools.php'] ?? array(), 2 ) );

		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		Screen::add_menu();
		$this->assertFalse( current_user_can( Screen::capability() ) );
		$this->assertNotContains( Screen::SLUG, wp_list_pluck( $submenu['tools.php'] ?? array(), 2 ) );
	}

	public function test_tabs_in_order() {
		$this->assertSame( array( 'losing', 'all', 'history', 'connection' ), array_keys( Screen::tabs() ) );
		$this->assertSame( array( 'Losing clicks', 'All pages', 'History', 'Connection' ), array_values( Screen::tabs() ) );
	}

	private function connect(): void {
		Credentials::store( Credentials::parse( TestKey::json() ) );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
	}

	public function test_connected_with_no_job_offers_check_now() {
		perfdecay_test_seed_report( 'basic' );
		$this->connect();
		foreach ( array( 'losing', 'all', 'connection' ) as $tab ) {
			$html = $this->render( array( 'tab' => $tab ) );
			$this->assertStringContainsString( 'Check now', $html, $tab );
			$this->assertStringNotContainsString( 'perfdecay-cancel', $html, $tab );
		}
	}

	public function test_without_a_connection_there_is_no_check_now() {
		perfdecay_test_seed_report( 'basic' );
		$this->assertStringNotContainsString( 'Check now', $this->render() );
		Credentials::store( Credentials::parse( TestKey::json() ) );
		$this->assertStringNotContainsString( 'Check now', $this->render() );
	}

	public function test_a_running_job_shows_its_progress_and_cancel_on_every_tab() {
		perfdecay_test_seed_report( 'basic' );
		$this->connect();
		Jobs::register(
			'count',
			array(
				'batch'   => static fn() => array( 'done' => true ),
				'cleanup' => static function () {},
			)
		);
		Jobs::start( 'count' );
		foreach ( array( 'losing', 'all', 'connection' ) as $tab ) {
			$html = $this->render( array( 'tab' => $tab ) );
			$this->assertStringNotContainsString( 'Check now', $html, $tab );
			$this->assertStringContainsString( 'Asking Google for the latest day with final data', $html, $tab );
			$this->assertStringContainsString( 'perfdecay-cancel', $html, $tab );
		}
	}

	public function test_progress_lines_name_each_step() {
		$line = static fn( array $progress, string $name = 'check', bool $cancelling = false ) => Screen::progress_line( array( 'name' => $name, 'progress' => $progress, 'cancelling' => $cancelling ) );
		$this->assertStringContainsString( 'Reading the previous period: 1,200 pages so far', $line( array( 'step' => 'read', 'period' => 'previous', 'rows_read' => 1200 ) ) );
		$this->assertStringContainsString( 'Judging 40 pages', $line( array( 'step' => 'judge', 'rows_judged' => 40 ) ) );
		$this->assertStringContainsString( 'Saving the report', $line( array( 'step' => 'swap' ) ) );
		$this->assertStringContainsString( 'Reading the uploaded file: 7 lines', $line( array( 'lines' => 7 ), 'import' ) );
		$this->assertStringContainsString( 'Cancelling', $line( array( 'step' => 'read' ), 'check', true ) );
	}

	public function test_rows_have_the_ignore_action_and_both_tabs_the_bulk_actions() {
		perfdecay_test_seed_report( 'basic' );
		foreach ( array( 'losing', 'all' ) as $tab ) {
			$html = $this->render( array( 'tab' => $tab ) );
			$this->assertStringContainsString( 'value="ignore"', $html, $tab );
			$this->assertStringContainsString( 'value="unignore"', $html, $tab );
			$this->assertGreaterThanOrEqual( 4, substr_count( $html, 'perfdecay-ignore" data-id="' ), $tab );
			$this->assertStringContainsString( 'data-ignored="1"', $html, $tab );
		}
		$all = $this->render( array( 'tab' => 'all', 'status' => 'ignored' ) );
		$this->assertStringNotContainsString( 'perfdecay-ignore" data-id', $all );
	}

	public function test_each_row_checkbox_has_a_label_naming_its_page() {
		perfdecay_test_seed_report( 'basic' );
		$html = $this->render();
		$this->assertGreaterThanOrEqual( 4, preg_match_all( '#<input type="checkbox" name="ids\[\]" id="(perfdecay-cb-\d+)"#', $html, $boxes ), 'the row checkboxes have ids' );
		foreach ( $boxes[1] as $id ) {
			$this->assertMatchesRegularExpression( '#<label class="label-covers-full-cell" for="' . $id . '"><span class="screen-reader-text">Select [^<]+</span></label>#', $html, $id );
		}
		$this->assertStringContainsString( 'Select ' . home_url( '/gone/' ), $html );
	}

	public function test_the_ignore_actions_are_disabled_while_a_job_runs() {
		perfdecay_test_seed_report( 'basic' );
		Jobs::register( 'count', array( 'batch' => static fn() => array( 'done' => true ), 'cleanup' => static function () {} ) );
		Jobs::start( 'count' );
		$html = $this->render();
		$this->assertStringContainsString( 'disabled title="A check is running"', $html );
	}

	public function test_an_ignored_row_offers_stop_ignoring() {
		perfdecay_test_seed_report( 'basic' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'ignored', ignored = 1 WHERE gen = 0 AND url LIKE %s", Lifecycle::table(), '%/gone/' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$html = $this->render( array( 'tab' => 'all', 'status' => 'ignored' ) );
		$this->assertStringContainsString( 'data-ignored="0"', $html );
		$this->assertStringContainsString( '>Stop ignoring</button>', $html );
	}

	public function test_switches_show_only_when_connected_and_keep_data_always() {
		$html = $this->render();
		$this->assertStringNotContainsString( 'Check every week', $html );
		$this->assertStringContainsString( 'Keep data when the plugin is deleted', $html );
		$this->assertStringContainsString( 'The Google key is always deleted.', $html );
		Credentials::store( Credentials::parse( TestKey::json() ) );
		$this->assertStringNotContainsString( 'Check every week', $this->render() );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$html = $this->render( array( 'tab' => 'connection' ) );
		$this->assertStringContainsString( 'Check every week', $html );
		$this->assertMatchesRegularExpression( '/id="perfdecay-email"[^>]*disabled/', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="perfdecay-weekly"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="perfdecay-keep-data"[^>]*checked/', $html );
	}

	public function test_copy_diagnostics_is_on_every_tab_in_every_connection_state() {
		$states = array( 'no key', 'key saved', 'connected' );
		foreach ( $states as $state ) {
			if ( 'key saved' === $state ) {
				Credentials::store( Credentials::parse( TestKey::json() ) );
			} elseif ( 'connected' === $state ) {
				update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
			}
			foreach ( array( 'losing', 'all', 'connection' ) as $tab ) {
				$html = $this->render( array( 'tab' => $tab ) );
				$this->assertStringContainsString( '<details id="perfdecay-diagnostics-box"><summary>Copy diagnostics</summary>', $html, "$state / $tab" );
				$this->assertStringContainsString( '<label for="perfdecay-diagnostics">', $html );
				$this->assertStringContainsString( '>' . esc_textarea( Status::diagnostics_text() ) . '</textarea>', $html, "$state / $tab" );
				$this->assertMatchesRegularExpression( '/id="perfdecay-copy-diagnostics"[^>]* hidden>/', $html );
			}
		}
	}

	public function test_cleaned_network_shows_one_message_and_creates_no_table(): void {
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		update_site_option( Lifecycle::CLEANED_OPTION, 1 );
		Screen::load();
		$html = $this->render();
		delete_site_option( Lifecycle::CLEANED_OPTION );
		Screen::load();
		$this->drop();

		$this->assertStringContainsString( 'This plugin&#039;s data was removed so it can be deleted. Delete the plugin, or deactivate and activate it again to start over.', $html );
		$this->assertStringNotContainsString( 'nav-tab', $html );
		$this->assertStringNotContainsString( 'perfdecay-footer', $html );
		$this->assertStringNotContainsString( 'Check now', $html );
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Lifecycle::table() ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
