<?php
/**
 * The panel messages at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Messages;
use WP_UnitTestCase;

/**
 * What a panel message (#906) answers at its edges: each refusal is a 400,
 * the option is never autoloaded whichever way a message ends, and a stored
 * entry is read only in shape, every one of them, with 0 for a time or a
 * sender it does not carry.
 *
 * @covers \WaitCast\Panel\Messages
 */
final class MessagesRulesTest extends WP_UnitTestCase {

	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Messages::OPTION );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function tear_down(): void {
		delete_option( Messages::OPTION );
		parent::tear_down();
	}

	/**
	 * Whether the option is out of autoload.
	 */
	private function assertNotAutoloaded(): void {
		global $wpdb;
		self::assertContains( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Messages::OPTION ) ), array( 'no', 'off' ) );
	}

	public function test_each_refusal_is_a_400(): void {
		self::assertSame( array( 'status' => 400 ), Messages::send( array( $this->panel ), 'Hello', '', Messages::MINUTES_MAX + 1, 'waitcast', time() )->get_error_data() );
		self::assertSame( array( 'status' => 400 ), Messages::send( array( 999999 ), 'Hello', '', 5, 'waitcast', time() )->get_error_data() );
	}

	public function test_ending_a_message_keeps_the_option_out_of_autoload(): void {
		$now = time();
		self::assertSame( array( $this->panel ), Messages::send( array( $this->panel ), 'Hello', '', 5, 'waitcast', $now ) );
		update_option( Messages::OPTION, get_option( Messages::OPTION ), true );
		self::assertTrue( Messages::end( $this->panel, $now ) );
		$this->assertNotAutoloaded();

		Messages::send( array( $this->panel ), 'Again', '', 5, 'waitcast', $now );
		$id = Messages::current( $this->panel, $now )['id'];
		update_option( Messages::OPTION, get_option( Messages::OPTION ), true );
		self::assertTrue( Messages::endMessage( $id, $now ) );
		$this->assertNotAutoloaded();
	}

	public function test_a_stored_entry_is_read_in_shape(): void {
		$whole = array(
			'id'    => 'fake-a',
			'title' => 'Hello',
			'body'  => '',
			'until' => 2000,
		);
		update_option(
			Messages::OPTION,
			array(
				'fake-panel' => $whole,
				3            => array_diff_key( $whole, array( 'id' => 0 ) ),
				4            => $whole,
				5            => array_diff_key( $whole, array( 'title' => 0 ) ),
				6            => array_diff_key( $whole, array( 'body' => 0 ) ),
				7            => array_diff_key( $whole, array( 'until' => 0 ) ),
				8            => $whole,
			)
		);
		$live = Messages::live( 1000 );
		self::assertSame( array( 4, 8 ), array_keys( $live ) );
		self::assertSame( 0, $live[4]['sent_at'] );
		self::assertSame( 0, $live[4]['sent_by'] );
	}
}
