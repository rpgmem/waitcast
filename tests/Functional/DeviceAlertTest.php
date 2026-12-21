<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Closures;
use WaitCast\Model\Devices;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Push\DeviceAlert;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The managers' notice when a panel or an issuer stops answering during
 * opening hours, and again when it answers once more (#162).
 *
 * @covers \WaitCast\Push\DeviceAlert
 * @covers \WaitCast\Model\OpeningHours
 */
final class DeviceAlertTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 in the site's timezone.
	 */
	private const NOW = 1796637600;

	private const MINUTE = 60;

	private int $location;

	private int $manager;

	/**
	 * What `site_pwa_push` was asked to send.
	 *
	 * @var list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( DeviceAlert::OPTION );
		delete_option( Holidays::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->manager  = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$this->sent     = array();
		add_action(
			'site_pwa_push',
			function ( $users, $message, $kind ): void {
				$this->sent[] = array(
					'users'   => $users,
					'message' => $message,
					'kind'    => $kind,
				);
			},
			10,
			3
		);
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_push' );
		parent::tear_down();
	}

	/**
	 * A paired device, last seen at a moment.
	 *
	 * @param string $kind  The device's kind.
	 * @param int    $seen  When it was last seen.
	 * @param string $label Its name.
	 */
	private function device( string $kind, int $seen, string $label = 'Hall' ): int {
		$pairing = Pairing::create( $kind, $this->location, $label, 1, $seen );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', $seen );
		self::assertIsArray( $claim );
		$id = (int) $claim['device']['id'];
		Devices::seen( $id, $seen, 1 );
		return $id;
	}

	/**
	 * Store a weekday's hours.
	 *
	 * @param int    $queue   A queue, 0 for the location's own.
	 * @param int    $weekday The weekday, `date( 'w' )`.
	 * @param string $opens   Opens.
	 * @param string $last    Last issue.
	 * @param string $closes  Closes.
	 */
	private function hours( int $queue, int $weekday, string $opens, string $last, string $closes ): void {
		self::assertIsInt(
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'queue_id'    => $queue,
					'weekday'     => $weekday,
					'opens'       => $opens,
					'last_issue'  => $last,
					'closes'      => $closes,
				)
			)
		);
	}

	/**
	 * Whether a device silent for longer than the limit at a moment is
	 * reported then, from a clean record.
	 *
	 * @param int $device The device.
	 * @param int $at     The moment.
	 */
	private function reportedAt( int $device, int $at ): bool {
		delete_option( DeviceAlert::OPTION );
		self::assertTrue( Devices::update( $device, array( 'last_seen_at' => $at - self::limit() - 1 ) ) );
		return in_array( $device, DeviceAlert::run( $at )['down'], true );
	}

	/**
	 * Seconds without a word that make a device down.
	 */
	private static function limit(): int {
		return DeviceAlert::FACTOR * Settings::seenInterval();
	}

	public function test_a_silent_device_is_reported_once_and_its_return_once(): void {
		$panel = $this->device( Devices::KIND_PANEL, self::NOW - self::limit() - 1 );
		$issuer = $this->device( Devices::KIND_ISSUER, self::NOW, 'Totem' );

		self::assertSame( array( 'down' => array( $panel ), 'back' => array() ), DeviceAlert::run( self::NOW ) );
		self::assertCount( 1, $this->sent );
		$sent = $this->sent[0];
		self::assertSame( DeviceAlert::KIND, $sent['kind'] );
		self::assertContains( $this->manager, $sent['users'] );
		self::assertSame( 'Panel Hall is not answering', $sent['message']['title'] );
		self::assertStringStartsWith( 'Reception: last seen at ', $sent['message']['body'] );
		self::assertSame( 'waitcast-device-' . $panel, $sent['message']['tag'] );
		self::assertStringContainsString( 'section=devices', $sent['message']['url'] );
		self::assertStringContainsString( 'location=' . $this->location, $sent['message']['url'] );

		Devices::seen( $issuer, self::NOW + DeviceAlert::EVERY, 1 );
		self::assertSame( array( 'down' => array(), 'back' => array() ), DeviceAlert::run( self::NOW + DeviceAlert::EVERY ) );
		self::assertCount( 1, $this->sent, 'Still down: nothing more.' );

		Devices::seen( $panel, self::NOW + 600, 1 );
		Devices::seen( $issuer, self::NOW + 600, 1 );
		self::assertSame( array( 'down' => array(), 'back' => array( $panel ) ), DeviceAlert::run( self::NOW + 600 ) );
		self::assertCount( 2, $this->sent );
		self::assertSame( 'Panel Hall is answering again', $this->sent[1]['message']['title'] );
		self::assertSame( 'Reception', $this->sent[1]['message']['body'] );
		self::assertSame( 'waitcast-device-' . $panel, $this->sent[1]['message']['tag'], 'The return replaces the alert.' );
		self::assertFalse( get_option( DeviceAlert::OPTION ), 'Nothing left to remember.' );
	}

	public function test_a_device_inside_the_slack_is_not_reported(): void {
		$this->device( Devices::KIND_PANEL, self::NOW - self::limit() );
		self::assertSame( array(), DeviceAlert::run( self::NOW )['down'] );
		self::assertSame( array(), $this->sent );
	}

	public function test_an_issuer_is_named_as_one(): void {
		$this->device( Devices::KIND_ISSUER, self::NOW - self::limit() - 1, 'Totem' );
		DeviceAlert::run( self::NOW );
		self::assertSame( 'Issuer Totem is not answering', $this->sent[0]['message']['title'] );
	}

	public function test_a_closed_location_raises_nothing_and_a_revoked_device_is_forgotten(): void {
		$panel = $this->device( Devices::KIND_PANEL, self::NOW - self::limit() - 1 );
		Closures::insert(
			array(
				'location_id' => $this->location,
				'day'         => wp_date( 'Y-m-d', self::NOW ),
			)
		);
		self::assertSame( array(), DeviceAlert::run( self::NOW )['down'] );
		self::assertSame( array(), $this->sent );

		update_option( DeviceAlert::OPTION, array( $panel => self::NOW ), false );
		self::assertTrue( Devices::update( $panel, array( 'revoked_at' => self::NOW ) ) );
		self::assertSame( array( 'down' => array(), 'back' => array() ), DeviceAlert::run( self::NOW ) );
		self::assertFalse( get_option( DeviceAlert::OPTION ), 'A revoked device leaves the record without a notice.' );
		self::assertSame( array(), $this->sent );
	}

	public function test_a_device_down_at_closing_still_reports_its_return(): void {
		$panel = $this->device( Devices::KIND_PANEL, self::NOW - self::limit() - 1 );
		DeviceAlert::run( self::NOW );
		Closures::insert(
			array(
				'location_id' => $this->location,
				'day'         => wp_date( 'Y-m-d', self::NOW ),
			)
		);
		Devices::seen( $panel, self::NOW + 600, 1 );
		self::assertSame( array( $panel ), DeviceAlert::run( self::NOW + 600 )['back'] );
	}

	public function test_the_window_opens_half_an_hour_before_and_closes_half_an_hour_after(): void {
		self::assertSame( 30 * self::MINUTE, DeviceAlert::MARGIN, 'The margin is the decision of #615.' );
		$this->hours( 0, 1, '08:00', '16:30', '17:00' );
		$panel = $this->device( Devices::KIND_PANEL, self::NOW );
		$hour  = 60 * self::MINUTE;

		self::assertFalse( $this->reportedAt( $panel, self::NOW - 2 * $hour - 31 * self::MINUTE ), '07:29: not yet.' );
		self::assertTrue( $this->reportedAt( $panel, self::NOW - 2 * $hour - 30 * self::MINUTE ), '07:30: before the doors open.' );
		self::assertTrue( $this->reportedAt( $panel, self::NOW + 6 * $hour + 45 * self::MINUTE ), '16:45: after the last ticket, still serving.' );
		self::assertTrue( $this->reportedAt( $panel, self::NOW + 7 * $hour + 29 * self::MINUTE ), '17:29: inside the margin.' );
		self::assertFalse( $this->reportedAt( $panel, self::NOW + 7 * $hour + 30 * self::MINUTE ), '17:30: over.' );
	}

	public function test_a_closing_before_midnight_keeps_its_margin_into_the_next_date(): void {
		$this->hours( 0, 0, '18:00', '23:30', '23:45' );
		$this->hours( 0, 2, '00:10', '01:00', '02:00' );
		$panel = $this->device( Devices::KIND_PANEL, self::NOW );
		self::assertTrue( $this->reportedAt( $panel, self::NOW + 13 * 60 * self::MINUTE + 45 * self::MINUTE ), 'Monday 23:45, Tuesday opens at 00:10.' );
		self::assertFalse( $this->reportedAt( $panel, self::NOW + 13 * 60 * self::MINUTE + 30 * self::MINUTE ), 'Monday 23:30.' );
		self::assertTrue( $this->reportedAt( $panel, self::NOW - 9 * 60 * self::MINUTE - 50 * self::MINUTE ), 'Monday 00:10, Sunday closed at 23:45.' );
		self::assertFalse( $this->reportedAt( $panel, self::NOW - 9 * 60 * self::MINUTE - 40 * self::MINUTE ), 'Monday 00:20.' );
	}

	public function test_a_holiday_and_a_day_closed_by_hand_send_nothing(): void {
		$this->hours( 0, 1, '08:00', '16:30', '17:00' );
		$panel = $this->device( Devices::KIND_PANEL, self::NOW );
		self::assertTrue( $this->reportedAt( $panel, self::NOW ) );

		self::assertTrue( Holidays::add( (string) wp_date( 'Y-m-d', self::NOW ), Holidays::KIND_HOLIDAY, 'Holiday' ) );
		self::assertFalse( $this->reportedAt( $panel, self::NOW ), 'A holiday.' );
		delete_option( Holidays::OPTION );

		self::assertTrue( Locations::beginClose( $this->location, (string) wp_date( 'Y-m-d', self::NOW ), Locations::LEFTOVER_MODES[0], $this->manager, self::NOW ) );
		self::assertFalse( $this->reportedAt( $panel, self::NOW ), 'Closed with Close the day.' );
	}

	public function test_a_location_without_hours_is_watched_at_night(): void {
		$panel = $this->device( Devices::KIND_PANEL, self::NOW );
		self::assertTrue( $this->reportedAt( $panel, self::NOW - 7 * 60 * self::MINUTE ), '03:00, no hours: always.' );

		self::assertTrue( Holidays::add( (string) wp_date( 'Y-m-d', self::NOW ), Holidays::KIND_HOLIDAY, 'Holiday' ) );
		self::assertFalse( $this->reportedAt( $panel, self::NOW ), 'Not even a location without hours on a holiday.' );
	}

	public function test_a_panel_follows_the_queues_it_shows_and_an_issuer_its_location(): void {
		$front   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Front desk' ) );
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		self::assertTrue( Queues::update( $finance, array( 'own_hours' => true ) ) );
		$this->hours( 0, 1, '08:00', '16:30', '17:00' );
		$this->hours( $finance, 1, '08:00', '09:00', '09:30' );
		$panel  = $this->device( Devices::KIND_PANEL, self::NOW );
		$issuer = $this->device( Devices::KIND_ISSUER, self::NOW, 'Totem' );
		$whole  = $this->device( Devices::KIND_PANEL, self::NOW, 'Lobby' );
		self::assertTrue( Devices::update( $panel, array( 'settings' => (string) wp_json_encode( array( 'queues' => array( $finance ) ) ) ) ) );
		self::assertTrue( Devices::update( $issuer, array( 'settings' => (string) wp_json_encode( array( 'queues' => array( $finance ) ) ) ) ) );
		self::assertTrue( Devices::update( $whole, array( 'settings' => (string) wp_json_encode( array( 'queues' => array( $front, $finance ) ) ) ) ) );

		self::assertTrue( $this->reportedAt( $panel, self::NOW - 1 ), '09:59: Finance closed at 09:30.' );
		self::assertFalse( $this->reportedAt( $panel, self::NOW ), '10:00: Finance is over.' );
		self::assertTrue( $this->reportedAt( $issuer, self::NOW ), 'The issuer serves the location, whatever its settings carry.' );
		self::assertTrue( $this->reportedAt( $whole, self::NOW ), 'A panel showing the front desk too.' );

		self::assertTrue( Queues::beginClose( $front, (string) wp_date( 'Y-m-d', self::NOW ), Locations::LEFTOVER_MODES[0], $this->manager, self::NOW ) );
		self::assertFalse( $this->reportedAt( $whole, self::NOW ), 'Both its queues are over: Front desk closed by hand.' );
	}

	public function test_nothing_is_sent_without_a_manager(): void {
		wp_delete_user( $this->manager );
		$administrators = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		foreach ( $administrators as $id ) {
			wp_delete_user( (int) $id );
		}
		$panel = $this->device( Devices::KIND_PANEL, self::NOW - self::limit() - 1 );
		self::assertSame( array( $panel ), DeviceAlert::run( self::NOW )['down'] );
		self::assertSame( array(), $this->sent );
	}

	public function test_the_managers_are_the_role_and_the_administrators(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$managers = DeviceAlert::managers();
		self::assertContains( $this->manager, $managers );
		self::assertContains( $admin, $managers );
		self::assertNotContains( $operator, $managers );
	}

	public function test_the_kind_shows_to_managers_and_to_the_cron_only(): void {
		self::assertArrayHasKey( DeviceAlert::KIND, DeviceAlert::types( array() ), 'The cron runs with no account.' );
		wp_set_current_user( $this->manager );
		self::assertArrayHasKey( DeviceAlert::KIND, DeviceAlert::types( null ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array( 'other' => 1 ), DeviceAlert::types( array( 'other' => 1 ) ) );
	}

	public function test_the_check_is_scheduled_every_five_minutes_and_cleared(): void {
		DeviceAlert::unschedule();
		self::assertSame( DeviceAlert::EVERY, DeviceAlert::schedules( null )[ DeviceAlert::SCHEDULE ]['interval'] );
		DeviceAlert::schedule();
		self::assertSame( DeviceAlert::SCHEDULE, wp_get_schedule( DeviceAlert::HOOK ) );
		$next = wp_next_scheduled( DeviceAlert::HOOK );
		DeviceAlert::schedule();
		self::assertSame( $next, wp_next_scheduled( DeviceAlert::HOOK ), 'Scheduling twice keeps one event.' );
		DeviceAlert::unschedule();
		self::assertFalse( wp_next_scheduled( DeviceAlert::HOOK ) );
	}

	public function test_the_cron_callback_checks_now(): void {
		$this->device( Devices::KIND_PANEL, time() - self::limit() - 60 );
		DeviceAlert::handle();
		self::assertCount( 1, $this->sent );
	}

	public function test_an_overlapping_run_sends_nothing_and_the_next_scheduled_one_runs(): void {
		$panel = $this->device( Devices::KIND_PANEL, self::NOW - self::limit() - 1 );

		// The first run's first push starts a second run, as a second spawn
		// of the event would, before the first has written what it sent.
		$started = false;
		$inner   = false;
		add_action(
			'site_pwa_push',
			static function () use ( &$started, &$inner ): void {
				if ( ! $started ) {
					$started = true;
					$inner   = DeviceAlert::runOnce( self::NOW + 5 );
				}
			},
			20
		);

		self::assertSame( array( 'down' => array( $panel ), 'back' => array() ), DeviceAlert::runOnce( self::NOW ) );
		self::assertNull( $inner, 'The overlapping run returned without checking.' );
		self::assertCount( 1, $this->sent, 'The managers heard once.' );

		self::assertNull( DeviceAlert::runOnce( self::NOW + DeviceAlert::LOCK - 1 ) );
		self::assertSame( array( 'down' => array(), 'back' => array() ), DeviceAlert::runOnce( self::NOW + DeviceAlert::EVERY ), 'The next scheduled run is not kept out.' );
	}
}
