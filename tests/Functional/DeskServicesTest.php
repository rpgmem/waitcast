<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\AbsentTickets;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Tickets;
use WP_Error;
use WP_UnitTestCase;

/**
 * How a desk serves each service (#581): in full, priority tickets only or
 * not at all, kept as exceptions, with one service first; the engine, the
 * console's counts, a return and the estimate follow it, the Desks tab
 * edits it.
 *
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Model\Services
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\Estimate
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Queue\AbsentTickets
 */
final class DeskServicesTest extends WP_UnitTestCase {

	private int $location;
	private int $front;
	private int $finance;
	private int $enrol;
	private int $records;
	private int $refunds;
	private int $operator;
	private int $desk;
	private int $issued = 0;

	public function set_up(): void {
		parent::set_up();
		$this->issued = 0;
		Roles::sync();
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$this->front    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Front' ) );
		$this->finance  = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		$this->enrol    = $this->service( $this->front, 'Enrolment', 'A' );
		$this->records  = $this->service( $this->front, 'Records', 'R' );
		$this->refunds  = $this->service( $this->finance, 'Refunds', 'F' );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->desk     = $this->openDesk( 'Desk 1' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		foreach ( array( 'errors', 'old' ) as $name ) {
			( new \ReflectionProperty( LocationsPage::class, $name ) )->setValue( null, array() );
		}
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * A service of a queue.
	 *
	 * @param int    $queue  The queue.
	 * @param string $name   Its name.
	 * @param string $letter Its letter.
	 */
	private function service( int $queue, string $name, string $letter ): int {
		return (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => $name,
				'prefix_general' => $letter,
			)
		);
	}

	/**
	 * A desk open for the operator now.
	 *
	 * @param string $label Its name.
	 */
	private function openDesk( string $label ): int {
		return (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => $label,
				'is_open'     => true,
				'opened_by'   => $this->operator,
				'opened_at'   => time(),
			)
		);
	}

