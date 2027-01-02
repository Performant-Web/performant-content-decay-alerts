<?php
/**
 * Email: the weekly messages (SPEC §8 F5).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ContentDecayAlerts\Core\Events;
use Performant\ContentDecayAlerts\Core\Jobs;
use Performant\ContentDecayAlerts\Google\Client;
use Performant\ContentDecayAlerts\Google\Credentials;
use Performant\ContentDecayAlerts\Jobs\CheckJob;
use Performant\ContentDecayAlerts\Lifecycle;
use Performant\ContentDecayAlerts\Pages;
use Performant\ContentDecayAlerts\Schedule;
use Performant\ContentDecayAlerts\Status;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/decay-lab/DecayLab.php';

/**
 * Runs the emails against the decay lab.
 */
class EmailTest extends WP_UnitTestCase {

	/**
	 * Mails captured.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $mails = array();

	/**
	 * Whether wp_mail() succeeds.
	 *
	 * @var bool
	 */
	private $mail_ok = true;

	public function capture( $pre, $atts ) {
		$this->mails[] = $atts;
		return $this->mail_ok;
	}


	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		delete_option( Lifecycle::VERSION_OPTION );
		foreach ( array( Pages::REPORT_OPTION, Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, 'perfdecay_weekly', 'perfdecay_email' ) as $name ) {
			delete_option( $name );
		}
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
		Lifecycle::install();
		update_option( 'perfdecay_weekly', 1, false );
		update_option( 'perfdecay_email', 1, false );
		$this->mails   = array();
		$this->mail_ok = true;
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), 10, 2 );
		$this->set_permalink_structure( '/%postname%/' );
		Client::$sleep = static function () {};
		perfdecay_accessible( new \ReflectionProperty( Client::class, 'last' ) )->setValue( null, 0.0 );
		CheckJob::register();
		CheckJob::$clock = static fn() => new DateTimeImmutable( '2026-12-19 12:00:00', new DateTimeZone( 'UTC' ) );
		update_option( Credentials::OPTION, array( 'client_email' => 'lab@example.iam.gserviceaccount.com', 'private_key' => 'unused' ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.com', false );
		set_transient( Credentials::TOKEN_TRANSIENT, array( 'token' => 'tok', 'for' => 'lab@example.iam.gserviceaccount.com' ), 3600 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), 10 );
		DecayLab::stop();
		CheckJob::$clock = null;
		Client::$sleep   = 'usleep';
		wp_unschedule_hook( Lifecycle::CRON_HOOK );
		foreach ( array( Pages::REPORT_OPTION, Jobs::OPTION, Jobs::LOCK, Events::OPTION, Status::STATE_OPTION, 'perfdecay_weekly', 'perfdecay_email', Credentials::OPTION, Credentials::PROPERTY_OPTION ) as $name ) {
			delete_option( $name );
		}
		delete_transient( Credentials::TOKEN_TRANSIENT );
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	private function week( string $set, string $trigger = 'weekly' ): void {
		DecayLab::stop();
		DecayLab::start( $set );
		CheckJob::start( $trigger );
		$guard = 0;
		while ( null !== Jobs::status() && $guard++ < 50 ) {
			Jobs::run_batch( (string) Jobs::status()['id'] );
		}
	}

	private function notified(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE gen = 0 AND notified = 1', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_the_weekly_check_sends_one_email_naming_the_pages() {
		self::factory()->post->create(
			array(
				'post_name'   => 'guide-a',
				'post_title'  => 'The Guide A',
				'post_status' => 'publish',
			)
		);
		$this->week( 'basic' );
		$this->assertCount( 1, $this->mails );
		$mail = $this->mails[0];
		$this->assertSame( get_option( 'admin_email' ), $mail['to'] );
		$this->assertSame( '[' . get_bloginfo( 'name' ) . '] 4 pages started losing clicks', $mail['subject'] );
		$at = array();
		foreach ( array( '/gone/', 'The Guide A', '/guide-b/', '/new-post/' ) as $needle ) {
			$this->assertNotFalse( strpos( $mail['message'], $needle ), $needle );
			$at[] = strpos( $mail['message'], $needle );
		}
		$sorted = $at;
		sort( $sorted );
		$this->assertSame( $sorted, $at );
		$this->assertSame( 4, $this->notified() );

		$this->week( 'basic' );
		$this->assertCount( 1, $this->mails );
	}

	public function test_next_week_names_only_the_new_page() {
		$this->week( 'basic' );
		$this->week( 'basic-2' );
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( '/steady/', $this->mails[1]['message'] );
		$this->assertStringNotContainsString( '/gone/', $this->mails[1]['message'] );
		$this->assertStringContainsString( '4 other pages are still losing clicks.', $this->mails[1]['message'] );
	}

	public function test_fourteen_pages_list_ten_and_mark_all() {
		global $wpdb;
		$this->week( 'basic' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified = 0', Lifecycle::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE gen = 0 AND status = %s LIMIT 1', Lifecycle::table(), 'declining' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		for ( $i = 0; $i < 10; $i++ ) {
			$copy              = $row;
			$copy['id']        = null;
			$copy['url']       = home_url( "/extra-$i/" );
			$copy['url_hash']  = md5( $copy['url'] );
			$copy['object_id'] = 0;
			$wpdb->insert( Lifecycle::table(), $copy ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->mails = array();
		\Performant\ContentDecayAlerts\Email::after_weekly_check();
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'and 4 more', $this->mails[0]['message'] );
		$this->assertSame( 1, substr_count( $this->mails[0]['message'], "\nand " ) );
		$this->assertSame( 10, substr_count( $this->mails[0]['message'], "\n- " ) + ( 0 === strpos( $this->mails[0]['message'], '- ' ) ? 1 : 0 ) );
		$this->assertSame( 14, $this->notified() );
	}

	public function test_a_failed_send_marks_nothing_and_the_next_week_sends() {
		$this->mail_ok = false;
		$this->week( 'basic' );
		$this->assertSame( 0, $this->notified() );
		$this->assertTrue( Status::state()['email_failed'] );
		$this->assertSame( 'The weekly email could not be sent. Check that this site can send mail.', Status::header()['text'] );
		$this->mail_ok = true;
		$this->week( 'basic' );
		$this->assertSame( 4, $this->notified() );
		$this->assertFalse( Status::state()['email_failed'] );
	}

	public function test_a_403_sends_the_cant_read_email_once() {
		DecayLab::stop();
		DecayLab::start( 'basic' );
		DecayLab::fail( '403' );
		CheckJob::start( 'weekly' );
		$guard = 0;
		while ( null !== Jobs::status() && $guard++ < 50 ) {
			Jobs::run_batch( (string) Jobs::status()['id'] );
		}
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( "can't read Search Console", $this->mails[0]['subject'] );
		CheckJob::start( 'weekly' );
		$guard = 0;
		while ( null !== Jobs::status() && $guard++ < 50 ) {
			Jobs::run_batch( (string) Jobs::status()['id'] );
		}
		$this->assertCount( 1, $this->mails );
	}

	private function access_week(): void {
		DecayLab::stop();
		DecayLab::start( 'basic' );
		DecayLab::fail( '403' );
		CheckJob::start( 'weekly' );
		$guard = 0;
		while ( null !== Jobs::status() && $guard++ < 50 ) {
			Jobs::run_batch( (string) Jobs::status()['id'] );
		}
	}

	public function test_a_failed_cant_read_send_is_sent_by_the_next_failing_check() {
		$this->mail_ok = false;
		$this->access_week();
		$this->assertCount( 1, $this->mails );
		$this->assertFalse( Status::state()['cant_read_sent'] );
		$this->assertTrue( Status::state()['email_failed'] );
		// The access line outranks the email line in the header (F7).
		$this->assertSame( 'red', Status::header()['colour'] );
		$this->assertNotSame( 'The weekly email could not be sent. Check that this site can send mail.', Status::header()['text'] );

		$this->mail_ok = true;
		$this->access_week();
		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( "can't read Search Console", $this->mails[1]['subject'] );
		$this->assertTrue( Status::state()['cant_read_sent'] );
		$this->assertFalse( Status::state()['email_failed'] );
	}

	public function test_one_new_page_gets_the_singular_subject() {
		global $wpdb;
		$this->week( 'basic' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET notified = 0 WHERE url = %s', Lifecycle::table(), home_url( '/gone/' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->mails = array();
		\Performant\ContentDecayAlerts\Email::after_weekly_check();
		$this->assertCount( 1, $this->mails );
		$this->assertSame( '[' . get_bloginfo( 'name' ) . '] 1 page started losing clicks', $this->mails[0]['subject'] );
	}

	public function test_check_now_and_cli_never_send() {
		$this->week( 'basic', 'now' );
		$this->week( 'basic', 'cli' );
		$this->assertSame( array(), $this->mails );
	}
}
