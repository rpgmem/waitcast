<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * When a device was last seen, what it reports, and the warnings a manager
 * reads; and the interval setting that paces the writes.
 *
 * @covers \WaitCast\Devices\DeviceHealth
 * @covers \WaitCast\Settings
 * @covers \WaitCast\Model\Devices
 */
final class DeviceHealthTest extends WP_UnitTestCase {

	private const NOW = 1796637600;

	private int $location;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * A paired device's row, read again.
	 *
	 * @param string $kind The device's kind.
	 * @return array<string, mixed>
	 */
	private function device( string $kind = Devices::KIND_PANEL ): array {
		$pairing = Pairing::create( $kind, $this->location, 'Hall', 1, self::NOW );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', self::NOW );
		self::assertIsArray( $claim );
		return $this->reload( (int) $claim['device']['id'] );
	}

	/**
	 * A device's row as stored now.
	 *
	 * @param int $id Device id.
	 * @return array<string, mixed>
	 */
	private function reload( int $id ): array {
		$row = Devices::find( $id );
		self::assertNotNull( $row );
		return $row;
	}

	public function test_the_interval_is_clamped_to_a_minute_and_an_hour(): void {
		self::assertSame( 60, Settings::seenInterval() );
		Settings::update( array( 'seen_interval' => 10 ) );
		self::assertSame( Settings::SEEN_INTERVAL_MIN, Settings::seenInterval() );
		Settings::update( array( 'seen_interval' => 86400 ) );
		self::assertSame( Settings::SEEN_INTERVAL_MAX, Settings::seenInterval() );
		Settings::update( array( 'seen_interval' => '300' ) );
		self::assertSame( 300, Settings::seenInterval() );
		Settings::update( array( 'seen_interval' => 'soon' ) );
		self::assertSame( 60, Settings::seenInterval() );

		update_option( Settings::OPTION, array( 'seen_interval' => 5, 'unknown' => 1 ) );
		self::assertSame( array( 'seen_interval' => 60, 'issue_rate' => Settings::ISSUE_RATE_DEFAULT, 'panel_names' => false ), Settings::all() );
		update_option( Settings::OPTION, 'garbage' );
		self::assertSame( Settings::defaults(), Settings::all() );
	}

	public function test_last_seen_is_written_once_per_interval(): void {
		Settings::update( array( 'seen_interval' => 300 ) );
		$device = $this->device();
		self::assertNull( $device['last_seen_at'] );

		DeviceHealth::seen( $device, self::NOW );
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( self::NOW, $device['last_seen_at'] );

		DeviceHealth::seen( $device, self::NOW + 299 );
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( self::NOW, $device['last_seen_at'] );

		DeviceHealth::seen( $device, self::NOW + 300 );
		self::assertSame( self::NOW + 300, $this->reload( (int) $device['id'] )['last_seen_at'] );
	}

	public function test_overlapping_requests_write_once(): void {
		$device = $this->device();
		$stale  = $device;
		DeviceHealth::seen( $device, self::NOW );
		// A second request that read the row before the first wrote.
		DeviceHealth::seen( $stale, self::NOW + 1 );
		self::assertSame( self::NOW, $this->reload( (int) $device['id'] )['last_seen_at'] );
	}

	public function test_a_report_keeps_only_known_fields_of_their_type(): void {
		$clean = DeviceHealth::clean(
			array(
				'version'       => '<script>',
				'voice'         => 'yes',
				'fullscreen'    => true,
				'cache_bytes'   => -1,
				'pending_items' => 3,
				'user_agent'    => 'Mozilla',
			)
		);
		self::assertSame(
			array(
				'version'       => '',
				'voice'         => null,
				'fullscreen'    => true,
				'cache_bytes'   => null,
				'pending_items' => 3,
			),
			$clean
		);
	}

	public function test_a_report_is_stored_and_counts_as_seen(): void {
		$device = $this->device();
		DeviceHealth::report( $device, array( 'version' => '1.0.0', 'voice' => true ), self::NOW );
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( self::NOW, $device['last_seen_at'] );
		self::assertSame( '1.0.0', json_decode( (string) $device['health'], true )['version'] );

		// The same report inside the interval writes nothing; a changed one does.
		DeviceHealth::report( $device, array( 'version' => '1.0.0', 'voice' => true ), self::NOW + 30 );
		self::assertSame( self::NOW, $this->reload( (int) $device['id'] )['last_seen_at'] );
		DeviceHealth::report( $device, array( 'version' => '1.0.0', 'voice' => false ), self::NOW + 31 );
		self::assertSame( self::NOW + 31, $this->reload( (int) $device['id'] )['last_seen_at'] );
	}

	public function test_online_means_seen_within_twice_the_interval(): void {
		Settings::update( array( 'seen_interval' => 120 ) );
		$device = $this->device();
		$never  = DeviceHealth::describe( $device, self::NOW );
		self::assertFalse( $never['online'] );
		self::assertSame( array( DeviceHealth::WARN_OFFLINE ), $never['warnings'] );

		DeviceHealth::seen( $device, self::NOW );
		$device = $this->reload( (int) $device['id'] );
		self::assertTrue( DeviceHealth::describe( $device, self::NOW + 240 )['online'] );
		self::assertFalse( DeviceHealth::describe( $device, self::NOW + 241 )['online'] );
	}

	public function test_a_panel_warns_of_what_a_manager_can_fix(): void {
		$device = $this->device();
		DeviceHealth::report(
			$device,
			array(
				'version'       => '0.0.1',
				'voice'         => false,
				'fullscreen'    => false,
				'pending_items' => 2,
			),
			self::NOW
		);
		$described = DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 );
		self::assertTrue( $described['online'] );
		self::assertSame(
			array( DeviceHealth::WARN_OUTDATED, DeviceHealth::WARN_NOT_FULLSCREEN, DeviceHealth::WARN_NO_VOICE, DeviceHealth::WARN_PENDING_MEDIA ),
			$described['warnings']
		);
		self::assertArrayNotHasKey( 'token_hash', $described );
	}

	public function test_an_issuer_has_no_voice_or_media_to_warn_of(): void {
		$device = $this->device( Devices::KIND_ISSUER );
		DeviceHealth::report(
			$device,
			array(
				'version'       => Plugin::VERSION,
				'voice'         => false,
				'fullscreen'    => true,
				'pending_items' => 5,
			),
			self::NOW
		);
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 )['warnings'] );
	}

	public function test_an_unknown_field_raises_no_warning(): void {
		$device = $this->device();
		DeviceHealth::report( $device, array(), self::NOW );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 )['warnings'] );
	}
}
