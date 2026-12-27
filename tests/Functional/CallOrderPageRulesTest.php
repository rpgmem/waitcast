<?php
/**
 * The rules of the call order screens, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WP_UnitTestCase;

/**
 * What the general and a location's call order compose, show and answer
 * (#826): the operations on the block list, the strip and the chips, the
 * warnings for one location or all, the differences from the general
 * order, and where each save goes.
 *
 * @covers \WaitCast\Admin\CallOrderPage
 */
final class CallOrderPageRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( CallOrder::OPTION );
		delete_option( CallOrder::MIXED_OPTION );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * An order with these blocks enabled, in this order, and these settings.
	 *
	 * @param list<string>                        $enabled  The blocks enabled, Normal left out.
	 * @param array<string, array<string, mixed>> $settings Block id => settings.
	 * @param array<string, mixed>                $rule     The priority rule.
	 * @return array<string, mixed>
	 */
	private static function order( array $enabled, array $settings = array(), array $rule = array() ): array {
		$blocks = array();
		foreach ( $enabled as $id ) {
			$blocks[] = array( 'id' => $id, 'enabled' => true ) + ( $settings[ $id ] ?? array() );
		}
		foreach ( CallOrder::BLOCKS as $id ) {
			if ( ! in_array( $id, $enabled, true ) ) {
				$blocks[] = array( 'id' => $id, 'enabled' => false ) + ( $settings[ $id ] ?? array() );
			}
		}
		return CallOrder::sanitize( $rule + array( 'blocks' => $blocks ) );
	}

	/**
	 * The enabled blocks of an order, in order.
	 *
	 * @param array<string, mixed> $order The order.
	 * @return list<string>
	 */
	private static function enabled( array $order ): array {
		$ids = array();
		foreach ( $order['blocks'] as $block ) {
			if ( $block['enabled'] ) {
				$ids[] = $block['id'];
			}
		}
		return $ids;
	}

	/**
	 * A location, with absent marking as asked.
	 */
	private static function location( string $name, bool $absent = false ): int {
		return (int) Locations::insert( array( 'name' => $name, 'absent_marking' => $absent ) );
	}

	/**
	 * A desk of a location that takes a service first, or none.
	 */
	private static function desk( int $location, bool $prefers, string $label = 'Desk' ): int {
		$queue   = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Queue ' . $label ) );
		$service = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $queue, 'name' => 'Service ' . $label ) );
		return (int) Desks::insert( array( 'location_id' => $location, 'label' => $label, 'service_id' => $prefers ? $service : null ) );
	}

	public function test_a_refused_rule_keeps_the_stored_one_and_says_so(): void {
		$stored = self::order( array( CallOrder::FORWARDED ), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 3 ) );
		$bad    = CallOrderPage::compose( $stored, array( 'priority' => 'sometimes' ) );
		self::assertTrue( $bad['kept'] );
		self::assertSame( CallOrder::PRIORITY_RATIO, $bad['order']['priority'] );
		$bad = CallOrderPage::compose( $stored, array( 'ratio' => '99' ) );
		self::assertTrue( $bad['kept'] );
		self::assertSame( 3, $bad['order']['ratio'] );
		$good = CallOrderPage::compose( $stored, array( 'priority' => CallOrder::PRIORITY_ALWAYS, 'ratio' => '5' ) );
		self::assertFalse( $good['kept'] );
		self::assertSame( array( CallOrder::PRIORITY_ALWAYS, 5 ), array( $good['order']['priority'], $good['order']['ratio'] ) );
	}

	public function test_a_post_without_the_order_keeps_the_stored_one(): void {
		$stored   = self::order( array( CallOrder::DESK_SERVICE, CallOrder::FORWARDED ) );
		$composed = CallOrderPage::compose( $stored, array() );
		self::assertSame( array( CallOrder::DESK_SERVICE, CallOrder::FORWARDED, CallOrder::NORMAL ), self::enabled( $composed['order'] ) );
		self::assertSame( array( 'saved', '', false ), array( $composed['done'], $composed['block'], $composed['kept'] ) );
	}

	public function test_a_move_past_either_end_or_onto_a_removed_block_changes_nothing(): void {
		$stored = self::order( array( CallOrder::FORWARDED, CallOrder::RETURNED ) );
		$post   = array( 'order' => array( CallOrder::FORWARDED, CallOrder::RETURNED ) );
		foreach ( array( 'up:' . CallOrder::FORWARDED, 'down:' . CallOrder::RETURNED, 'up:' . CallOrder::DESK_SERVICE, 'down:' . CallOrder::DESK_SERVICE, 'remove:' . CallOrder::DESK_SERVICE, 'down:' . CallOrder::FORWARDED . ':x' ) as $op ) {
			$composed = CallOrderPage::compose( $stored, $post + array( 'op' => $op ) );
			self::assertSame( array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::NORMAL ), self::enabled( $composed['order'] ), $op );
			self::assertSame( 'saved', $composed['done'], $op );
		}
		$moved = CallOrderPage::compose( $stored, $post + array( 'op' => 'down:' . CallOrder::FORWARDED ) );
		self::assertSame( array( CallOrder::RETURNED, CallOrder::FORWARDED, CallOrder::NORMAL ), self::enabled( $moved['order'] ) );
		self::assertSame( array( 'moved', CallOrder::FORWARDED ), array( $moved['done'], $moved['block'] ) );
	}

	public function test_the_posted_order_names_each_block_once_and_normal_last(): void {
		$stored   = self::order( array( CallOrder::FORWARDED ) );
		$composed = CallOrderPage::compose( $stored, array( 'order' => array( CallOrder::RETURNED, CallOrder::NORMAL, CallOrder::RETURNED, 'unknown', 3 ) ) );
		self::assertSame( array( CallOrder::RETURNED, CallOrder::FORWARDED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), array_column( $composed['order']['blocks'], 'id' ) );
		self::assertSame( array( CallOrder::RETURNED, CallOrder::NORMAL ), self::enabled( $composed['order'] ) );
	}

	public function test_the_strip_shows_the_rule(): void {
		self::assertSame( array( 'P', 'P', 'P', '…', 'G', 'G' ), CallOrderPage::strip( self::order( array() ) ) );
		self::assertSame( array( 'G', 'P', 'G', 'P' ), CallOrderPage::strip( self::order( array(), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 1 ) ) ) );
		self::assertSame( array( 'G', 'G', 'G', 'G', 'P', 'G', 'G', 'G', 'G', 'P' ), CallOrderPage::strip( self::order( array(), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 4 ) ) ) );
		self::assertSame( array( 'G', 'G', '…', 'G', 'P', 'G', 'G', '…', 'G', 'P' ), CallOrderPage::strip( self::order( array(), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 5 ) ) ) );
	}

	public function test_the_chips_say_each_setting(): void {
		$blocks = array_column(
			self::order(
				array( CallOrder::RETURNED ),
				array(
					CallOrder::RETURNED => array( 'position' => CallOrder::RETURN_NTH, 'nth' => 7, 'max_returns' => 3, 'window' => 30, 'caller' => CallOrder::CALLER_DESK ),
					CallOrder::NORMAL   => array( 'leftover' => Locations::LEFTOVER_CARRY ),
				)
			)['blocks'],
			null,
			'id'
		);
		self::assertSame( array( 'Goes back in position 7', 'Up to 3 returns', 'Within 30 minutes', 'Only the desk that marked it absent' ), CallOrderPage::chips( $blocks[ CallOrder::RETURNED ] ) );
		self::assertSame( array( 'Always last', 'Left at the end of the day: carried to the next day' ), CallOrderPage::chips( $blocks[ CallOrder::NORMAL ] ) );
		self::assertSame( array(), CallOrderPage::chips( $blocks[ CallOrder::FORWARDED ] ) );

		$plain = array_column( self::order( array( CallOrder::RETURNED ) )['blocks'], null, 'id' );
		self::assertSame( array( 'Goes back 2nd', 'Up to 1 return', 'Until the end of the day', 'Any desk' ), CallOrderPage::chips( $plain[ CallOrder::RETURNED ] ) );
		self::assertSame( 'Left at the end of the day: marked unattended', CallOrderPage::chips( $plain[ CallOrder::NORMAL ] )[1] );

		self::assertSame( 'Goes back 1st', CallOrderPage::position( array( 'position' => CallOrder::RETURN_FIRST ) ) );
		self::assertSame( 'Goes back to the end of the queue', CallOrderPage::position( array( 'position' => CallOrder::RETURN_END ) ) );
		self::assertSame( 'Goes back in position 3', CallOrderPage::position( array( 'position' => CallOrder::RETURN_NTH ) ) );
	}

	public function test_the_warnings_name_the_screen_they_are_read_on(): void {
		$order = self::order( array( CallOrder::RETURNED, CallOrder::DESK_SERVICE ) );
		$here  = self::location( 'Here' );
		$warn  = CallOrderPage::warnings( $order, $here );
		self::assertStringStartsWith( 'This location does not let operators mark absent', $warn[ CallOrder::RETURNED ] );
		self::assertStringStartsWith( 'No desk of this location takes a service first', $warn[ CallOrder::DESK_SERVICE ] );
		$warn = CallOrderPage::warnings( $order );
		self::assertStringStartsWith( 'No location that follows this order', $warn[ CallOrder::RETURNED ] );
		self::assertStringStartsWith( 'No desk of a location that follows this order', $warn[ CallOrder::DESK_SERVICE ] );

		// Another location's desk does not count for this one.
		self::desk( self::location( 'There' ), true );
		self::assertArrayHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( $order, $here ) );
		// A desk without a preference before one with it.
		self::desk( $here, false, 'A' );
		self::desk( $here, true, 'B' );
		self::assertArrayNotHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( $order, $here ) );
	}

	public function test_the_simulation_list_groups_desks_by_location(): void {
		$b = self::location( 'B place' );
		$a = self::location( 'A place' );
		self::location( 'C empty' );
		$b1 = self::desk( $b, false, 'B1' );
		$a1 = self::desk( $a, false, 'A1' );
		self::assertSame(
			array(
				array( 'location' => 'A place', 'desks' => array( array( 'id' => $a1, 'label' => 'A1' ) ) ),
				array( 'location' => 'B place', 'desks' => array( array( 'id' => $b1, 'label' => 'B1' ) ) ),
			),
			CallOrderPage::desks()
		);
	}

	public function test_a_refused_location_form_shows_the_choice_it_posted(): void {
		$location = self::location( 'Here' );
		self::assertTrue( CallOrder::saveOwn( $location, self::order( array( CallOrder::FORWARDED ) ) ) );
		self::assertFalse( CallOrderPage::locationView( $location )['inherit'] );
		self::assertTrue( CallOrderPage::locationView( $location, array( 'waitcast_action' => CallOrderPage::LOCATION_ACTION, 'inherit' => '1' ) )['inherit'] );
		self::assertTrue( CallOrderPage::locationView( $location, array( 'waitcast_action' => CallOrderPage::LOCATION_ACTION, 'inherit' => '0', 'op' => 'inherit' ) )['inherit'] );
		self::assertFalse( CallOrderPage::locationView( $location, array( 'waitcast_action' => CallOrderPage::LOCATION_ACTION, 'inherit' => '0', 'op' => 'save' ) )['inherit'] );
		self::assertFalse( CallOrderPage::locationView( $location, array( 'waitcast_action' => 'save_queues', 'inherit' => '1' ) )['inherit'], 'Another form says nothing about it.' );
		self::assertTrue( CallOrderPage::locationView( $location )['own'] );
	}

	public function test_a_location_s_notes_read_its_returned_and_end_of_day(): void {
		$location = self::location( 'Here' );
		$general  = CallOrderPage::locationNotes( $location );
		self::assertSame( array( false, 'Marked unattended' ), array( $general['own'], $general['leftover'] ) );
		self::assertCount( 4, $general['returned'], 'Returned is on by default.' );

		self::assertTrue( CallOrder::saveOwn( $location, self::order( array( CallOrder::FORWARDED ), array( CallOrder::NORMAL => array( 'leftover' => Locations::LEFTOVER_CARRY ) ) ) ) );
		$own = CallOrderPage::locationNotes( $location );
		self::assertSame( array( true, 'Carried to the next day', array() ), array( $own['own'], $own['leftover'], $own['returned'] ), 'A removed Returned has no chips.' );
	}

	public function test_the_differences_name_each_block_s_place_in_the_general_order(): void {
		$general = self::order( array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE ) );
		$own     = self::order( array( CallOrder::DESK_SERVICE, CallOrder::RETURNED, CallOrder::FORWARDED ), array( CallOrder::RETURNED => array( 'max_returns' => 2 ) ) );
		self::assertSame(
			array(
				CallOrder::DESK_SERVICE => array( 'General: 3rd' ),
				CallOrder::RETURNED     => array( 'Settings differ from the general order' ),
				CallOrder::FORWARDED    => array( 'General: 1st' ),
			),
			CallOrderPage::differences( $own, $general )
		);
		$general = self::order( array( CallOrder::RETURNED, CallOrder::FORWARDED ) );
		$own     = self::order( array( CallOrder::FORWARDED, CallOrder::RETURNED ) );
		self::assertSame( array( CallOrder::FORWARDED => array( 'General: 2nd' ), CallOrder::RETURNED => array( 'General: 1st' ) ), CallOrderPage::differences( $own, $general ) );
		$own = self::order( array( CallOrder::DESK_SERVICE ) );
		self::assertSame( array( CallOrder::DESK_SERVICE => array( 'General: not in the order' ) ), CallOrderPage::differences( $own, $general ) );
		// Normal queue comes after the removed blocks, and is still compared.
		$own = self::order( array( CallOrder::RETURNED, CallOrder::FORWARDED ), array( CallOrder::NORMAL => array( 'leftover' => Locations::LEFTOVER_CARRY ) ) );
		self::assertSame( array( CallOrder::NORMAL => array( 'Settings differ from the general order' ) ), CallOrderPage::differences( $own, $general ) );
	}

	public function test_the_rule_note_says_how_the_general_order_differs(): void {
		$always = self::order( array() );
		$three  = self::order( array(), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 3 ) );
		$four   = self::order( array(), array(), array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 4 ) );
		self::assertSame( '', CallOrderPage::ruleNote( $three, $three ) );
		self::assertSame( '', CallOrderPage::ruleNote( array( 'ratio' => 9 ) + $always, $always ), 'Always first ignores the ratio.' );
		self::assertSame( 'General: 1 every 4 general', CallOrderPage::ruleNote( $three, $four ) );
		self::assertSame( 'General: always first', CallOrderPage::ruleNote( $three, $always ) );
	}

	public function test_a_location_s_save_goes_back_to_its_tab_with_what_it_did(): void {
		$location = self::location( 'Here' );
		$tab      = static fn( array $args ): string => LocationsPage::url( $location, LocationsPage::TAB_CALL, $args );
		$anchor   = '#waitcast-location-call-order';
		$errors   = array();
		self::assertSame( $tab( array( 'done' => 'order-general' ) ) . $anchor, CallOrderPage::saveLocation( $location, array( 'inherit' => '1' ), $errors ) );
		self::assertSame( $tab( array( 'done' => 'order-own' ) ) . $anchor, CallOrderPage::saveLocation( $location, array(), $errors ) );
		self::assertSame( $tab( array( 'done' => 'order-saved' ) ) . $anchor, CallOrderPage::saveLocation( $location, array(), $errors ) );
		self::assertSame( $tab( array( 'done' => 'order-saved', 'kept' => '1' ) ) . $anchor, CallOrderPage::saveLocation( $location, array( 'ratio' => '99' ), $errors ) );
		self::assertSame( $tab( array( 'done' => 'order-moved' ) ) . '#waitcast-block-' . CallOrder::RETURNED, CallOrderPage::saveLocation( $location, array( 'op' => 'up:' . CallOrder::RETURNED ), $errors ) );
		self::assertSame( $tab( array( 'done' => 'order-general' ) ) . $anchor, CallOrderPage::saveLocation( $location, array( 'op' => 'inherit', 'confirm_inherit' => '1' ), $errors ) );
		self::assertSame( array(), $errors );

		$notices = array();
		foreach ( array( 'own', 'general', 'saved', 'moved', 'removed', 'added', 'other' ) as $done ) {
			$notices[] = CallOrderPage::locationNotice( 'order-' . $done );
		}
		self::assertSame(
			array(
				'This location now has a call order of its own, a copy of the general one. Changes to the general order no longer reach it.',
				'This location follows the general call order.',
				'This location\'s call order saved. The general order is unchanged.',
				'Block moved and this location\'s call order saved.',
				'Block removed and this location\'s call order saved. Its settings are kept for when you add it back.',
				'Block added before Normal queue, with its earlier settings, and this location\'s call order saved.',
				'',
			),
			$notices
		);
	}

	public function test_the_side_column_lists_every_location_by_name(): void {
		$b = self::location( 'B place' );
		$a = self::location( 'A place' );
		self::location( 'C follows' );
		foreach ( array( $b, $a ) as $location ) {
			self::assertTrue( CallOrder::saveOwn( $location, self::order( array() ) ) );
		}
		self::assertSame( array( array( 'id' => $a, 'name' => 'A place' ), array( 'id' => $b, 'name' => 'B place' ) ), CallOrderPage::ownOrders() );
		CallOrder::recordMixed( array( $b, $a ) );
		self::assertSame( array( array( 'id' => $a, 'name' => 'A place' ), array( 'id' => $b, 'name' => 'B place' ) ), CallOrderPage::mixedLocations() );
	}

	public function test_the_screen_says_what_the_last_save_did_and_a_refusal_answers_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$notices = array(
			'saved'        => 'Call order saved. Every location that follows it calls by it at once.',
			'moved'        => 'Block moved and the call order saved.',
			'removed'      => 'Block removed and the call order saved. Its settings are kept for when you add it back.',
			'added'        => 'Block added before Normal queue, with its earlier settings, and the call order saved.',
			'tier-moved'   => 'Priority level moved and the call order saved.',
			'tier-removed' => 'Priority level removed and the call order saved.',
			'tier-added'   => 'Priority level added at the end. Name it, give it its letter and groups, and save.',
		);
		foreach ( $notices as $done => $text ) {
			$_GET = array( 'done' => $done );
			ob_start();
			CallOrderPage::render();
			self::assertStringContainsString( esc_html( $text ), (string) ob_get_clean(), $done );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$status = static fn(): callable => static function ( $message, $title, $args ): void {
			throw new \RuntimeException( (string) ( $args['response'] ?? '' ) );
		};
		add_filter( 'wp_die_handler', $status, 99 );
		foreach ( array( static fn() => CallOrderPage::render(), static fn() => CallOrderPage::process( array() ) ) as $call ) {
			try {
				$call();
				self::fail( 'An operator is refused.' );
			} catch ( \RuntimeException $refused ) {
				self::assertSame( '403', $refused->getMessage() );
			}
		}
		remove_filter( 'wp_die_handler', $status, 99 );
	}
}
