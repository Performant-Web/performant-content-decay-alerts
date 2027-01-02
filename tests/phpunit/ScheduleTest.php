<?php
/**
 * Schedule: the weekly check, its one retry and the skip while busy (SPEC §8 F5).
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
 * Runs the schedule against the decay lab.
 */
class ScheduleTest extends WP_UnitTestCase {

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

	/**
	 * Events of the hook still scheduled.
	 *
	 * @return array<int,array{time:int,schedule:mixed,args:array}>
	 */
	private function events(): array {
		$out = array();
		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks[ Lifecycle::CRON_HOOK ] ?? array() as $event ) {
				$out[] = array(
					'time'     => (int) $time,
					'schedule' => $event['schedule'],
					'args'     => $event['args'],
				);
			}
		}
		return $out;
	}

	private function drain(): void {
		$guard = 0;
		while ( null !== Jobs::status() && $guard++ < 50 ) {
			Jobs::run_batch( (string) Jobs::status()['id'] );
		}
	}

	public function test_a_fresh_install_schedules_nothing() {
		$this->assertSame( array(), $this->events() );
	}

	public function test_switch_on_without_a_finished_check_is_due_now() {
		$this->assertTrue( Schedule::switch_on() );
		$events = $this->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'weekly', $events[0]['schedule'] );
		$this->assertEqualsWithDelta( time(), $events[0]['time'], 5 );
		$this->assertNotNull( Status::state()['weekly_on_at'] );
	}

	public function test_switch_on_seven_days_after_the_last_finished_check() {
		Status::update_state( array( 'last_finished_check_at' => time() - 2 * DAY_IN_SECONDS ) );
		Schedule::switch_on();
		$this->assertEqualsWithDelta( time() + 5 * DAY_IN_SECONDS, $this->events()[0]['time'], 5 );
	}

	public function test_an_import_report_does_not_count() {
		Status::update_state( array( 'last_import_result' => array( 'result' => 'finished' ) ) );
		Schedule::switch_on();
		$this->assertEqualsWithDelta( time(), $this->events()[0]['time'], 5 );
	}

	public function test_switch_on_when_not_connected_does_nothing() {
		delete_option( Credentials::PROPERTY_OPTION );
		$this->assertFalse( Schedule::switch_on() );
		$this->assertSame( array(), $this->events() );
		$this->assertFalse( (bool) get_option( 'perfdecay_weekly' ) );
	}

	public function test_run_starts_a_weekly_check() {
		Schedule::switch_on();
		DecayLab::start( 'basic' );
		Schedule::run();
		$this->drain();
		$this->assertSame( 'finished', Status::state()['last_check']['result'] );
		$this->assertNotNull( Status::state()['last_finished_check_at'] );
	}

	public function test_a_quota_stop_schedules_one_retry_an_hour_later() {
		Schedule::switch_on();
		DecayLab::start( 'basic' );
		DecayLab::fail( '429' );
		Schedule::run();
		$this->drain();
		$this->assertSame( 'quota', Status::state()['failure']['reason'] );
		$retries = array_values( array_filter( $this->events(), static fn( $e ) => array( 'retry' ) === $e['args'] ) );
		$this->assertCount( 1, $retries );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $retries[0]['time'], 5 );

		DecayLab::stop();
		DecayLab::start( 'basic' );
		Schedule::run( 'retry' );
		$this->drain();
		$this->assertNull( Status::state()['failure'] );
		$this->assertSame( 'finished', Status::state()['last_check']['result'] );
	}

	public function test_no_third_check_when_the_retry_fails_too() {
		Schedule::switch_on();
		DecayLab::start( 'basic' );
		DecayLab::fail( '429' );
		Schedule::run();
		$this->drain();
		wp_unschedule_event( $this->events()[1]['time'] ?? time(), Lifecycle::CRON_HOOK, array( 'retry' ) );
		Schedule::run( 'retry' );
		$this->drain();
		$this->assertCount( 1, $this->events() );
		$this->assertSame( 'weekly', $this->events()[0]['schedule'] );
	}

	public function test_a_busy_run_is_skipped_and_retried() {
		Schedule::switch_on();
		DecayLab::start( 'basic' );
		Jobs::start( 'check', array( 'trigger' => 'now' ) );
		Schedule::run();
		$line = Events::lines( 5 );
		$this->assertSame( 'weekly', $line[0]['kind'] );
		$this->assertSame( 'skipped-busy', $line[0]['code'] );
		$this->assertSame( 'skipped', $line[0]['result'] );
		$retries = array_filter( $this->events(), static fn( $e ) => array( 'retry' ) === $e['args'] );
		$this->assertCount( 1, $retries );
	}

	public function test_switch_off_removes_every_event_and_the_email() {
		Schedule::switch_on();
		update_option( 'perfdecay_email', 1, false );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, Lifecycle::CRON_HOOK, array( 'retry' ) );
		Schedule::switch_off();
		$this->assertSame( array(), $this->events() );
		$this->assertSame( 0, (int) get_option( 'perfdecay_email' ) );
		Schedule::switch_on();
		$this->assertSame( 0, (int) get_option( 'perfdecay_email' ) );
	}
}
