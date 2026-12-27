<?php
/**
 * The call order at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\CallOrder;
use WP_UnitTestCase;

/**
 * What the call order (#955) answers at its edges: a block with no id is
 * left out quietly; the Returned block's least return limit and window;
 * and the locations whose queues disagreed, recorded as distinct ids
 * outside the autoloaded options and read back as a list of ids.
 *
 * @covers \WaitCast\Queue\CallOrder
 */
final class CallOrderRulesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( CallOrder::MIXED_OPTION );
		parent::tear_down();
	}

	/**
	 * The Returned block of a sanitized order.
	 *
	 * @param array<string, mixed> $block What was posted for it.
	 * @return array<string, mixed>
	 */
	private static function returned( array $block ): array {
		$order = CallOrder::sanitize( array( 'blocks' => array( array( 'id' => CallOrder::RETURNED ) + $block ) ) );
		foreach ( $order['blocks'] as $clean ) {
			if ( CallOrder::RETURNED === $clean['id'] ) {
				return $clean;
			}
		}
		self::fail( 'The order has no Returned block.' );
	}

	public function test_a_block_with_no_id_is_left_out_quietly(): void {
		$order = CallOrder::sanitize( array( 'blocks' => array( array( 'enabled' => true ) ) ) );
		self::assertSame( CallOrder::BLOCKS, array_column( $order['blocks'], 'id' ) );
		self::assertTrue( $order['blocks'][0]['enabled'], 'With no block given, every block is on.' );
	}

	public function test_a_ticket_returns_at_least_once_within_a_window_of_no_less_than_zero(): void {
		self::assertSame( 1, self::returned( array( 'max_returns' => 0 ) )['max_returns'] );
		self::assertSame( 1, self::returned( array( 'max_returns' => 1 ) )['max_returns'] );
		self::assertSame( 0, self::returned( array( 'window' => -1 ) )['window'] );
		self::assertSame( 0, self::returned( array( 'window' => 0 ) )['window'] );
	}

	public function test_the_mixed_locations_are_stored_as_distinct_ids_not_autoloaded(): void {
		global $wpdb;
		CallOrder::recordMixed( array( '3', 3, 4 ) );
		self::assertSame( array( 3, 4 ), get_option( CallOrder::MIXED_OPTION ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", CallOrder::MIXED_OPTION ) );
		self::assertContains( $autoload, array( 'no', 'off' ) );
		self::assertSame( array( 3, 4 ), CallOrder::mixed() );
	}

	public function test_the_mixed_locations_read_back_as_a_list_of_ids(): void {
		update_option( CallOrder::MIXED_OPTION, array( 0, '5', 'x', 7 ), false );
		self::assertSame( array( 5, 7 ), CallOrder::mixed() );
		update_option( CallOrder::MIXED_OPTION, 'broken', false );
		self::assertSame( array(), CallOrder::mixed() );
	}
}
