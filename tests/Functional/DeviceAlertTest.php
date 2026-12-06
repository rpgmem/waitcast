<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Closures;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Push\DeviceAlert;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The managers' notice when a panel or an issuer stops answering during
 * opening hours, and again when it answers once more (#162).
 *
 * @covers \WaitCast\Push\DeviceAlert
 */
final class DeviceAlertTest extends WP_UnitTestCase {

	private const NOW = 1796637600;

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
}