	/**
	 * Issue a ticket.
	 *
	 * @param int    $service The service.
	 * @param string $type    The kind.
	 * @return array<string, mixed>
	 */
	private function issue( int $service, string $type = TicketService::TYPE_GENERAL ): array {
		$issued = TicketService::issue( $service, $type, 'Person ' . ( ++$this->issued ), TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	/**
	 * Every code a desk calls, finishing each.
	 *
	 * @param int $desk The desk.
	 * @return list<string>
	 */
	private function callAll( int $desk ): array {
		$codes = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$called = TicketService::callNext( $desk, $this->operator );
			if ( ! is_array( $called ) ) {
				break;
			}
			$codes[] = (string) $called['code'];
			TicketService::finish( (int) $called['id'], $desk );
		}
		return $codes;
	}

	/**
	 * Print the Desks tab.
	 */
	private function render(): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_DESKS,
		);
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	public function test_a_desk_serves_every_service_in_full_until_told_otherwise(): void {
		self::assertSame( array(), Desks::modes( $this->desk ) );
		self::assertSame( Desks::MODE_ALL, Desks::mode( $this->desk, $this->enrol ) );
		$desk = Desks::find( $this->desk );
		self::assertTrue( Desks::takes( $desk, $this->enrol, TicketService::TYPE_GENERAL ) );

		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_PRIORITY, $this->refunds => Desks::MODE_ALL ) ) );
		self::assertSame( array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_PRIORITY ), Desks::modes( $this->desk ), 'Only the exceptions are kept.' );
		self::assertFalse( Desks::takes( $desk, $this->enrol, TicketService::TYPE_PRIORITY ) );
		self::assertFalse( Desks::takes( $desk, $this->records, TicketService::TYPE_GENERAL ) );
		self::assertTrue( Desks::takes( $desk, $this->records, TicketService::TYPE_PRIORITY ) );
		self::assertTrue( Desks::takes( $desk, $this->refunds, TicketService::TYPE_GENERAL ) );

		$later = $this->service( $this->front, 'Second copy', 'S' );
		self::assertTrue( Desks::takes( $desk, $later, TicketService::TYPE_GENERAL ), 'A service created later is served in full.' );

		self::assertTrue( Desks::setModes( $this->desk, array() ) );
		self::assertSame( array(), Desks::modes( $this->desk ), 'Every row goes when every service is served in full again.' );
	}

	public function test_modes_are_checked_before_anything_is_written(): void {
		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue     = (int) Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Main' ) );
		$foreign   = (int) Services::insert( array( 'location_id' => $elsewhere, 'queue_id' => $queue, 'name' => 'Theirs' ) );

		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_PRIORITY ) ) );
		foreach ( array( array( $foreign => Desks::MODE_NONE ), array( $this->enrol => 'sometimes' ), array( 999999 => Desks::MODE_NONE ) ) as $modes ) {
			$refused = Desks::setModes( $this->desk, $modes );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'mode', $refused->get_error_data()['column'] );
		}
		self::assertSame( array( $this->records => Desks::MODE_PRIORITY ), Desks::modes( $this->desk ), 'A refused table changes nothing.' );
		self::assertSame( 'waitcast_not_found', Desks::setModes( 999999, array() )->get_error_code() );
	}

	public function test_a_desk_serves_at_least_one_service_of_its_queues(): void {
		Desks::setQueues( $this->desk, array( $this->front ) );
		$refused = Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_NONE ) );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_desk_no_service', $refused->get_error_code(), 'Refunds is served, but not from a queue this desk calls from.' );
		self::assertSame( array(), Desks::modes( $this->desk ) );

		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_PRIORITY ) ), 'Priority only is still served.' );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->refunds => Desks::MODE_NONE ) ) );

		Desks::setQueues( $this->desk, array() );
		self::assertInstanceOf( WP_Error::class, Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_NONE, $this->refunds => Desks::MODE_NONE ) ), 'No queue ticked is every queue.' );

		$bare  = (int) Locations::insert( array( 'name' => 'Bare' ) );
		$empty = (int) Desks::insert( array( 'location_id' => $bare, 'label' => 'Lonely' ) );
		self::assertTrue( Desks::setModes( $empty, array() ), 'A location with no service yet asks nothing.' );
	}

	public function test_first_is_forgotten_with_the_service_it_no_longer_serves(): void {
		self::assertTrue( Desks::update( $this->desk, array( 'service_id' => $this->records ) ) );
		self::assertSame( $this->records, Desks::preferred( Desks::find( $this->desk ) ) );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_PRIORITY ) ) );
		self::assertSame( $this->records, Desks::preferred( Desks::find( $this->desk ) ), 'Priority only can still be first.' );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE ) ) );
		self::assertSame( $this->records, Desks::preferred( Desks::find( $this->desk ) ), 'Another service set aside leaves First alone.' );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_NONE ) ) );
		self::assertNull( Desks::preferred( Desks::find( $this->desk ) ) );
	}

	public function test_deleting_a_service_or_a_desk_takes_its_modes_along(): void {
		Desks::setQueues( $this->desk, array( $this->front ) );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_NONE ) ) );
		self::assertTrue( Desks::onlyService( $this->enrol ), 'Records is set aside, so Enrolment is all it serves.' );
		self::assertFalse( Desks::onlyService( $this->records ), 'A service it does not serve is not its only one.' );
		self::assertFalse( Desks::onlyService( $this->refunds ), 'A queue it does not call from is not its business.' );
		self::assertFalse( Desks::onlyService( 999999 ) );
		$refused = Services::delete( $this->enrol );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_in_use', $refused->get_error_code() );

		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_PRIORITY ) ) );
		self::assertFalse( Desks::onlyService( $this->enrol ) );
		self::assertTrue( Desks::update( $this->desk, array( 'service_id' => $this->records ) ) );
		self::assertTrue( Services::delete( $this->records ) );
		self::assertSame( array(), Desks::modes( $this->desk ) );
		self::assertNull( Desks::find( $this->desk )['service_id'] );

		$alone = $this->openDesk( 'Desk 2' );
		self::assertTrue( Desks::setModes( $alone, array( $this->refunds => Desks::MODE_PRIORITY ) ) );
		self::assertTrue( Desks::delete( $alone ) );
		global $wpdb;
		self::assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE desk_id = %d', Schema::table( Schema::DESK_SERVICES ), $alone ) ) );
	}

	public function test_only_a_service_the_desk_serves_from_its_queues_can_be_its_only_one(): void {
		// Modes set while the desk called from every queue, then its queues
		// narrowed to Front: it serves nothing there until a manager looks.
		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_NONE ) ) );
		self::assertTrue( Desks::setQueues( $this->desk, array( $this->front ) ) );
		self::assertFalse( Desks::onlyService( $this->refunds ), 'Refunds is not in a queue it calls from.' );
		self::assertFalse( Desks::onlyService( $this->records ), 'Records is not served.' );
	}

	public function test_a_service_that_is_its_desks_only_one_by_itself_still_goes(): void {
		$solo     = (int) Locations::insert( array( 'name' => 'Solo' ) );
		$queue    = (int) Queues::insert( array( 'location_id' => $solo, 'name' => 'Main' ) );
		$only     = (int) Services::insert( array( 'location_id' => $solo, 'queue_id' => $queue, 'name' => 'Only' ) );
		$solodesk = (int) Desks::insert( array( 'location_id' => $solo, 'label' => 'Desk' ) );
		self::assertFalse( Desks::onlyService( $only ), 'With no other service, the desk is left as it began.' );
		self::assertTrue( Services::delete( $only ) );
		self::assertNotNull( Desks::find( $solodesk ) );
	}

	public function test_the_engine_calls_only_what_the_desk_serves(): void {
		$other = $this->openDesk( 'Desk 2' );
		$a     = $this->issue( $this->enrol );
		$r     = $this->issue( $this->records );
		$rp    = $this->issue( $this->records, TicketService::TYPE_PRIORITY );
		$f     = $this->issue( $this->refunds );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE, $this->records => Desks::MODE_PRIORITY ) ) );

		$day = LocationDay::day( $this->location, time() );
		self::assertSame( array( 'total' => 2, 'priority' => 1 ), array_slice( Tickets::waitingFor( array( $this->front, $this->finance ), $day, array( 'modes' => Desks::modes( $this->desk ) ) ), 0, 2 ), 'The console counts what the desk may call.' );
		self::assertSame( array( $rp['code'], $f['code'] ), $this->callAll( $this->desk ) );
		self::assertSame( array( $a['code'], $r['code'] ), $this->callAll( $other ), 'Another desk calls the rest.' );
	}

	public function test_the_absent_list_and_a_return_follow_the_modes(): void {
		$a = $this->issue( $this->enrol );
		$r = $this->issue( $this->records );
		foreach ( array( $a, $r ) as $ticket ) {
			$called = TicketService::callNext( $this->desk, $this->operator );
			self::assertIsArray( $called );
			self::assertIsArray( TicketService::absent( (int) $called['id'], $this->desk ) );
		}
		self::assertTrue( Desks::setModes( $this->desk, array( $this->enrol => Desks::MODE_NONE ) ) );
		$day    = LocationDay::day( $this->location, time() );
		$filter = array( 'modes' => Desks::modes( $this->desk ) );
		self::assertSame( array( 'total' => 1, 'absent' => 1 ), AbsentTickets::absentCounts( array( $this->front ), $day, $filter ) );
		self::assertSame( array( $r['code'] ), array_column( AbsentTickets::absentList( array( $this->front ), $day, $filter, 10 ), 'code' ) );

		$refused = TicketService::returnToQueue( (int) $a['id'], $this->desk, $this->operator );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_return_desk', $refused->get_error_code() );
		self::assertIsArray( TicketService::returnToQueue( (int) $r['id'], $this->desk, $this->operator ) );
	}

	public function test_the_estimate_counts_the_desks_that_serve_the_ticket(): void {
		$other = $this->openDesk( 'Desk 2' );
		self::assertSame( 2, Estimate::desks( Services::find( $this->records ), TicketService::TYPE_GENERAL, time() ) );
		self::assertTrue( Desks::setModes( $other, array( $this->records => Desks::MODE_PRIORITY ) ) );
		self::assertSame( 1, Estimate::desks( Services::find( $this->records ), TicketService::TYPE_GENERAL, time() ) );
		self::assertSame( 2, Estimate::desks( Services::find( $this->records ), TicketService::TYPE_PRIORITY, time() ) );
		self::assertTrue( Desks::setModes( $other, array( $this->records => Desks::MODE_NONE ) ) );
		self::assertSame( 1, Estimate::desks( Services::find( $this->records ), TicketService::TYPE_PRIORITY, time() ) );
	}

	public function test_first_never_passes_a_priority_ticket(): void {
		self::assertTrue( Desks::update( $this->desk, array( 'service_id' => $this->records ) ) );
		$this->issue( $this->records );
		$p = $this->issue( $this->enrol, TicketService::TYPE_PRIORITY );
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		self::assertSame( $p['code'], $called['code'], 'Priority first stays absolute.' );
	}

	public function test_the_desks_tab_draws_each_desk_with_its_services(): void {
		Desks::setQueues( $this->desk, array( $this->front ) );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->records => Desks::MODE_NONE ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'data-wc-desk-block="1"', $html, 'The default order has the Desk\'s service block.' );
		self::assertMatchesRegularExpression( '/<article class="wc-desk-card" data-wc-removable data-wc-desk data-wc-order-item="' . $this->desk . '">/', $html );
		self::assertMatchesRegularExpression( '/<tbody data-wc-desk-queue="' . $this->finance . '" hidden>/', $html, 'A queue the desk does not call from is folded away.' );
		self::assertMatchesRegularExpression( '/<tbody data-wc-desk-queue="' . $this->front . '">/', $html );
		self::assertMatchesRegularExpression( '/name="desks\[' . $this->desk . '\]\[first\]" value="' . $this->records . '"[^>]*disabled/', $html, 'A service not served cannot be First.' );
		self::assertDoesNotMatchRegularExpression( '/name="desks\[' . $this->desk . '\]\[first\]" value="' . $this->enrol . '"[^>]*disabled/', $html );
		self::assertMatchesRegularExpression( '/name="desks\[' . $this->desk . '\]\[first\]" value="0"[^>]*checked/', $html );
		self::assertMatchesRegularExpression( '/data-wc-desk-block-warning hidden>/', $html );

		$own = CallOrder::defaults();
		foreach ( $own['blocks'] as $i => $block ) {
			if ( CallOrder::DESK_SERVICE === $block['id'] ) {
				$own['blocks'][ $i ]['enabled'] = false;
			}
		}
		CallOrder::saveOwn( $this->location, $own );
		self::assertStringContainsString( 'data-wc-desk-block="0"', $this->render() );
		self::assertMatchesRegularExpression( '/data-wc-desk-block-warning hidden>/', $this->render(), 'No First, no warning.' );
		self::assertTrue( Desks::update( $this->desk, array( 'service_id' => $this->enrol ) ) );
		$html = $this->render();
		self::assertMatchesRegularExpression( '/data-wc-desk-block-warning>/', $html );
		self::assertStringContainsString( 'has no Desk&#039;s service block', $html );
	}
}
