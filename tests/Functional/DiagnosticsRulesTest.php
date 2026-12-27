<?php
/**
 * The diagnostic card at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Diagnostics;
use WP_UnitTestCase;

/**
 * What a panel's diagnostic card (#900) answers: each refusal with its
 * status, an option never autoloaded, a card over at its end, and a stored
 * entry read only in shape, every one of them.
 *
 * @covers \WaitCast\Panel\Diagnostics
 */
final class DiagnosticsRulesTest extends WP_UnitTestCase {

	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Diagnostics::OPTION );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
	}

	public function tear_down(): void {
		delete_option( Diagnostics::OPTION );
		parent::tear_down();
	}

	public function test_each_refusal_carries_its_status(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array( 'status' => 403 ), Diagnostics::show( $this->panel, 5, time() )->get_error_data() );
		self::assertSame( array( 'status' => 403 ), Diagnostics::hide( $this->panel, time() )->get_error_data() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( array( 'status' => 404 ), Diagnostics::show( 999999, 5, time() )->get_error_data() );
		self::assertSame( array( 'status' => 400 ), Diagnostics::show( $this->panel, Diagnostics::MINUTES_MAX + 1, time() )->get_error_data() );
	}

	public function test_taking_a_card_off_keeps_the_option_out_of_autoload(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertTrue( Diagnostics::show( $this->panel, 5, time() ) );
		update_option( Diagnostics::OPTION, get_option( Diagnostics::OPTION ), true );
		self::assertTrue( Diagnostics::hide( $this->panel, time() ) );
		self::assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Diagnostics::OPTION ) ), array( 'no', 'off' ) );
	}

	public function test_a_stored_entry_is_read_in_shape_and_over_at_its_end(): void {
		update_option(
			Diagnostics::OPTION,
			array(
				3 => array( 'until' => 2000 ),
				4 => array(
					'id'    => 'fake-a',
					'until' => 2000,
				),
				5 => array(
					'id'    => 'fake-b',
					'until' => 2000,
				),
				6 => array(
					'id'    => 'fake-over',
					'until' => 1000,
				),
			)
		);
		self::assertSame( array( 4, 5 ), array_keys( Diagnostics::live( 1000 ) ), 'Without an id, out of shape; at its end, over.' );
	}
}
