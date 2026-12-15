<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\CallOrder;
use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Follow\View;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Push\Reinforcement;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Closing a location's day from the console (#349): who may, the Undo
 * window, and what becomes of the tickets still waiting.
 *
 * @covers \WaitCast\Queue\DayClose
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Model\LocationDay
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Model\Sequences
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Rest\ConsoleController
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Push\Reinforcement
 * @covers \WaitCast\Reports\Consolidation
 */
final class DayCloseTest extends WP_UnitTestCase {

	use HearsTicketEvents;

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const MONDAY  = '2026-12-07';
	private const TUESDAY = '2026-12-08';

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $other;
	private int $operator;
	private int $colleague;
	private int $manager;

	/**
	 * The moment of the next step.
	 */
	private int $clock = self::NOW;

	/**
	 * What `site_pwa_push` was asked to send.
	 *
	 * @var list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		$this->clock     = self::NOW;
		$this->location  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue     = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk      = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->other     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator  = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->colleague = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->manager   = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$this->sent      = array();
		add_action(
			'site_pwa_push',
			function ( $users, $message, $kind ): void {
				$this->sent[] = array(
					'users'   => $users,
					'message' => $message,
					'kind'    => $kind,
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_push' );
		wp_unschedule_hook( DayClose::HOOK );
		parent::tear_down();
	}

	/**
	 * The next moment.
	 */
	private function tick(): int {
		$this->clock += 10;
		return $this->clock;
	}

