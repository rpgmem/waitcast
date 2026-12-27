<?php
/**
 * The sound test at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\SoundTest;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * What a panel's sound test (#900) answers: each refusal with its status,
 * the volumes at their bounds allowed, a command over at its end, and a
 * stored entry read only in shape, every one of them.
 *
 * @covers \WaitCast\Panel\SoundTest
 */
final class SoundTestRulesTest extends WP_UnitTestCase {

	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( SoundTest::OPTION );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
	}

	public function tear_down(): void {
		delete_option( SoundTest::OPTION );
		parent::tear_down();
	}

	public function test_each_refusal_carries_its_status_and_the_bounds_are_allowed(): void {
		$chime   = Settings::CHIME_VOLUME_DEFAULT;
		$content = Settings::CONTENT_VOLUME_DEFAULT;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array( 'status' => 403 ), SoundTest::send( $this->panel, 'chime', $chime, $content, time() )->get_error_data() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( array( 'status' => 400 ), SoundTest::send( $this->panel, 'fake-kind', $chime, $content, time() )->get_error_data() );
		self::assertTrue( SoundTest::send( $this->panel, 'chime', Settings::CHIME_VOLUME_MIN, Settings::CONTENT_VOLUME_MIN, time() ) );
		self::assertTrue( SoundTest::send( $this->panel, 'chime', Settings::CHIME_VOLUME_MAX, Settings::CONTENT_VOLUME_MIN, time() ) );
	}

	public function test_a_stored_entry_is_read_in_shape_and_over_at_its_end(): void {
		$entry = array(
			'what'  => 'chime',
			'until' => 2000,
		);
		update_option(
			SoundTest::OPTION,
			array(
				3 => $entry,
				4 => array( 'id' => 'fake-a' ) + $entry,
				5 => array( 'id' => 'fake-b' ) + $entry,
				6 => array(
					'id'    => 'fake-over',
					'until' => 1000,
				) + $entry,
			)
		);
		self::assertSame( array( 4, 5 ), array_keys( SoundTest::live( 1000 ) ), 'Without an id, out of shape; at its end, over.' );
	}
}
