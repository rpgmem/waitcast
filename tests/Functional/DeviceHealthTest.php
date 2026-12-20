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
		self::assertSame( array( 'seen_interval' => 60 ) + Settings::defaults(), Settings::all() );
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
				'cache_limit'    => null,
				'pending_items' => 3,
				'excluded_items' => null,
				'short_bytes'    => null,
				'rejected_items' => null,
				'stalled_items'  => null,
				'stall_step'     => null,
				'failures'       => null,
				'site_errors'    => null,
				'clock_offset'   => null,
				'pending_since'  => null,
				'failed_at'      => null,
				'site_error_at'  => null,
				'voice_failures' => null,
				'voice_failure_at' => null,
				'stream_failures' => null,
				'stream_failure_at' => null,
				'update_hold'    => null,
				'printer'        => null,
				'printed_at'     => null,
				'printer_name'     => null,
				'printer_vendor'   => null,
				'bridge'           => null,
				'bridge_version'   => null,
			),
			$clean
		);
	}

	public function test_the_reasons_an_outdated_device_names_are_known_ones_each_once(): void {
		self::assertSame( array( 'waiting', 'sound' ), DeviceHealth::clean( array( 'update_hold' => array( 'waiting', 'reboot', 'sound', 'waiting', 3, array() ) ) )['update_hold'] );
		self::assertSame( array(), DeviceHealth::clean( array( 'update_hold' => array() ) )['update_hold'] );
		self::assertNull( DeviceHealth::clean( array( 'update_hold' => 'sound' ) )['update_hold'] );
		self::assertSame( DeviceHealth::HOLDS_STOP, array_values( array_intersect( DeviceHealth::HOLDS, DeviceHealth::HOLDS_STOP ) ) );
	}

	public function test_the_server_keeps_when_downloading_started_whatever_the_device_says(): void {
		$device = $this->device();
		$kept   = DeviceHealth::report( $device, array( 'pending_items' => 3, 'pending_since' => 5 ), self::NOW );
		self::assertSame( self::NOW, $kept['pending_since'] );

		// Still downloading: the first time stays.
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( self::NOW, DeviceHealth::report( $device, array( 'pending_items' => 1 ), self::NOW + 300 )['pending_since'] );

		// Done, then a new file: a new start.
		$device = $this->reload( (int) $device['id'] );
		self::assertNull( DeviceHealth::report( $device, array( 'pending_items' => 0 ), self::NOW + 600 )['pending_since'] );
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( self::NOW + 900, DeviceHealth::report( $device, array( 'pending_items' => 2 ), self::NOW + 900 )['pending_since'] );
	}

	public function test_a_failure_is_kept_as_an_instant_of_the_site_to_the_minute(): void {
		$device = $this->device();
		$kept   = DeviceHealth::report( $device, array( 'failures' => 2, 'failure_ago' => 90, 'failed_at' => 5 ), self::NOW + 30 );
		self::assertSame( 2, $kept['failures'] );
		self::assertSame( intdiv( self::NOW + 30 - 90, 60 ) * 60, $kept['failed_at'] );
		self::assertArrayNotHasKey( 'failure_ago', $kept );

		// A count with no time, or a time beyond the hour, keeps the last one.
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( $kept['failed_at'], DeviceHealth::report( $device, array( 'failures' => 1, 'failure_ago' => 4000 ), self::NOW + 120 )['failed_at'] );
	}

	public function test_a_panel_tells_downloading_apart_from_what_does_not_fit_and_an_unstable_connection(): void {
		$device = $this->device();
		DeviceHealth::report(
			$device,
			array(
				'version'        => Plugin::VERSION,
				'pending_items'  => 0,
				'excluded_items' => 1,
				'short_bytes'    => 4096,
				'failures'       => 3,
				'failure_ago'    => 60,
			),
			self::NOW
		);
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( array( DeviceHealth::WARN_MEDIA_TOO_BIG, DeviceHealth::WARN_UNSTABLE ), DeviceHealth::describe( $device, self::NOW + 1 )['warnings'] );
		// An hour after the last failure, only what does not fit is left.
		self::assertSame( array( DeviceHealth::WARN_OFFLINE, DeviceHealth::WARN_MEDIA_TOO_BIG ), DeviceHealth::describe( $device, self::NOW + HOUR_IN_SECONDS )['warnings'] );

		// No failure in the last hour clears it at once.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'failures' => 0 ), self::NOW + 10 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 11 )['warnings'] );
	}

	public function test_a_site_error_is_kept_and_warned_apart_from_an_unstable_connection(): void {
		$device = $this->device();
		$kept   = DeviceHealth::report(
			$device,
			array(
				'version'        => Plugin::VERSION,
				'failures'       => 0,
				'site_errors'    => 4,
				'site_error_ago' => 150,
				'site_error_at'  => 5,
			),
			self::NOW + 30
		);
		self::assertSame( 4, $kept['site_errors'] );
		self::assertSame( intdiv( self::NOW + 30 - 150, 60 ) * 60, $kept['site_error_at'] );
		self::assertNull( $kept['failed_at'] );
		self::assertArrayNotHasKey( 'site_error_ago', $kept );

		$device = $this->reload( (int) $device['id'] );
		self::assertSame( array( DeviceHealth::WARN_SITE_ERRORS ), DeviceHealth::describe( $device, self::NOW + 31 )['warnings'] );
		self::assertTrue( DeviceHealth::failing( $kept, 'site_errors', self::NOW + 31 ) );
		self::assertFalse( DeviceHealth::failing( $kept, 'site_errors', (int) $kept['site_error_at'] + HOUR_IN_SECONDS ) );

		// Both kinds at once raise both warnings, the connection first.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'failures' => 1, 'failure_ago' => 10, 'site_errors' => 1, 'site_error_ago' => 20 ), self::NOW + 40 );
		self::assertSame( array( DeviceHealth::WARN_UNSTABLE, DeviceHealth::WARN_SITE_ERRORS ), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 41 )['warnings'] );

		// No site error in the last hour clears it at once.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'failures' => 0, 'site_errors' => 0 ), self::NOW + 50 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 51 )['warnings'] );
	}

	public function test_a_panel_whose_voice_failed_warns_for_an_hour(): void {
		$device = $this->device();
		$kept   = DeviceHealth::report(
			$device,
			array(
				'version'           => Plugin::VERSION,
				'voice_failures'    => 2,
				'voice_failure_ago' => 90,
				'voice_failure_at'  => 5,
			),
			self::NOW + 30
		);
		self::assertSame( 2, $kept['voice_failures'] );
		self::assertSame( intdiv( self::NOW + 30 - 90, 60 ) * 60, $kept['voice_failure_at'] );
		self::assertArrayNotHasKey( 'voice_failure_ago', $kept );

		$device = $this->reload( (int) $device['id'] );
		self::assertSame( array( DeviceHealth::WARN_VOICE_FAILED ), DeviceHealth::describe( $device, self::NOW + 31 )['warnings'] );
		self::assertTrue( DeviceHealth::failing( $kept, 'voice_failures', (int) $kept['voice_failure_at'] + HOUR_IN_SECONDS - 1 ) );
		self::assertFalse( DeviceHealth::failing( $kept, 'voice_failures', (int) $kept['voice_failure_at'] + HOUR_IN_SECONDS ) );

		// An issuer speaks nothing, so the same report raises nothing there.
		self::assertSame( array(), DeviceHealth::describe( array( 'kind' => Devices::KIND_ISSUER ) + $device, self::NOW + 31 )['warnings'] );

		// No failure in the last hour clears it at once.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'voice_failures' => 0 ), self::NOW + 50 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 51 )['warnings'] );
	}

	public function test_a_panel_whose_online_video_failed_warns_for_an_hour(): void {
		$device = $this->device();
		$kept   = DeviceHealth::report(
			$device,
			array(
				'version'            => Plugin::VERSION,
				'stream_failures'    => 3,
				'stream_failure_ago' => 120,
				'stream_failure_at'  => 5,
			),
			self::NOW + 30
		);
		self::assertSame( 3, $kept['stream_failures'] );
		self::assertSame( intdiv( self::NOW + 30 - 120, 60 ) * 60, $kept['stream_failure_at'] );
		self::assertArrayNotHasKey( 'stream_failure_ago', $kept );

		$device = $this->reload( (int) $device['id'] );
		self::assertSame( array( DeviceHealth::WARN_STREAM_FAILED ), DeviceHealth::describe( $device, self::NOW + 31 )['warnings'] );
		self::assertTrue( DeviceHealth::failing( $kept, 'stream_failures', (int) $kept['stream_failure_at'] + HOUR_IN_SECONDS - 1 ) );
		self::assertFalse( DeviceHealth::failing( $kept, 'stream_failures', (int) $kept['stream_failure_at'] + HOUR_IN_SECONDS ) );
		self::assertFalse( DeviceHealth::failing( array( 'stream_failure_at' => null ) + $kept, 'stream_failures', self::NOW + 31 ) );

		// An issuer plays nothing, so the same report raises nothing there.
		self::assertSame( array(), DeviceHealth::describe( array( 'kind' => Devices::KIND_ISSUER ) + $device, self::NOW + 31 )['warnings'] );

		// No failure in the last hour clears it at once.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'stream_failures' => 0 ), self::NOW + 50 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 51 )['warnings'] );
	}

	public function test_every_failure_count_of_the_health_is_one_counter_of_the_table(): void {
		$clean  = DeviceHealth::clean( array() );
		$counts = array_values( array_filter( array_keys( $clean ), static fn( string $key ): bool => 1 === preg_match( '/(^failures|_failures|_errors)$/', $key ) ) );
		self::assertNotSame( array(), $counts, 'The scan of the health fields read nothing.' );
		self::assertSame( $counts, array_keys( DeviceHealth::counters() ), 'A failure count the device reports is one entry of DeviceHealth::counters(), in the same order (#688).' );

		$warnings = array();
		foreach ( DeviceHealth::counters() as $key => $counter ) {
			self::assertArrayHasKey( $counter['at'], $clean, $key );
			self::assertNotSame( array(), $counter['kinds'], $key );
			self::assertNotSame( '', $counter['label'], $key );
			$warnings[] = $counter['warning'];
		}
		self::assertSame( $warnings, array_unique( $warnings ), 'Each counter raises a warning of its own.' );
	}

	public function test_an_issuer_warns_of_its_connection_and_the_site_errors_but_not_of_a_panel_counter(): void {
		$device = $this->device( Devices::KIND_ISSUER );
		$report = array( 'version' => Plugin::VERSION );
		foreach ( DeviceHealth::counters() as $key => $counter ) {
			$report[ $key ]             = 2;
			$report[ $counter['ago'] ] = 30;
		}
		DeviceHealth::report( $device, $report, self::NOW );
		self::assertSame( array( DeviceHealth::WARN_UNSTABLE, DeviceHealth::WARN_SITE_ERRORS ), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 )['warnings'], 'An issuer reports its asks like a panel; it says and plays nothing (#688).' );
	}

	public function test_a_panel_warns_of_files_that_do_not_match_the_site(): void {
		$device = $this->device();
		DeviceHealth::report(
			$device,
			array(
				'version'        => Plugin::VERSION,
				'rejected_items' => 2,
			),
			self::NOW
		);
		$device = $this->reload( (int) $device['id'] );
		self::assertSame( 2, DeviceHealth::describe( $device, self::NOW + 1 )['health']['rejected_items'] ?? null );
		self::assertSame( array( DeviceHealth::WARN_MEDIA_MISMATCH ), DeviceHealth::describe( $device, self::NOW + 1 )['warnings'] );

		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'rejected_items' => 0 ), self::NOW + 10 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 11 )['warnings'] );
	}

	public function test_a_panel_warns_when_its_clock_is_more_than_two_minutes_off(): void {
		$device = $this->device();
		$warns  = function ( mixed $offset ) use ( $device ): array {
			DeviceHealth::report( $device, array( 'version' => Plugin::VERSION, 'clock_offset' => $offset ), self::NOW );
			return DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 )['warnings'];
		};
		self::assertSame( array(), $warns( DeviceHealth::CLOCK_TOLERANCE ) );
		self::assertSame( array(), $warns( -DeviceHealth::CLOCK_TOLERANCE ) );
		self::assertSame( array( DeviceHealth::WARN_CLOCK_OFF ), $warns( DeviceHealth::CLOCK_TOLERANCE + 1 ) );
		self::assertSame( array( DeviceHealth::WARN_CLOCK_OFF ), $warns( -3 * DAY_IN_SECONDS ) );
		self::assertSame( -3 * DAY_IN_SECONDS, DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 )['health']['clock_offset'] ?? null );
		self::assertSame( array(), $warns( '900' ), 'Only a whole number counts.' );
		self::assertSame( array(), $warns( null ) );
	}

	public function test_a_panel_warns_of_screen_items_that_do_not_show_until_they_do(): void {
		$device = $this->device();
		DeviceHealth::report(
			$device,
			array(
				'version'       => Plugin::VERSION,
				'stalled_items' => 2,
				'stall_step'    => 'decode',
			),
			self::NOW
		);
		$described = DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 1 );
		self::assertSame( 'decode', $described['health']['stall_step'] ?? null );
		self::assertSame( array( DeviceHealth::WARN_CONTENT_STUCK ), $described['warnings'] );

		// A step the player does not name is unknown, never stored as sent.
		self::assertNull( DeviceHealth::clean( array( 'stall_step' => '<b>' ) )['stall_step'] );

		// The panel leaves the fields out once every item shows again.
		DeviceHealth::report( $device, array( 'version' => Plugin::VERSION ), self::NOW + 10 );
		self::assertSame( array(), DeviceHealth::describe( $this->reload( (int) $device['id'] ), self::NOW + 11 )['warnings'] );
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
