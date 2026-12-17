<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\CallSequence;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * A location's own call order on its Call order tab (#564), and a desk that takes one
 * service first (#367, phase 3 of #364): inheriting and leaving the general
 * order, editing an own order without touching the general one, Back to the
 * general order, the marks where it differs, its warnings, and the Desk's
 * service block fed by "Every service, one first".
 *
 * @covers \WaitCast\Admin\CallOrderPage
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\CallOrder
 */
final class LocationCallOrderTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $queue;
	private int $service;
	private int $records;
	private int $desk;

	/**
	 * The moment the next step of a test happens.
	 */
	private int $clock = self::NOW;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( CallOrder::OPTION );
		delete_option( CallOrder::MIXED_OPTION );
		delete_option( Holidays::OPTION );
		$this->clock    = self::NOW;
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
		$this->records  = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $this->queue,
				'name'           => 'Records',
				'prefix_general' => 'R',
			)
		);
		$this->desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * The page keeps a refused form for the render of the same request; no
	 * test should see another's.
	 */
	private function resetState(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			$property = new \ReflectionProperty( LocationsPage::class, $name );
			$property->setValue( null, array() );
		}
	}

	/**
	 * Post the location's call order form.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @param int                  $location The location, this one by default.
	 */
	private function post( array $fields, int $location = 0 ): ?string {
		return LocationsPage::process(
			$fields + array(
				'waitcast_action' => CallOrderPage::LOCATION_ACTION,
				'location'        => (string) ( $location ? $location : $this->location ),
				'inherit'         => '0',
			)
		);
	}

	/**
	 * Print the location's Call order tab.
	 */
	private function render(): string {
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_CALL,
		);
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * The enabled blocks of an order, in order.
	 *
	 * @param array<string, mixed> $order The order.
	 * @return list<string>
	 */
	private static function ids( array $order ): array {
		$ids = array();
		foreach ( $order['blocks'] as $block ) {
			if ( $block['enabled'] ) {
				$ids[] = $block['id'];
			}
		}
		return $ids;
	}

	/**
	 * Issue a ticket of a service.
	 *
	 * @param int    $service The service.
	 * @param string $name    The name.
	 * @return array<string, mixed>
	 */
	private function issue( int $service, string $name ): array {
		$this->clock += 10;
		$result       = TicketService::issue( $service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), $this->clock );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * The codes a desk would call now, in order.
	 *
	 * @param int $desk The desk.
	 * @return list<string>
	 */
	private function sequence( int $desk ): array {
		$codes = array();
		foreach ( (array) CallOrderPage::simulate( $desk, $this->clock ) as $call ) {
			$codes[] = $call['code'];
		}
		return $codes;
	}

	public function test_an_inheriting_location_follows_the_general_order_and_an_own_order_does_not(): void {
		self::assertNull( CallOrder::own( $this->location ) );
		$this->rule( CallOrder::PRIORITY_RATIO, 4 );
		self::assertSame( array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 4 ), CallOrder::rule( $this->location ), 'An inheriting location follows a change at once.' );

		$redirect = $this->post( array( 'op' => 'save' ) );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_CALL, array( 'done' => 'order-own' ) ) . '#waitcast-location-call-order', $redirect );
		self::assertSame( CallOrder::general(), CallOrder::own( $this->location ), 'Turning Use the general order off copies the general order.' );

		$this->rule( CallOrder::PRIORITY_ALWAYS );
		$this->order( array( CallOrder::FORWARDED => array() ) );
		self::assertSame( array( 'priority' => CallOrder::PRIORITY_RATIO, 'ratio' => 4 ), CallOrder::rule( $this->location ), 'An own order does not follow the general one.' );
		self::assertArrayHasKey( CallOrder::RETURNED, CallOrder::forLocation( $this->location ) );

		$general = get_option( CallOrder::OPTION );
		self::assertNotNull( $this->post( array( 'op' => 'remove:' . CallOrder::FORWARDED ) ) );
		self::assertNotNull(
			$this->post(
				array(
					'op'       => 'up:' . CallOrder::DESK_SERVICE,
					'priority' => CallOrder::PRIORITY_RATIO,
					'ratio'    => '6',
					'order'    => array( CallOrder::RETURNED, CallOrder::DESK_SERVICE ),
					'blocks'   => array( CallOrder::RETURNED => array( 'position' => CallOrder::RETURN_FIRST ) ),
				)
			)
		);
		$own = CallOrder::own( $this->location );
		self::assertIsArray( $own );
		self::assertSame( array( CallOrder::DESK_SERVICE, CallOrder::RETURNED, CallOrder::NORMAL ), self::ids( $own ) );
		self::assertSame( 6, $own['ratio'] );
		self::assertSame( $general, get_option( CallOrder::OPTION ), 'Editing a location\'s order never changes the general option.' );
	}

	public function test_back_to_the_general_order_deletes_the_own_order_only_when_confirmed(): void {
		CallOrder::saveOwn( $this->location, CallOrder::defaults() );

		self::assertNull( $this->post( array( 'inherit' => '1' ) ), 'Without the confirmation the form is refused.' );
		self::assertNotNull( CallOrder::own( $this->location ) );
		$html = $this->render();
		self::assertStringContainsString( 'Tick the confirmation to go back to the general order', $html );
		self::assertMatchesRegularExpression( '/id="waitcast-location-inherit" type="checkbox" name="inherit" value="1"\s+checked/', $html, 'The toggle keeps what was posted.' );
		self::assertMatchesRegularExpression( '/class="wc-call-back" data-wc-shown-by="waitcast-location-inherit"\s+>/', $html, 'The confirmation shows.' );
		$this->resetState();

		$redirect = $this->post(
			array(
				'op'              => 'inherit',
				'confirm_inherit' => '1',
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_CALL, array( 'done' => 'order-general' ) ) . '#waitcast-location-call-order', $redirect );
		self::assertNull( CallOrder::own( $this->location ) );
		self::assertNull( Locations::find( $this->location )['call_order'], 'The own order is NULL again.' );

		// Saved while it already inherits, nothing changes.
		self::assertNotNull( $this->post( array( 'inherit' => '1' ) ) );
		self::assertNull( CallOrder::own( $this->location ) );
	}

	public function test_the_call_order_tab_shows_the_inherited_order_read_only_or_the_editor_with_its_differences(): void {
		$html = $this->render();
		self::assertStringContainsString( 'id="waitcast-location-call-order"', $html );
		self::assertMatchesRegularExpression( '/id="waitcast-location-inherit" type="checkbox" name="inherit" value="1"\s+checked/', $html );
		self::assertStringContainsString( 'class="wc-call-inherited"', $html );
		self::assertStringContainsString( esc_url( Menu::url( Menu::CALL_ORDER ) ), $html );
		self::assertStringNotContainsString( 'wc-call-block', $html, 'No editor while it follows the general order.' );
		self::assertStringNotContainsString( '<span>End of the day</span>', $html, 'The end of the day is on Hours and day (#564).' );
		self::assertStringContainsString( '<span>Absent and returned</span>', $html );

		$order           = CallOrder::general();
		$order['blocks'] = array(
			array(
				'id'      => CallOrder::RETURNED,
				'enabled' => true,
				'window'  => 30,
			),
			array(
				'id'      => CallOrder::FORWARDED,
				'enabled' => true,
			),
			array(
				'id'      => CallOrder::DESK_SERVICE,
				'enabled' => false,
			),
		);
		$order['priority'] = CallOrder::PRIORITY_RATIO;
		CallOrder::saveOwn( $this->location, $order );

		$html = $this->render();
		self::assertStringNotContainsString( 'class="wc-call-inherited"', $html );
		self::assertSame( 3, substr_count( $html, 'class="wc-admin-card wc-call-block"' ) );
		self::assertStringContainsString( 'name="op" value="inherit"', $html );
		self::assertStringContainsString( 'id="waitcast-location-inherit-confirm"', $html );
		self::assertMatchesRegularExpression( '/class="wc-call-back" data-wc-shown-by="waitcast-location-inherit"\s+hidden/', $html );

		$notes = CallOrderPage::differences( CallOrder::own( $this->location ), CallOrder::general() );
		self::assertSame( array( 'General: 2nd', 'Settings differ from the general order' ), $notes[ CallOrder::RETURNED ] );
		self::assertSame( array( 'General: 1st' ), $notes[ CallOrder::FORWARDED ] );
		self::assertArrayNotHasKey( CallOrder::NORMAL, $notes, 'Normal queue is always last, and its settings are the same.' );
		self::assertStringContainsString( 'data-wc-call-diff="returned"', $html );
		self::assertStringContainsString( 'General: 2nd', $html );
		self::assertStringContainsString( 'data-wc-call-diff="rule"', $html );
		self::assertSame( 'General: always first', CallOrderPage::ruleNote( CallOrder::own( $this->location ), CallOrder::general() ) );
		self::assertSame( '', CallOrderPage::ruleNote( CallOrder::general(), CallOrder::general() ) );

		$this->order( array( CallOrder::FORWARDED => array() ) );
		self::assertSame( array( 'General: not in the order' ), CallOrderPage::differences( CallOrder::own( $this->location ), CallOrder::general() )[ CallOrder::RETURNED ] );
	}

	public function test_an_own_order_warns_for_its_own_location(): void {
		CallOrder::saveOwn( $this->location, CallOrder::defaults() );
		$warnings = CallOrderPage::warnings( CallOrder::own( $this->location ), $this->location );
		self::assertArrayNotHasKey( CallOrder::RETURNED, $warnings, 'The location lets operators mark absent.' );
		self::assertArrayHasKey( CallOrder::DESK_SERVICE, $warnings, 'No desk here takes a service first.' );

		Locations::update( $this->location, array( 'absent_marking' => false ) );
		self::assertArrayHasKey( CallOrder::RETURNED, CallOrderPage::warnings( CallOrder::own( $this->location ), $this->location ) );

		Desks::update(
			$this->desk,
			array(
				'serves'     => Desks::SERVES_PREFER,
				'service_id' => $this->records,
			)
		);
		self::assertArrayNotHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( CallOrder::own( $this->location ), $this->location ) );
		self::assertArrayHasKey( CallOrder::DESK_SERVICE, CallOrderPage::warnings( CallOrder::general() ), 'A desk of a location with its own order does not count for the general one.' );
		self::assertStringContainsString( 'data-wc-call-warning="returned"', $this->render() );
	}

	public function test_a_desk_takes_its_preferred_service_first_and_other_desks_are_unaffected(): void {
		$other = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
			)
		);
		$this->issue( $this->service, 'Ana Souza' );
		$this->issue( $this->service, 'Bruno Lima' );
		$this->issue( $this->records, 'Carla Dias' );
		$this->issue( $this->service, 'Davi Melo' );
		$this->issue( $this->records, 'Elisa Rocha' );

		self::assertSame( array( 'A001', 'A002', 'R003', 'A004', 'R005' ), $this->sequence( $this->desk ), 'Before any preference, the issue order.' );

		$saved = Desks::update(
			$this->desk,
			array(
				'serves'     => Desks::SERVES_PREFER,
				'service_id' => $this->records,
			)
		);
		self::assertTrue( $saved );
		self::assertSame( $this->records, Desks::preferred( Desks::find( $this->desk ) ) );
		self::assertSame( array(), Desks::filter( Desks::find( $this->desk ) ), 'Every service, one first narrows nothing.' );
		self::assertSame( array( 'R003', 'R005', 'A001', 'A002', 'A004' ), $this->sequence( $this->desk ), 'Its service first, then every other ticket.' );
		self::assertSame( array( 'A001', 'A002', 'R003', 'A004', 'R005' ), $this->sequence( $other ), 'Another desk calls that service in the normal order.' );

		$pick = CallSequence::forDesk( Desks::find( $this->desk ), '2026-12-07' )->pick();
		self::assertIsArray( $pick );
		self::assertSame( CallOrder::DESK_SERVICE, $pick['block'] );

		// Without the Desk's service block, the preference changes nothing.
		$this->order( array( CallOrder::FORWARDED => array() ) );
		self::assertSame( array( 'A001', 'A002', 'R003', 'A004', 'R005' ), $this->sequence( $this->desk ) );
	}

	public function test_the_preferred_service_must_be_a_service_of_the_desk_s_location(): void {
		$annex   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue   = (int) Queues::insert(
			array(
				'location_id' => $annex,
				'name'        => 'Main',
			)
		);
		$foreign = (int) Services::insert(
			array(
				'location_id' => $annex,
				'queue_id'    => $queue,
				'name'        => 'Elsewhere',
			)
		);
		$refused = Desks::update(
			$this->desk,
			array(
				'serves'     => Desks::SERVES_PREFER,
				'service_id' => $foreign,
			)
		);
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'service_id', $refused->get_error_data()['column'] );
		self::assertInstanceOf( WP_Error::class, Desks::update( $this->desk, array( 'serves' => Desks::SERVES_PREFER ) ), 'A preference names its service.' );
		self::assertSame( Desks::SERVES_ALL, Desks::find( $this->desk )['serves'] );

		// Through the Desks tab, the refusal is kept beside the field.
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post                 = array(
			'waitcast_action' => 'save_desks',
			'location'        => (string) $this->location,
			'desks'           => array(
				$this->desk => array(
					'label'      => 'Desk 1',
					'serves'     => Desks::SERVES_PREFER,
					'service_id' => (string) $foreign,
				),
			),
		);
		self::assertNull( LocationsPage::process( $post ) );
		$this->resetState();
		$post['desks'][ $this->desk ]['service_id'] = (string) $this->records;
		self::assertNotNull( LocationsPage::process( $post ) );
		self::assertSame( $this->records, Desks::find( $this->desk )['service_id'] );
		self::assertSame( Desks::SERVES_PREFER, Desks::find( $this->desk )['serves'] );

		// The service a desk prefers is not deleted from under it.
		self::assertInstanceOf( WP_Error::class, Services::delete( $this->records ) );
	}
}
