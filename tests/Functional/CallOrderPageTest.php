<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Settings → Call order (#366): who reaches it, what a save keeps, the
 * blocks' moves, removal and addition, the warnings, the simulation and the
 * side column.
 *
 * @covers \WaitCast\Admin\CallOrderPage
 * @covers \WaitCast\Admin\Menu
 */
final class CallOrderPageTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( CallOrder::OPTION );
		delete_option( CallOrder::MIXED_OPTION );
		delete_option( Holidays::OPTION );
		delete_option( PriorityTiers::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Enrolment',
			)
		);
		$this->desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( CallOrderPage::NONCE );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => Menu::CALL_ORDER,
		);
		ob_start();
		CallOrderPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * The general order's blocks, by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function blocks(): array {
		$out = array();
		foreach ( CallOrder::general()['blocks'] as $block ) {
			$out[ $block['id'] ] = $block;
		}
		return $out;
	}

	/**
	 * The ids of the general order's blocks, in order.
	 *
	 * @param bool $enabled Only the enabled ones.
	 * @return list<string>
	 */
	private static function ids( bool $enabled = true ): array {
		$ids = array();
		foreach ( CallOrder::general()['blocks'] as $block ) {
			if ( ! $enabled || $block['enabled'] ) {
				$ids[] = $block['id'];
			}
		}
		return $ids;
	}

	/**
	 * Issue a ticket.
	 *
	 * @param string $name The name.
	 * @param string $type The type.
	 * @param int    $now  The moment.
	 * @return array<string, mixed>
	 */
	private function issue( string $name, string $type, int $now ): array {
		$result = TicketService::issue( $this->service, $type, $name, TicketService::SOURCE_ISSUER, array(), $now );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	public function test_only_a_manager_of_locations_reaches_the_screen_and_its_form(): void {
		self::assertSame( Roles::MANAGE_LOCATIONS, Menu::sections()[ Menu::CALL_ORDER ]['cap'] );
		self::assertSame( 'settings', Menu::sections()[ Menu::CALL_ORDER ]['group'] );
		self::assertTrue( Menu::can( Menu::CALL_ORDER ), 'A Manager opens it.' );
		foreach ( array( 'subscriber', Roles::OPERATOR ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			self::assertFalse( Menu::can( Menu::CALL_ORDER ), $role );
			try {
				CallOrderPage::process( array( 'priority' => CallOrder::PRIORITY_RATIO ) );
				self::fail( "process ran for {$role}" );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
			try {
				$this->render();
				self::fail( "render ran for {$role}" );
			} catch ( \WPDieException $e ) {
				ob_end_clean();
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
		self::assertFalse( get_option( CallOrder::OPTION ) );
	}

	public function test_a_post_without_its_nonce_writes_nothing(): void {
		$_REQUEST = array();
		try {
			CallOrderPage::process( array( 'priority' => CallOrder::PRIORITY_RATIO ) );
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertFalse( get_option( CallOrder::OPTION ) );
		}
	}

	public function test_a_save_keeps_every_setting_through_the_sanitiser(): void {
		$redirect = CallOrderPage::process(
			array(
				'priority' => CallOrder::PRIORITY_RATIO,
				'ratio'    => '3',
				'order'    => array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE ),
				'blocks'   => array(
					CallOrder::RETURNED => array(
						'position'    => CallOrder::RETURN_NTH,
						'nth'         => '5',
						'max_returns' => '3',
						'window'      => '30',
						'caller'      => CallOrder::CALLER_DESK,
					),
					CallOrder::NORMAL   => array( 'leftover' => Locations::LEFTOVER_CARRY ),
				),
				'op'       => 'save',
			)
		);
		self::assertStringContainsString( 'section=' . Menu::CALL_ORDER, $redirect );
		self::assertStringContainsString( 'done=saved', $redirect );
		self::assertStringNotContainsString( 'kept=', $redirect );

		$order = CallOrder::general();
		self::assertSame( CallOrder::PRIORITY_RATIO, $order['priority'] );
		self::assertSame( 3, $order['ratio'] );
		$blocks = self::blocks();
		self::assertSame( CallOrder::RETURN_NTH, $blocks[ CallOrder::RETURNED ]['position'] );
		self::assertSame( 5, $blocks[ CallOrder::RETURNED ]['nth'] );
		self::assertSame( 3, $blocks[ CallOrder::RETURNED ]['max_returns'] );
		self::assertSame( 30, $blocks[ CallOrder::RETURNED ]['window'] );
		self::assertSame( CallOrder::CALLER_DESK, $blocks[ CallOrder::RETURNED ]['caller'] );
		self::assertSame( Locations::LEFTOVER_CARRY, $blocks[ CallOrder::NORMAL ]['leftover'] );
		self::assertSame( Locations::LEFTOVER_CARRY, CallOrder::leftover( $this->location ), 'The engine reads what was saved.' );
	}

	public function test_a_value_out_of_range_keeps_the_saved_one_and_says_so(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 4 );
		$this->block( CallOrder::RETURNED, array( 'max_returns' => 2 ) );
		$redirect = CallOrderPage::process(
			array(
				'priority' => 'sometimes',
				'ratio'    => '50',
				'order'    => array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE ),
				'blocks'   => array(
					CallOrder::RETURNED => array(
						'max_returns' => '9',
						'window'      => '-1',
						'caller'      => 'anyone',
						'position'    => CallOrder::RETURN_FIRST,
					),
					CallOrder::NORMAL   => array( 'leftover' => 'shred' ),
				),
			)
		);
		self::assertStringContainsString( 'kept=1', $redirect );
		$order = CallOrder::general();
		self::assertSame( CallOrder::PRIORITY_RATIO, $order['priority'] );
		self::assertSame( 4, $order['ratio'] );
		$blocks = self::blocks();
		self::assertSame( 2, $blocks[ CallOrder::RETURNED ]['max_returns'] );
		self::assertSame( 0, $blocks[ CallOrder::RETURNED ]['window'] );
		self::assertSame( CallOrder::CALLER_ANY, $blocks[ CallOrder::RETURNED ]['caller'] );
		self::assertSame( CallOrder::RETURN_FIRST, $blocks[ CallOrder::RETURNED ]['position'], 'A valid field beside refused ones is saved.' );
		self::assertSame( Locations::LEFTOVER_DISCARD, $blocks[ CallOrder::NORMAL ]['leftover'] );

		$html = $this->render( array( 'kept' => '1' ) );
		self::assertStringContainsString( 'A value out of its range kept its saved setting.', $html );
	}

	public function test_normal_queue_can_be_neither_removed_nor_moved_off_last(): void {
		foreach ( array( 'remove:normal', 'up:normal', 'down:forwarded', 'save' ) as $op ) {
			CallOrderPage::process(
				array(
					'order' => array( CallOrder::NORMAL, CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE ),
					'op'    => $op,
				)
			);
			$ids = self::ids();
			self::assertSame( CallOrder::NORMAL, end( $ids ), $op );
			self::assertTrue( self::blocks()[ CallOrder::NORMAL ]['enabled'], $op );
		}
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), self::ids() );

		$html = $this->render();
		self::assertStringNotContainsString( 'value="remove:normal"', $html );
		self::assertStringNotContainsString( 'value="up:normal"', $html );
		self::assertStringNotContainsString( 'name="order[]" value="normal"', $html );
		self::assertMatchesRegularExpression( '/value="down:desk_service"\s+disabled/', $html, 'The block above Normal queue cannot go down.' );
		self::assertMatchesRegularExpression( '/value="up:forwarded"\s+disabled/', $html, 'The first block cannot go up.' );
	}

	public function test_up_and_down_move_a_block_and_save_what_was_typed_with_it(): void {
		$base     = array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE );
		$redirect = CallOrderPage::process(
			array(
				'order'  => $base,
				'ratio'  => '7',
				'blocks' => array( CallOrder::RETURNED => array( 'window' => '45' ) ),
				'op'     => 'up:returned',
			)
		);
		self::assertStringContainsString( 'done=moved', $redirect );
		self::assertStringEndsWith( '#waitcast-block-returned', $redirect );
		self::assertSame( array( CallOrder::RETURNED, CallOrder::FORWARDED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), self::ids() );
		self::assertSame( 7, CallOrder::general()['ratio'] );
		self::assertSame( 45, self::blocks()[ CallOrder::RETURNED ]['window'] );

		CallOrderPage::process(
			array(
				'order' => self::ids(),
				'op'    => 'down:returned',
			)
		);
		self::assertSame( $base, array_slice( self::ids(), 0, 3 ) );
	}

	public function test_remove_then_add_restores_the_block_with_its_settings(): void {
		$this->block(
			CallOrder::RETURNED,
			array(
				'position'    => CallOrder::RETURN_END,
				'max_returns' => 4,
				'window'      => 90,
				'caller'      => CallOrder::CALLER_DESK,
			)
		);
		$before = self::blocks()[ CallOrder::RETURNED ];

		$redirect = CallOrderPage::process(
			array(
				'order' => array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE ),
				'op'    => 'remove:returned',
			)
		);
		self::assertStringContainsString( 'done=removed', $redirect );
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), self::ids() );
		self::assertFalse( self::blocks()[ CallOrder::RETURNED ]['enabled'] );
		self::assertNull( CallOrder::returned( $this->location ), 'The engine no longer walks it.' );

		$html = $this->render( array( 'done' => 'removed' ) );
		self::assertStringContainsString( 'value="add:returned"', $html, 'It is listed under Available blocks.' );
		self::assertStringNotContainsString( 'name="blocks[returned][position]"', $html, 'A removed block posts no field, so its settings stay.' );
		self::assertStringContainsString( 'Its settings are kept', $html );

		// A save while it is out leaves its settings alone.
		CallOrderPage::process( array( 'order' => array( CallOrder::FORWARDED, CallOrder::DESK_SERVICE ) ) );

		$redirect = CallOrderPage::process(
			array(
				'order' => array( CallOrder::DESK_SERVICE, CallOrder::FORWARDED ),
				'op'    => 'add:returned',
			)
		);
		self::assertStringContainsString( 'done=added', $redirect );
		self::assertSame( array( CallOrder::DESK_SERVICE, CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::NORMAL ), self::ids(), 'Added back just before Normal queue.' );
		$before['enabled'] = true;
		self::assertSame( $before, self::blocks()[ CallOrder::RETURNED ], 'Its settings came back as they were.' );
	}

	public function test_adding_a_block_already_in_the_order_or_an_unknown_one_changes_nothing(): void {
		CallOrderPage::process(
			array(
				'order' => array( CallOrder::FORWARDED, 'nonsense', CallOrder::RETURNED, CallOrder::FORWARDED ),
				'op'    => 'add:forwarded',
			)
		);
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::NORMAL ), self::ids() );
		CallOrderPage::process(
			array(
				'order' => array( CallOrder::FORWARDED ),
				'op'    => 'add:nonsense',
			)
		);
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::NORMAL ), self::ids() );
	}

	public function test_the_screen_draws_the_summary_the_rule_the_blocks_and_their_chips(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 3 );
		$html = $this->render();
		self::assertStringContainsString( 'One priority ticket after every 3 general calls, and each desk takes them from Forwarded, Returned, Desk&#039;s service and Normal queue, in this order.', $html );
		self::assertSame( array( 'G', 'G', 'G', 'P', 'G', 'G', 'G', 'P' ), CallOrderPage::strip( CallOrder::general() ) );
		self::assertSame( 2, substr_count( $html, '<li class="is-priority">P</li>' ) );
		self::assertStringContainsString( 'Goes back 2nd', $html );
		self::assertStringContainsString( 'Left at the end of the day: marked unattended', $html );
		self::assertSame( 4, substr_count( $html, 'class="wc-admin-card wc-call-block"' ) );
		self::assertSame( 2, substr_count( $html, '<details class="wc-call-settings">' ), 'Returned and Normal queue have settings.' );
		self::assertStringContainsString( 'Every block is in the order.', $html );
		self::assertStringContainsString( 'name="blocks[normal][leftover]"', $html );

		$this->rule( CallOrder::PRIORITY_ALWAYS );
		self::assertStringStartsWith( 'Priority tickets first', CallOrderPage::summary( CallOrder::general() ) );
		self::assertSame( array( 'G', 'G', '…', 'G', 'P', 'G', 'G', '…', 'G', 'P' ), CallOrderPage::strip( array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 12 ) + CallOrder::general() ) );
	}

	public function test_returned_warns_only_while_no_location_following_the_order_marks_absent(): void {
		self::assertArrayNotHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::general() ) );
		self::assertStringNotContainsString( 'data-wc-call-warning="returned"', $this->render() );

		Locations::update( $this->location, array( 'absent_marking' => false ) );
		self::assertArrayHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::general() ) );
		self::assertStringContainsString( 'data-wc-call-warning="returned"', $this->render() );

		// A location with its own order does not count for the general one.
		$own = (int) Locations::insert(
			array(
				'name'           => 'Annex',
				'absent_marking' => true,
			)
		);
		CallOrder::saveOwn( $own, CallOrder::defaults() );
		self::assertArrayHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::general() ) );
		CallOrder::saveOwn( $own, null );
		self::assertArrayNotHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::general() ) );

		// Out of the order, nothing to warn about.
		Locations::update( $own, array( 'absent_marking' => false ) );
		$this->order( array( CallOrder::FORWARDED => array() ) );
		self::assertArrayNotHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::general() ) );
	}

	public function test_desks_service_warns_while_no_desk_following_the_order_takes_a_service_first(): void {
		self::assertArrayHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( CallOrder::general() ) );
		self::assertStringContainsString( 'data-wc-call-warning="desk_service"', $this->render() );

		// A desk that takes a service first (#367) gives the block something to offer.
		self::assertTrue(
			Desks::update(
				$this->desk,
				array(
					'serves'     => Desks::SERVES_PREFER,
					'service_id' => $this->service,
				)
			)
		);
		self::assertArrayNotHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( CallOrder::general() ) );
		self::assertStringNotContainsString( 'data-wc-call-warning="desk_service"', $this->render() );

		// Not when its location keeps an order of its own.
		CallOrder::saveOwn( $this->location, CallOrder::defaults() );
		self::assertArrayHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( CallOrder::general() ) );
		CallOrder::saveOwn( $this->location, null );
		Desks::update(
			$this->desk,
			array(
				'serves'     => Desks::SERVES_ALL,
				'service_id' => null,
			)
		);

		$this->order(
			array(
				CallOrder::FORWARDED => array(),
				CallOrder::RETURNED  => array(),
			)
		);
		self::assertSame( array(), CallOrderPage::warnings( CallOrder::general() ) );
		self::assertStringNotContainsString( 'data-wc-call-warning', $this->render() );
	}

	public function test_the_simulation_lists_codes_in_call_order_and_writes_nothing(): void {
		global $wpdb;
		$now     = time();
		$general = $this->issue( 'Maria Silva', TicketService::TYPE_GENERAL, $now - 30 );
		$this->issue( 'João Souza', TicketService::TYPE_GENERAL, $now - 20 );
		$priority = $this->issue( 'Ana Lima', TicketService::TYPE_PRIORITY, $now - 10 );

		$table    = Schema::table( Schema::TICKETS );
		$snapshot = static fn(): array => array(
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $table ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a test reading the plugin's own table.
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( Schema::DESKS ) ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a test reading the plugin's own table.
			get_option( CallOrder::OPTION ),
		);
		$before = $snapshot();
		$writes = array();
		$watch  = static function ( string $query ) use ( &$writes ): string {
			if ( 1 !== preg_match( '/^\s*(SELECT|SHOW)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		$simulated = CallOrderPage::simulate( $this->desk, $now );
		$html      = $this->render( array( 'desk' => (string) $this->desk ) );
		remove_filter( 'query', $watch );

		self::assertSame( array(), $writes, 'The simulation only reads.' );
		self::assertSame( $before, $snapshot() );
		self::assertIsArray( $simulated );
		self::assertSame( array( (string) $priority['code'], (string) $general['code'], 'A002' ), array_column( $simulated, 'code' ), 'Priority first, then by issue.' );
		self::assertSame( array( CallOrder::NORMAL ), array_values( array_unique( array_column( $simulated, 'block' ) ) ) );
		self::assertStringContainsString( '<span class="wc-tickets-code">' . esc_html( (string) $priority['code'] ) . '</span>', $html );
		foreach ( array( 'Maria', 'João', 'Ana', 'Lima' ) as $name ) {
			self::assertStringNotContainsString( $name, $html, 'Codes only, never a name.' );
		}
		self::assertMatchesRegularExpression( '/<option value="' . $this->desk . '"\s+selected/', $html );
	}

	public function test_the_simulation_stops_at_five_and_says_when_nothing_waits(): void {
		$now = time();
		self::assertSame( array(), CallOrderPage::simulate( $this->desk, $now ) );
		self::assertNull( CallOrderPage::simulate( 999999, $now ) );
		self::assertStringContainsString( 'Nothing waits for this desk now.', $this->render( array( 'desk' => (string) $this->desk ) ) );
		for ( $i = 0; $i < 7; $i++ ) {
			$this->issue( 'Person ' . $i, TicketService::TYPE_GENERAL, $now - 60 + $i );
		}
		self::assertCount( CallOrderPage::SIMULATE, (array) CallOrderPage::simulate( $this->desk, $now ) );
		self::assertStringContainsString( '<optgroup label="Reception">', $this->render() );
	}

	public function test_the_side_column_lists_the_locations_with_their_own_order_and_the_mixed_ones(): void {
		$html = $this->render();
		self::assertStringContainsString( 'None: every location follows this order.', $html );
		self::assertStringNotContainsString( 'data-wc-call-mixed', $html );

		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		CallOrder::saveOwn( $annex, CallOrder::defaults() );
		CallOrder::recordMixed( array( $this->location, 424242 ) );
		self::assertSame(
			array(
				array(
					'id'   => $annex,
					'name' => 'Annex',
				),
			),
			CallOrderPage::ownOrders()
		);
		self::assertSame(
			array(
				array(
					'id'   => $this->location,
					'name' => 'Reception',
				),
			),
			CallOrderPage::mixedLocations(),
			'A location deleted since is left out.'
		);
		$html = $this->render();
		self::assertStringContainsString( 'href="' . esc_url( LocationsPage::url( $annex, LocationsPage::TAB_CALL ) . '#waitcast-location-call-order' ) . '">Annex</a>', $html );
		self::assertStringContainsString( 'data-wc-call-mixed', $html );
		self::assertStringContainsString( 'href="' . esc_url( LocationsPage::url( $this->location, LocationsPage::TAB_CALL ) . '#waitcast-location-call-order' ) . '">Reception</a>', $html );
	}

	public function test_the_queues_tab_points_to_the_call_order(): void {
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_QUEUES,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'href="' . esc_url( Menu::url( Menu::CALL_ORDER ) ) . '"', $html );
		self::assertStringContainsString( 'follows the general order', $html );
		foreach ( array( '[priority]', '[ratio]', 'return_position', 'max_returns' ) as $field ) {
			self::assertStringNotContainsString( $field, $html, 'The queues carry no call order field.' );
		}
	}

	public function test_the_levels_are_edited_inside_the_priority_card_and_saved_with_the_form(): void {
		$html = $this->render();
		self::assertStringContainsString( 'data-wc-tiers', $html );
		self::assertStringContainsString( 'name="tiers[t1][name]"', $html );
		self::assertStringContainsString( 'name="tiers[t2][groups][]" value="breastfeeding"', $html );
		self::assertStringContainsString( 'value="tier-add"', $html );
		self::assertStringNotContainsString( 'data-wc-tiers-lock', $html, 'Nothing open, nothing pending: unlocked.' );

		$url = CallOrderPage::process( array( 'op' => 'tier-up:t2', 'tiers' => array( 't2' => array( 'name' => 'Everyone else', 'letter' => 'P', 'color' => 'blue', 'groups' => array( 'pregnant' ), 'text' => 'Them.' ) ) ) );
		self::assertSame( Menu::url( Menu::CALL_ORDER, array( 'done' => 'tier-moved' ) ) . '#waitcast-tier-t2', $url );
		self::assertSame( array( 't2', 't1' ), PriorityTiers::ids() );
		self::assertSame( 'Everyone else', PriorityTiers::find( 't2' )['name'] ?? null );
		self::assertStringContainsString( 'Priority level moved and the call order saved.', $this->render( array( 'done' => 'tier-moved' ) ) );
	}

	public function test_a_locked_level_keeps_its_letter_and_place_and_the_screen_says_why(): void {
		Desks::update( $this->desk, array( 'is_open' => true ) );
		$html = $this->render();
		self::assertStringContainsString( 'data-wc-tiers-lock', $html );
		self::assertStringContainsString( '1 desks open and 0 tickets pending', $html );
		self::assertMatchesRegularExpression( '/name="tiers\[t1\]\[letter\]"[^>]*disabled/', $html );

		$url = CallOrderPage::process( array( 'op' => 'tier-remove:t1' ) );
		self::assertSame( Menu::url( Menu::CALL_ORDER, array( 'done' => 'saved', 'refused' => 1 ) ), $url );
		self::assertSame( array( 't1', 't2' ), PriorityTiers::ids() );
		self::assertStringContainsString( 'they are locked while a desk is open or a ticket is pending', $this->render( array( 'refused' => '1' ) ) );
	}

	public function test_a_location_s_own_order_lists_the_levels_without_editing_them(): void {
		CallOrder::saveOwn( $this->location, CallOrder::general() );
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_CALL,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'class="wc-tiers-summary"', $html );
		self::assertStringContainsString( 'The levels are the same in every location', $html );
		self::assertStringNotContainsString( 'name="tiers[', $html );
	}

	public function test_the_queues_tab_points_to_the_location_s_own_order_when_it_has_one(): void {
		self::assertTrue( CallOrder::saveOwn( $this->location, CallOrder::general() ) );
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_QUEUES,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'follows this location&#039;s own call order', $html );
		self::assertStringContainsString( 'href="' . esc_url( LocationsPage::url( $this->location, LocationsPage::TAB_CALL ) ) . '"', $html );
		self::assertStringNotContainsString( 'follows the general order', $html );
	}

	public function test_a_list_in_a_sentence_reads_in_the_site_s_language(): void {
		self::assertSame( '', CallOrderPage::listOf( array() ) );
		self::assertSame( 'A', CallOrderPage::listOf( array( 'A' ) ) );
		self::assertSame( 'A and B', CallOrderPage::listOf( array( 'A', 'B' ) ) );
		self::assertSame( 'A, B and C', CallOrderPage::listOf( array( 'A', 'B', 'C' ) ) );

		self::assertTrue( load_textdomain( 'waitcast', dirname( __DIR__, 2 ) . '/languages/waitcast-pt_BR.mo' ) );
		try {
			self::assertSame( 'A, B e C', CallOrderPage::listOf( array( 'A', 'B', 'C' ) ) );
		} finally {
			unload_textdomain( 'waitcast' );
		}
	}

	public function test_a_level_s_colour_is_picked_from_swatches_of_the_colour_itself(): void {
		$html = $this->render();
		$tier = PriorityTiers::last();
		foreach ( array_keys( PriorityTiers::COLORS ) as $color ) {
			self::assertStringContainsString( 'wc-card-swatch is-tier-' . $color . '"', $html );
		}
		self::assertMatchesRegularExpression( '/name="tiers\[' . preg_quote( (string) $tier['id'], '/' ) . '\]\[color\]" value="' . $tier['color'] . '"\s+checked/', $html, 'The stored colour is the one ticked.' );
		self::assertStringNotContainsString( '<select name="tiers[' . $tier['id'] . '][color]"', $html, 'No list of colour names (#575).' );
	}
}
