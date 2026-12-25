<?php
/**
 * The Connection tab (SPEC §8 F2).
 *
 * @package Performant\ContentDecayAlerts
 */

use Performant\ContentDecayAlerts\Admin\ConnectionTab;
use Performant\ContentDecayAlerts\Admin\Screen;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Tests\TestKey;

require_once dirname( __DIR__ ) . '/fixtures/google/TestKey.php';

/**
 * Renders each state into a buffer.
 */
class ConnectionTabTest extends WP_UnitTestCase {

	/**
	 * Outbound requests seen.
	 *
	 * @var int
	 */
	private $requests = 0;

	public function set_up() {
		parent::set_up();
		Credentials::forget();
		Credentials::assume_openssl( null );
		$this->requests = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->requests;
				return $pre;
			}
		);
	}

	public function tear_down() {
		Jobs::stop_all();
		Credentials::forget();
		Credentials::assume_openssl( null );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		ConnectionTab::render();
		return (string) ob_get_clean();
	}

	private function store_key(): void {
		Credentials::store( Credentials::parse( TestKey::json() ) );
	}

	public function test_no_key_shows_the_steps_and_the_form() {
		$html = $this->render();
		$this->assertSame( 8, substr_count( $html, '<li>' ) ); // Five key steps, three import steps.
		$this->assertStringContainsString( '<textarea', $html );
		$this->assertStringContainsString( 'Save key', $html );
		$this->assertStringContainsString( 'accept=".json,application/json"', $html );
	}

	public function test_without_openssl_it_says_so_and_has_no_key_field() {
		Credentials::assume_openssl( false );
		$html = $this->render();
		$this->assertStringContainsString( 'openssl extension is missing', $html );
		$this->assertStringNotContainsString( '<textarea', $html );
	}

	public function test_key_saved_shows_the_address_retry_and_disconnect() {
		$this->store_key();
		$html = $this->render();
		$this->assertStringContainsString( 'Key saved for ' . TestKey::CLIENT_EMAIL, $html );
		$this->assertStringContainsString( 'Retry', $html );
		$this->assertStringContainsString( 'Disconnect', $html );
		$this->assertStringNotContainsString( 'Save key', $html );
	}

	public function test_connected_shows_who_and_which_property() {
		$this->store_key();
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$html = $this->render();
		$this->assertStringContainsString( 'Connected as ' . TestKey::CLIENT_EMAIL . ' to sc-domain:example.org', $html );
		$this->assertStringContainsString( 'Disconnect', $html );
	}

	public function test_no_state_prints_the_key_or_makes_a_request() {
		$all = $this->render();
		$this->store_key();
		$all .= $this->render();
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$all .= $this->render();
		$this->assertStringNotContainsString( 'PRIVATE KEY', $all );
		$this->assertSame( 0, $this->requests );
	}

	public function test_the_script_loads_on_our_screen_only() {
		foreach ( array( 'tools_page_' . Screen::SLUG, 'edit.php', 'index.php' ) as $hook ) {
			wp_dequeue_script( 'perfdecay-screen' );
			Screen::enqueue( $hook );
			$this->assertSame( 'tools_page_' . Screen::SLUG === $hook, wp_script_is( 'perfdecay-screen', 'enqueued' ), $hook );
		}
	}

	public function test_no_key_offers_the_import_form() {
		$html = $this->render();
		$this->assertStringContainsString( 'id="perfdecay-import"', $html );
		$this->assertStringContainsString( 'accept=".csv,text/csv"', $html );
		$this->assertSame( 2, substr_count( $html, 'name="perfdecay-compared"' ) );
		$this->assertSame( 2, substr_count( $html, ' required' ) );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringContainsString( 'Upload and build the report', $html );
		$this->assertSame( 0, $this->requests );
	}

	public function test_without_openssl_the_import_is_still_offered() {
		Credentials::assume_openssl( false );
		$html = $this->render();
		$this->assertStringContainsString( 'id="perfdecay-import"', $html );
		$this->assertStringNotContainsString( 'id="perfdecay-key"', $html );
	}

	public function test_a_saved_key_has_no_import_form() {
		$this->store_key();
		$this->assertStringNotContainsString( 'perfdecay-import', $this->render() );
	}

	public function test_connected_has_no_import_form() {
		$this->store_key();
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$html = $this->render();
		$this->assertStringContainsString( 'Connected as ', $html );
		$this->assertStringNotContainsString( 'perfdecay-import', $html );
	}

	public function test_no_key_with_a_job_running_has_no_import_form() {
		Jobs::register(
			'count',
			array(
				'batch'   => static fn() => array( 'done' => true ),
				'cleanup' => static function () {},
			)
		);
		Jobs::start( 'count' );
		$this->assertNotNull( Jobs::status(), 'The precondition: a job must be running, or the form check below proves nothing.' );
		$html = $this->render();
		$this->assertStringContainsString( 'Save key', $html );
		$this->assertStringNotContainsString( 'perfdecay-import', $html );
	}
}
