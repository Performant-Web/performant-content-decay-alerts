<?php
/**
 * The screen: Tools → Content Decay (SPEC §8 F4, F7).
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Lifecycle;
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
	}

	public function tear_down() {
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
		$this->assertTrue( $this->before( $sorted, '/growing/', '/steady/' ) );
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

	public function test_render_stays_within_eight_queries() {
		global $wpdb;
		perfdecay_test_seed_report( 'basic' );
		perfdecay_test_seed_rows( 120 );
		wp_get_current_user();
		$before = $wpdb->num_queries;
		$this->render();
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $before );
	}

	public function test_a_subscriber_gets_no_menu_entry() {
		global $submenu, $menu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		Screen::add_menu();
		$this->assertFalse( user_can( get_current_user_id(), Screen::capability() ) );
		$this->assertEmpty( $submenu['tools.php'] ?? array() );
	}
}