	/**
	 * Let operators close the day, with a desk rule.
	 *
	 * @param string $rule `last` or `any`.
	 * @param string $mode The default for the waiting tickets.
	 */
	private function allow( string $rule = Locations::CLOSE_LAST, string $mode = Locations::LEFTOVER_DISCARD ): void {
		self::assertTrue(
			Locations::update(
				$this->location,
				array(
					'close_by_operators' => true,
					'close_desk_rule'    => $rule,
				)
			)
		);
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::NORMAL === $block['id'] ) {
				$order['blocks'][ $i ]['leftover'] = $mode;
			}
		}
		CallOrder::saveOwn( $this->location, $order );
	}

	/**
	 * Sit a user at a desk.
	 *
	 * @param int $user The user.
	 * @param int $desk The desk.
	 * @param int $at   The moment.
	 */
	private function sit( int $user, int $desk, int $at = 0 ): void {
		$chosen = Shift::choose( $user, $desk, $at ? $at : $this->clock );
		self::assertIsArray( $chosen, $chosen instanceof WP_Error ? $chosen->get_error_code() : '' );
	}

	/**
	 * Issue tickets in order.
	 *
	 * @param array<string, mixed> $extra Extra fields.
	 * @param string               ...$names The names.
	 * @return list<array{ticket: array<string, mixed>, token: string}>
	 */
	private function issue( array $extra, string ...$names ): array {
		$issued = array();
		foreach ( $names as $name ) {
			$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, $extra, $this->tick() );
			self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_code() : '' );
			$issued[] = $result;
		}
		return $issued;
	}

	/**
	 * Issue one ticket of a type.
	 *
	 * @param string $type `general` or `priority`.
	 * @param string $name The name.
	 * @return string Its code.
	 */
	private function issueAs( string $type, string $name ): string {
		$result = TicketService::issue( $this->service, $type, $name, TicketService::SOURCE_ISSUER, array(), $this->tick() );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_code() : '' );
		return (string) $result['ticket']['code'];
	}

	/**
	 * Call and finish tickets at the desk, in turn.
	 *
	 * @param int $count How many.
	 * @return list<string> Their codes, in the order they were called.
	 */
	private function callAll( int $count ): array {
		$codes = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$called = TicketService::callNext( $this->desk, $this->operator, $this->tick() );
			self::assertIsArray( $called, $called instanceof WP_Error ? $called->get_error_code() : 'Nothing to call.' );
			$codes[] = (string) $called['code'];
			self::assertIsArray( TicketService::finish( (int) $called['id'], $this->desk, $this->tick() ) );
		}
		return $codes;
	}

	/**
	 * A ticket as stored now.
	 *
	 * @param array{ticket: array<string, mixed>, token: string} $issued An issued ticket.
	 * @return array<string, mixed>
	 */
	private function now( array $issued ): array {
		$ticket = Tickets::find( (int) $issued['ticket']['id'] );
		self::assertIsArray( $ticket );
		return $ticket;
	}

	/**
	 * The code of a refusal.
	 *
	 * @param mixed $result A result.
	 */
	private function code( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return $result->get_error_code();
	}

	/**
	 * Monday to Friday, 08:00 to 17:00, last ticket at 16:30.
	 */
	private function weekdays(): void {
		for ( $day = 1; $day <= 5; $day++ ) {
			OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $day, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		}
	}

	/**
	 * Close, then let the window pass and settle.
	 *
	 * @param int    $user Who closes.
	 * @param string $mode The mode.
	 */
	private function closeAndSettle( int $user, string $mode ): void {
		$at = $this->tick();
		self::assertTrue( DayClose::close( $user, $mode, $at ) );
		$this->clock = $at + DayClose::UNDO_SECONDS;
		DayClose::settleDue( $this->clock );
	}

	public function test_an_operator_needs_the_location_to_allow_it_and_a_manager_always_may(): void {
		$this->sit( $this->operator, $this->desk );
		self::assertSame( 'waitcast_close_off', $this->code( DayClose::close( $this->operator, '', $this->tick() ) ) );
		self::assertSame( 'waitcast_close_no_desk', $this->code( DayClose::close( $this->colleague, '', $this->tick() ) ) );

		// Another desk open does not hold a manager back.
		$this->sit( $this->manager, $this->other );
		self::assertSame( 'waitcast_close_mode', $this->code( DayClose::close( $this->manager, 'later', $this->tick() ) ) );
		self::assertTrue( DayClose::close( $this->manager, '', $this->tick() ) );
		self::assertSame( Locations::LEFTOVER_DISCARD, DayClose::pending( $this->location )['mode'] ?? null, 'The location\'s default.' );
		self::assertSame( 'waitcast_close_done', $this->code( DayClose::close( $this->manager, '', $this->tick() ) ) );
		self::assertNotFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ), 'The backup event is scheduled.' );
	}

	public function test_close_the_day_is_offered_to_managers_always_and_to_operators_where_allowed(): void {
		$desk  = (array) Desks::find( $this->desk );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$operator = DayClose::view( $this->operator, $desk, $this->tick() );
		self::assertFalse( $operator['offered'], 'An operator has no Close the day where the location does not allow it (#355).' );
		self::assertFalse( $operator['allowed'] );
		self::assertTrue( DayClose::view( $this->manager, $desk, $this->tick() )['offered'] );
		self::assertTrue( DayClose::view( $admin, $desk, $this->tick() )['offered'], 'An administrator manages locations.' );

		$this->allow();
		self::assertTrue( DayClose::view( $this->operator, $desk, $this->tick() )['offered'] );

		// Not offered, an operator is still told the day was closed.
		self::assertTrue( Locations::update( $this->location, array( 'close_by_operators' => false ) ) );
		$this->sit( $this->manager, $this->desk );
		self::assertTrue( DayClose::close( $this->manager, '', $this->tick() ) );
		$after = DayClose::view( $this->operator, $desk, $this->tick() );
		self::assertFalse( $after['offered'] );
		self::assertNotNull( $after['pending'] );
	}

	public function test_the_desk_rule_decides_whether_other_open_desks_hold_an_operator_back(): void {
		$this->allow();
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->colleague, $this->other );
		self::assertSame( 'waitcast_close_desks_open', $this->code( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock ) ) );

		$this->allow( Locations::CLOSE_ANY );
		self::assertNull( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock ) );

		$this->allow();
		self::assertTrue( Shift::release( $this->colleague, $this->tick() ) );
		self::assertNull( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock ), 'The last open desk.' );
	}

	public function test_nobody_closes_while_a_ticket_is_being_served(): void {
		$this->allow( Locations::CLOSE_ANY );
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->manager, $this->other );
		$this->issue( array(), 'Ana Silva' );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, $this->tick() ) );

		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::close( $this->manager, '', $this->tick() ) ) );
		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::close( $this->operator, '', $this->tick() ) ) );
	}

	public function test_nothing_moves_in_the_undo_window_and_undo_restores_the_day(): void {
		$this->allow();
		$this->sit( $this->operator, $this->desk );
		$tickets = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$before  = array_map( array( $this, 'now' ), $tickets );
		$row     = Locations::find( $this->location );

		$at = $this->tick();
		self::assertTrue( DayClose::close( $this->operator, Locations::LEFTOVER_CARRY, $at ) );
		self::assertSame( 'waitcast_day_closed', $this->code( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $at + 1 ) ) );
		self::assertSame( 'waitcast_day_closed', $this->code( TicketService::callNext( $this->desk, $this->operator, $at + 1 ) ) );
		self::assertSame( 'waitcast_desk_closed', $this->code( Shift::choose( $this->colleague, $this->other, $at + 1 ) ) );
		self::assertSame( OpeningHours::PHASE_CLOSED, Board::hours( $this->location, $at + 1 )['phase'] );

		DayClose::settleDue( $at + DayClose::UNDO_SECONDS - 1 );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ), 'Nothing moves before the window ends.' );

		self::assertSame( 'waitcast_close_not_yours', $this->code( $this->undoAs( $this->colleague, $at + 2 ) ) );
		self::assertTrue( DayClose::undo( $this->operator, $at + 5 ) );
		self::assertFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ), 'The backup event goes with the close.' );
		self::assertSame( $row, Locations::find( $this->location ), 'The location is as it was.' );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ) );
		self::assertSame( 'waitcast_close_none', $this->code( DayClose::undo( $this->operator, $at + 6 ) ) );

		DayClose::settleDue( $at + 60 );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ), 'An undone close never settles.' );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, $at + 61 ) );
	}

	/**
	 * Undo as a user sitting at the other desk.
	 *
	 * @param int $user The user.
	 * @param int $at   The moment.
	 * @return true|WP_Error
	 */
	private function undoAs( int $user, int $at ): true|WP_Error {
		if ( null === Shift::desk( $user, $at ) ) {
			self::assertTrue( Desks::update( $this->other, array( 'is_open' => true, 'opened_by' => $user, 'opened_at' => $at ) ) );
			update_user_meta(
				$user,
				Shift::META,
				array(
					'desk' => $this->other,
					'day'  => self::MONDAY,
				)
			);
		}
		return DayClose::undo( $user, $at );
	}

	public function test_a_manager_may_undo_and_nobody_after_the_window(): void {
		$this->allow( Locations::CLOSE_ANY );
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->manager, $this->other );
		$at = $this->tick();
		self::assertTrue( DayClose::close( $this->operator, '', $at ) );
		self::assertTrue( DayClose::undo( $this->manager, $at + 3 ) );

		self::assertTrue( DayClose::close( $this->operator, '', $at + 4 ) );
		self::assertSame( 'waitcast_close_late', $this->code( DayClose::undo( $this->operator, $at + 4 + DayClose::UNDO_SECONDS ) ) );
	}

	public function test_discard_marks_the_waiting_tickets_unattended_once_the_window_ends(): void {
		$this->sit( $this->manager, $this->desk );
		$tickets = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$this->listen();
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_DISCARD );
		self::assertSame( array( 'A001 unattended issued', 'A002 unattended issued' ), $this->heardLines() );

		foreach ( $tickets as $issued ) {
			self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $issued )['status'] );
			self::assertSame( self::MONDAY, $this->now( $issued )['day'] );
		}
		self::assertNull( DayClose::pending( $this->location ) );
		self::assertSame( self::MONDAY, Locations::find( $this->location )['closed_day'] ?? null, 'The day stays closed.' );
		self::assertSame( 'waitcast_day_closed', $this->code( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $this->tick() ) ) );

		// The next day opens again.
		$tuesday = self::NOW + DAY_IN_SECONDS;
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $tuesday ) );
	}

	public function test_carried_tickets_keep_code_token_and_queue_and_go_ahead_of_new_ones(): void {
		$this->sit( $this->manager, $this->desk );
		$account = self::factory()->user->create();
		$tickets = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$tickets = array_merge( $tickets, $this->issue( array( 'user_id' => $account ), 'Carla Dias' ) );
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );

		foreach ( $tickets as $index => $issued ) {
			$ticket = $this->now( $issued );
			self::assertSame( self::TUESDAY, $ticket['day'] );
			self::assertSame( self::MONDAY, $ticket['carried_from'] );
			self::assertSame( TicketService::STATUS_ISSUED, $ticket['status'] );
			self::assertSame( $issued['ticket']['code'], $ticket['code'] );
			self::assertSame( $issued['ticket']['number'], $ticket['number'] );
			self::assertSame( $this->queue, $ticket['queue_id'] );
			self::assertSame( $issued['ticket']['token_hash'], $ticket['token_hash'], (string) $index );
		}

		// One notice, to the ticket tied to an account, however often it settles.
		DayClose::settleDue( $this->clock + 5 );
		$carried = array_values( array_filter( $this->sent, static fn( array $sent ): bool => Reinforcement::KIND_CARRIED === $sent['kind'] ) );
		self::assertCount( 1, $carried );
		self::assertSame( $account, $carried[0]['users'] );
		self::assertStringContainsString( 'A003', (string) $carried[0]['message']['title'] );
		self::assertSame( Reinforcement::CARRIED_TTL, $carried[0]['message']['ttl'] );

		// Still Monday: the follow page says the ticket was carried, and who is ahead then.
		$view = View::ticket( $tickets[1]['token'], $this->clock + 10 );
		self::assertIsArray( $view );
		$of = View::of( $view, $this->clock + 10 );
		self::assertTrue( $of['carried'] );
		self::assertNotSame( '', $of['day'] );
		self::assertSame( 1, $of['ahead'] );
		self::assertNull( $of['minutes'] );

		// Tuesday: the numbering goes on after them, and they are called first.
		$tuesday     = self::NOW + DAY_IN_SECONDS;
		$this->clock = $tuesday;
		$new         = $this->issue( array(), 'Davi Souza' );
		self::assertSame( 4, $new[0]['ticket']['number'] );
		self::assertSame( 'A004', $new[0]['ticket']['code'] );
		$this->sit( $this->operator, $this->desk, $this->tick() );
		$codes = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$called = TicketService::callNext( $this->desk, $this->operator, $this->tick() );
			self::assertIsArray( $called );
			$codes[] = $called['code'];
			self::assertIsArray( TicketService::finish( (int) $called['id'], $this->desk, $this->tick() ) );
		}
		self::assertSame( array( 'A001', 'A002', 'A003', 'A004' ), $codes );

		$of = View::of( $this->now( $tickets[0] ), $this->clock );
		self::assertTrue( $of['carried'] );
		self::assertSame( '', $of['day'], 'On its day, the page follows it as any other.' );
	}

	public function test_carried_tickets_lead_their_type_and_never_pass_a_priority_one(): void {
		$this->sit( $this->manager, $this->desk );
		$carried_general  = $this->issueAs( TicketService::TYPE_GENERAL, 'Ana Silva' );
		$carried_priority = $this->issueAs( TicketService::TYPE_PRIORITY, 'Bia Lima' );
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );

		$this->clock    = self::NOW + DAY_IN_SECONDS;
		$today_general  = $this->issueAs( TicketService::TYPE_GENERAL, 'Caio Reis' );
		$today_priority = $this->issueAs( TicketService::TYPE_PRIORITY, 'Dora Melo' );
		$this->sit( $this->operator, $this->desk, $this->tick() );

		self::assertSame(
			array( $carried_priority, $today_priority, $carried_general, $today_general ),
			$this->callAll( 4 ),
			'Priority first, the carried one ahead of the day\'s own in each type (#361).'
		);
	}

	public function test_the_ratio_order_counts_carried_general_tickets_as_general(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 1 );
		$this->sit( $this->manager, $this->desk );
		$carried_general = $this->issueAs( TicketService::TYPE_GENERAL, 'Ana Silva' );
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );

		$this->clock    = self::NOW + DAY_IN_SECONDS;
		$today_priority = $this->issueAs( TicketService::TYPE_PRIORITY, 'Bia Lima' );
		$second         = $this->issueAs( TicketService::TYPE_PRIORITY, 'Caio Reis' );
		$this->sit( $this->operator, $this->desk, $this->tick() );

		self::assertSame( array( $carried_general, $today_priority, $second ), $this->callAll( 3 ), 'One general, then the priority ones: the carried general counts in the ratio.' );
	}

	public function test_a_ticket_is_carried_once_and_a_booking_never(): void {
		$this->sit( $this->manager, $this->desk );
		$plain   = $this->issue( array(), 'Ana Silva' )[0];
		$booking = $this->issue( array( 'source_ref' => 'calendar:12' ), 'Bruno Costa' )[0];
		$this->listen();
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );
		self::assertSame( array( 'A001 carry issued', 'A002 unattended issued' ), $this->heardLines(), 'The carried one and the one left unattended are told, once each (#487).' );
		self::assertSame( self::TUESDAY, $this->heard[0]['ticket']['day'] );

		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $booking )['status'] );
		self::assertSame( self::MONDAY, $this->now( $booking )['day'] );
		self::assertSame( self::TUESDAY, $this->now( $plain )['day'] );

		$this->clock = self::NOW + DAY_IN_SECONDS;
		$this->sit( $this->manager, $this->desk, $this->tick() );
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $plain )['status'] );
		self::assertSame( self::TUESDAY, $this->now( $plain )['day'] );
	}

	public function test_the_next_open_day_skips_the_weekend_holidays_and_closed_days(): void {
		// No hours at all: the next calendar day that is not closed.
		self::assertSame( self::TUESDAY, DayClose::nextDay( $this->location, self::MONDAY, self::NOW ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => self::TUESDAY, 'label' => 'Inventory' ) );
		self::assertSame( '2026-12-09', DayClose::nextDay( $this->location, self::MONDAY, self::NOW ) );

		$this->weekdays();
		Holidays::add( '2026-12-14', Holidays::KIND_HOLIDAY, 'Local holiday' );
		$friday = self::NOW + 4 * DAY_IN_SECONDS;
		self::assertSame( '2026-12-15', DayClose::nextDay( $this->location, '2026-12-11', $friday ) );

		// Carried from Friday: Tuesday, waiting from its opening.
		$this->clock = $friday;
		$this->sit( $this->manager, $this->desk );
		$ticket = $this->issue( array(), 'Ana Silva' )[0];
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );
		$moved = $this->now( $ticket );
		self::assertSame( '2026-12-15', $moved['day'] );
		self::assertSame( strtotime( '2026-12-15 08:00:00 UTC' ), $moved['carried_at'] );
	}

	public function test_with_no_open_day_ahead_the_tickets_are_discarded(): void {
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		for ( $week = 1; $week <= 9; $week++ ) {
			Closures::insert( array( 'location_id' => $this->location, 'day' => gmdate( 'Y-m-d', self::NOW + $week * WEEK_IN_SECONDS ), 'label' => 'Closed' ) );
		}
		self::assertNull( DayClose::nextDay( $this->location, self::MONDAY, self::NOW ) );
		$this->sit( $this->manager, $this->desk );
		$ticket = $this->issue( array(), 'Ana Silva' )[0];
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $ticket )['status'] );
	}

	public function test_the_daily_job_applies_the_default_to_a_day_nobody_closed(): void {
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		$carried = $this->issue( array(), 'Ana Silva' )[0];

		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue     = (int) Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Main' ) );
		$service   = (int) Services::insert( array( 'location_id' => $elsewhere, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$left      = TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Bruno Costa', TicketService::SOURCE_ISSUER, array(), $this->tick() );
		self::assertIsArray( $left );

		$result = DailyJob::run( strtotime( '2026-12-08 00:15:00 UTC' ) );
		self::assertSame( 1, $result['carried'] );
		self::assertSame( self::TUESDAY, $this->now( $carried )['day'] );
		self::assertSame( TicketService::STATUS_ISSUED, $this->now( $carried )['status'] );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $left )['status'] );
	}

	public function test_a_carried_ticket_whose_number_the_day_gave_away_takes_the_next_with_its_code(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		$carried = $this->issue( array(), 'Ana Silva' )[0];

		// Tuesday opened before the job that carries Monday's leftover ran.
		$tuesday = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Bruno Costa', TicketService::SOURCE_ISSUER, array(), strtotime( '2026-12-08 09:00:00 UTC' ) );
		self::assertIsArray( $tuesday );
		self::assertSame( (int) $this->now( $carried )['number'], (int) $tuesday['ticket']['number'], 'Both days start at the same number.' );

		DailyJob::run( strtotime( '2026-12-08 09:05:00 UTC' ) );
		$moved = $this->now( $carried );
		self::assertSame( self::TUESDAY, $moved['day'] );
		self::assertNotSame( (int) $tuesday['ticket']['number'], (int) $moved['number'] );
		self::assertNotSame( $tuesday['ticket']['code'], $moved['code'], 'No two tickets of a day share a code.' );
		self::assertStringEndsWith( sprintf( '%03d', (int) $moved['number'] ), $moved['code'] );
	}

	public function test_the_daily_job_keeps_the_mode_chosen_when_the_day_was_closed(): void {
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		$this->sit( $this->manager, $this->desk );
		$ticket = $this->issue( array(), 'Ana Silva' )[0];
		self::assertTrue( DayClose::close( $this->manager, Locations::LEFTOVER_DISCARD, $this->tick() ) );

		// The window passed with nobody asking; the job settles it first.
		DailyJob::run( strtotime( '2026-12-08 00:15:00 UTC' ) );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $ticket )['status'] );
		self::assertSame( self::MONDAY, $this->now( $ticket )['day'] );
	}

	public function test_reports_count_a_carried_ticket_on_its_day_from_the_opening(): void {
		global $wpdb;
		$this->weekdays();
		$this->sit( $this->manager, $this->desk );
		$ticket = $this->issue( array(), 'Ana Silva' )[0];
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );

		$opens = strtotime( '2026-12-08 08:00:00 UTC' );
		$this->sit( $this->operator, $this->other, $opens );
		$called = TicketService::callNext( $this->other, $this->operator, $opens + 600 );
		self::assertIsArray( $called );
		self::assertSame( $ticket['ticket']['id'], $called['id'] );
		self::assertIsArray( TicketService::finish( (int) $called['id'], $this->other, $opens + 900 ) );

		DailyJob::run( strtotime( '2026-12-09 00:15:00 UTC' ) );
		$daily = $wpdb->get_row( $wpdb->prepare( 'SELECT issued, carried, wait_seconds, wait_count FROM %i WHERE day = %s AND location_id = %d', Schema::table( Schema::DAILY_STATS ), self::TUESDAY, $this->location ), ARRAY_A );
		self::assertSame(
			array(
				'issued'       => '1',
				'carried'      => '1',
				'wait_seconds' => '600',
				'wait_count'   => '1',
			),
			$daily
		);
		self::assertNull( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE day = %s AND location_id = %d', Schema::table( Schema::DAILY_STATS ), self::MONDAY, $this->location ) ) );
		$hourly = $wpdb->get_row( $wpdb->prepare( 'SELECT hour, carried, wait_seconds FROM %i WHERE day = %s AND location_id = %d', Schema::table( Schema::HOURLY_STATS ), self::TUESDAY, $this->location ), ARRAY_A );
		self::assertSame(
			array(
				'hour'         => '8',
				'carried'      => '1',
				'wait_seconds' => '600',
			),
			$hourly
		);
	}

	public function test_the_console_closes_and_undoes_through_its_routes(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		wp_set_current_user( $this->operator );
		$this->sit( $this->operator, $this->desk, time() );
		TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Silva', TicketService::SOURCE_ISSUER, array(), time() );

		$state = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/console' ) )->get_data();
		self::assertTrue( $state['close']['allowed'] );
		self::assertNull( $state['close']['refusal'] );
		self::assertSame( 1, $state['close']['waiting'] );
		self::assertSame( 0, $state['close']['open_desks'] );
		self::assertSame( Locations::LEFTOVER_CARRY, $state['close']['default_mode'] );
		self::assertNull( $state['close']['pending'] );
		self::assertFalse( $state['close']['closed'] );

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/close' );
		$request->set_param( 'mode', Locations::LEFTOVER_DISCARD );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		$close = $response->get_data()['close'];
		self::assertSame( Locations::LEFTOVER_DISCARD, $close['pending']['mode'] );
		self::assertTrue( $close['pending']['by_me'] );
		self::assertTrue( $close['pending']['can_undo'] );
		self::assertGreaterThan( 0, $close['pending']['seconds_left'] );
		self::assertSame( 'waitcast_close_done', $close['refusal'] );

		$again = rest_get_server()->dispatch( $request );
		self::assertSame( 409, $again->get_status() );

		$undo = rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/close/undo' ) );
		self::assertSame( 200, $undo->get_status() );
		self::assertNull( $undo->get_data()['close']['pending'] );
		self::assertTrue( $undo->get_data()['close']['allowed'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}
}
