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
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Tests\Support\RefusalStatus;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Closing a location's day, or one queue's (#349, #579): who may, the Undo
 * window, and what becomes of the tickets still waiting.
 *
 * @covers \WaitCast\Queue\DayClose
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Model\LocationDay
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Model\Sequences
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Rest\ConsoleController
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Reports\Consolidation
 */
final class DayCloseTest extends WP_UnitTestCase {

	use SiteClockAtNoon;
	use HearsTicketEvents;

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	/**
	 * Monday 17:10, after the 17:00 closing of weekdays().
	 */
	private const EVENING = self::NOW + 7 * HOUR_IN_SECONDS + 10 * MINUTE_IN_SECONDS;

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
		return RefusalStatus::code( $result );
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
	 * Per sector, open on weekdays, carrying what is left, with a second
	 * sector, Finance (FIN), beside the main queue.
	 *
	 * @return int Finance's service.
	 */
	private function bySector(): int {
		$this->weekdays();
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Financeiro' ) );
		return (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $finance, 'name' => 'Payment' ) );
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

	public function test_an_operator_closes_a_queue_after_its_closing_time_where_allowed_and_a_manager_any_day(): void {
		$this->weekdays();
		$this->sit( $this->operator, $this->desk );
		self::assertSame( 'waitcast_close_manager', $this->code( DayClose::close( $this->operator, '', $this->tick() ) ), 'An operator never closes the location\'s day (#579).' );
		self::assertSame( 'waitcast_close_off', $this->code( DayClose::close( $this->operator, '', $this->tick(), $this->queue ) ) );
		self::assertSame( 'waitcast_close_no_desk', $this->code( DayClose::close( $this->colleague, '', $this->tick(), $this->queue ) ) );

		$this->allow( Locations::CLOSE_ANY );
		$early = DayClose::close( $this->operator, '', $this->tick(), $this->queue );
		self::assertSame( 'waitcast_close_early', $this->code( $early ) );
		self::assertStringContainsString( '5:00', $early->get_error_message(), 'It says when the queue closes, in the site\'s time format.' );

		$elsewhere = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		self::assertTrue( Desks::setQueues( $this->desk, array( $this->queue ) ) );
		$this->clock = self::EVENING;
		self::assertSame( 'waitcast_close_not_served', $this->code( DayClose::close( $this->operator, '', $this->tick(), $elsewhere ) ) );
		self::assertSame( 'waitcast_close_unknown', $this->code( DayClose::close( $this->operator, '', $this->tick(), 999999 ) ) );
		self::assertTrue( DayClose::close( $this->operator, '', $this->tick(), $this->queue ) );
		self::assertSame( Locations::LEFTOVER_DISCARD, DayClose::pending( $this->location, $this->queue )['mode'] ?? null );
		self::assertNull( DayClose::pending( $this->location ), 'The location\'s own day goes on.' );
		self::assertNotFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ), 'The backup event is scheduled.' );
		self::assertSame( 'waitcast_close_done', $this->code( DayClose::close( $this->operator, '', $this->tick(), $this->queue ) ) );
	}

	public function test_a_manager_closes_the_location_or_any_queue_at_any_time(): void {
		$this->weekdays();
		$this->sit( $this->operator, $this->desk );
		// Another desk open, before the closing time: neither holds a manager back.
		$this->sit( $this->manager, $this->other );
		$at = $this->tick();
		self::assertSame( 'waitcast_close_mode', $this->code( DayClose::close( $this->manager, 'later', $at ) ) );
		self::assertTrue( DayClose::close( $this->manager, '', $at, $this->queue ) );
		self::assertTrue( DayClose::close( $this->manager, '', $at + 1 ) );
		self::assertSame( Locations::LEFTOVER_DISCARD, DayClose::pending( $this->location )['mode'] ?? null, 'The location\'s default.' );
		self::assertSame( 'waitcast_close_done', $this->code( DayClose::close( $this->manager, '', $at + 2 ) ) );

		// Undoing one leaves the other, and the backup event while any is pending.
		self::assertTrue( DayClose::undo( $this->manager, $at + 3 ) );
		self::assertNotFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ) );
		self::assertTrue( DayClose::undo( $this->manager, $at + 4, $this->queue ) );
		self::assertFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ) );
	}

	public function test_a_closed_day_or_queue_refuses_another_close_before_anything_else(): void {
		$this->weekdays();
		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, $this->queue, '', $at ) );
		self::assertSame( 'waitcast_close_done', $this->code( DayClose::refusalAt( $this->manager, $this->location, $this->queue, $at + 1 ) ), 'A queue closed today is closed.' );

		$this->clock = $at;
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, 0, '', $this->tick() ) );
		$this->clock += DayClose::UNDO_SECONDS;
		DayClose::settleDue( $this->clock );
		self::assertSame( 'waitcast_close_done', $this->code( DayClose::refusalAt( $this->manager, $this->location, 0, $this->tick() ) ), 'A location closed today is closed.' );
	}

	public function test_an_operator_closes_from_the_closing_time_itself(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_ANY );
		$this->sit( $this->operator, $this->desk );
		$desk   = (array) Desks::find( $this->desk );
		$closes = self::NOW + 7 * HOUR_IN_SECONDS;

		self::assertSame( 'waitcast_close_early', $this->code( DayClose::refusal( $this->operator, $desk, $closes - 1, $this->queue ) ) );
		self::assertNull( DayClose::refusal( $this->operator, $desk, $closes, $this->queue ), 'At 17:00 the queue has closed.' );
	}

	public function test_the_backup_event_comes_right_after_the_undo_window(): void {
		$this->weekdays();
		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, 0, '', $at ) );
		self::assertSame( $at + DayClose::UNDO_SECONDS + 1, wp_next_scheduled( DayClose::HOOK, array( $this->location ) ) );
	}

	public function test_a_pending_close_is_read_only_for_a_queue_of_the_location(): void {
		$this->weekdays();
		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, $this->queue, '', $at ) );
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );

		self::assertNotNull( DayClose::pending( $this->location, $this->queue ) );
		self::assertNull( DayClose::pending( $annex, $this->queue ), 'Asked from another location, the queue is not there.' );
		self::assertNull( DayClose::pending( $this->location, 999999 ) );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS, 999999 );
		self::assertNotNull( DayClose::pending( $this->location, $this->queue ), 'Settling a location that does not exist settles nothing.' );
	}

	public function test_another_location_s_queues_desks_and_closes_stay_out_of_this_one_s(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_LAST );
		$annex       = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$annex_queue = (int) Queues::insert( array( 'location_id' => $annex, 'name' => 'Annex queue' ) );
		$annex_desk  = (int) Desks::insert( array( 'location_id' => $annex, 'label' => 'Annex desk' ) );
		$this->sit( $this->colleague, $annex_desk, self::EVENING );
		self::assertTrue( Queues::beginClose( $annex_queue, self::MONDAY, Locations::LEFTOVER_DISCARD, $this->colleague, self::EVENING ) );

		$this->clock = self::EVENING;
		$this->sit( $this->operator, $this->desk );
		$desk = (array) Desks::find( $this->desk );
		self::assertNull( DayClose::refusal( $this->operator, $desk, $this->tick(), $this->queue ), 'The open desk of another location does not count.' );

		$view = DayClose::view( $this->manager, $desk, $this->tick() );
		self::assertSame( array( $this->queue ), array_column( $view['queues'], 'queue' ), 'Only this location\'s queues are offered.' );
		self::assertSame( array(), $view['pending'], 'Nor another location\'s pending close.' );
		self::assertSame( 0, $view['location']['open_desks'] ?? null, 'Nor its open desk among the location\'s.' );

		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, $this->queue, '', $at ) );
		self::assertTrue( DayClose::undoAt( $this->manager, $this->location, $this->queue, $at + 1 ) );
		self::assertFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ), 'Nothing of this location is pending.' );

		DayClose::settleDue( $at + DayClose::UNDO_SECONDS + 1, $this->location );
		self::assertNotNull( DayClose::pending( $annex, $annex_queue ), 'Settling this location leaves the other one\'s close.' );
	}

	public function test_the_console_shows_a_pending_close_with_its_time_left_and_who_may_undo_it(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_ANY );
		$this->clock = self::EVENING;
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->colleague, $this->other );
		$at = $this->tick();
		self::assertTrue( DayClose::close( $this->operator, '', $at, $this->queue ) );
		$desk = (array) Desks::find( $this->desk );

		$mine = DayClose::view( $this->operator, $desk, $at + 5 )['pending'][0];
		self::assertSame( array( DayClose::UNDO_SECONDS - 5, true, true ), array( $mine['seconds_left'], $mine['by_me'], $mine['can_undo'] ) );
		$theirs = DayClose::view( $this->colleague, (array) Desks::find( $this->other ), $at + 5 )['pending'][0];
		self::assertSame( array( false, false ), array( $theirs['by_me'], $theirs['can_undo'] ), 'Another operator may not undo it.' );
		self::assertTrue( DayClose::view( $this->manager, $desk, $at + 5 )['pending'][0]['can_undo'], 'A manager may.' );
		$over = DayClose::view( $this->operator, $desk, $at + DayClose::UNDO_SECONDS )['pending'][0];
		self::assertSame( array( 0, false ), array( $over['seconds_left'], $over['can_undo'] ), 'The window is over.' );
	}

	public function test_the_location_reads_closed_once_its_close_settles(): void {
		$this->weekdays();
		$at   = $this->tick();
		$desk = (array) Desks::find( $this->desk );
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, 0, '', $at ) );
		self::assertFalse( DayClose::view( $this->manager, $desk, $at + 1 )['closed'], 'Pending, the day may still be undone.' );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertTrue( DayClose::view( $this->manager, $desk, $at + DayClose::UNDO_SECONDS + 1 )['closed'] );
	}

	public function test_an_offer_counts_what_waits_in_its_own_queue(): void {
		$this->weekdays();
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		$payment = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $finance, 'name' => 'Payment' ) );
		$this->issue( array(), 'Ana Silva', 'Bia Lima' );
		self::assertIsArray( TicketService::issue( $payment, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $this->tick() ) );

		$offers = array_column( DayClose::view( $this->manager, (array) Desks::find( $this->desk ), $this->tick() )['queues'], 'waiting', 'queue' );
		self::assertSame( array( $this->queue => 2, $finance => 1 ), $offers );
	}

	public function test_an_operator_is_offered_every_queue_of_the_desk_past_those_it_does_not_serve(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_ANY );
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		self::assertTrue( Desks::setQueues( $this->desk, array( $finance ) ) );

		$offers = DayClose::view( $this->operator, (array) Desks::find( $this->desk ), $this->tick() )['queues'];
		self::assertSame( array( $finance ), array_column( $offers, 'queue' ), 'Main comes first and is skipped, Finance is still offered.' );
	}

	public function test_a_queue_s_close_settles_its_tickets_past_another_queue_s(): void {
		$this->weekdays();
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		$payment = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $finance, 'name' => 'Payment' ) );
		$first   = TicketService::issue( $payment, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $this->tick() );
		self::assertIsArray( $first );
		$main = $this->issue( array(), 'Ana Silva' )[0];

		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, $this->queue, Locations::LEFTOVER_DISCARD, $at ) );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->now( $main )['status'], 'Main\'s ticket is settled.' );
		self::assertSame( TicketService::STATUS_ISSUED, $this->now( $first )['status'], 'Finance\'s, issued first, still waits.' );
	}

	public function test_a_close_starts_on_the_queue_s_own_rule_or_the_location_s(): void {
		$this->allow( Locations::CLOSE_ANY, Locations::LEFTOVER_DISCARD );
		self::assertTrue( Queues::update( $this->queue, array( 'leftover' => Locations::LEFTOVER_CARRY ) ) );
		self::assertSame( Locations::LEFTOVER_CARRY, DayClose::defaultMode( $this->location, $this->queue ) );
		self::assertSame( Locations::LEFTOVER_DISCARD, DayClose::defaultMode( $this->location ), 'Without a queue, the location\'s.' );
	}

	public function test_the_next_open_day_is_never_before_today_and_looks_sixty_days_ahead(): void {
		self::assertSame( self::MONDAY, DayClose::nextDay( $this->location, '2026-12-01', self::NOW ), 'A ticket of last week is carried to today at the earliest.' );

		for ( $i = 1; $i < DayClose::HORIZON_DAYS; $i++ ) {
			Closures::insert( array( 'location_id' => $this->location, 'day' => LocationDay::shift( self::MONDAY, $i ), 'label' => 'Closed' ) );
		}
		self::assertSame( LocationDay::shift( self::MONDAY, DayClose::HORIZON_DAYS ), DayClose::nextDay( $this->location, self::MONDAY, self::NOW ), 'The sixtieth day is still within reach.' );
	}

	public function test_a_forward_is_carried_only_for_a_ticket_still_waiting(): void {
		self::assertFalse( DayClose::carryForwarded( 999999, self::NOW ) );
		$called = $this->issue( array(), 'Ana Silva' )[0];
		$this->sit( $this->operator, $this->desk );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, $this->tick() ) );
		self::assertFalse( DayClose::carryForwarded( (int) $called['ticket']['id'], $this->tick() ), 'A ticket being served is not carried.' );
		self::assertSame( self::MONDAY, $this->now( $called )['day'] );
	}

	public function test_a_day_with_no_closing_time_offers_no_close(): void {
		$this->sit( $this->manager, $this->desk );
		self::assertSame( 'waitcast_close_endless', $this->code( DayClose::close( $this->manager, '', $this->tick() ) ) );
		self::assertSame( 'waitcast_close_endless', $this->code( DayClose::close( $this->manager, '', $this->tick(), $this->queue ) ) );
		$view = DayClose::view( $this->manager, (array) Desks::find( $this->desk ), $this->tick() );
		self::assertNull( $view['location'] );
		self::assertSame( array(), $view['queues'] );
	}

	public function test_the_console_offers_queues_to_operators_where_allowed_and_the_location_to_managers(): void {
		$this->weekdays();
		$desk  = (array) Desks::find( $this->desk );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$operator = DayClose::view( $this->operator, $desk, $this->tick() );
		self::assertNull( $operator['location'], 'Never the location\'s day for an operator.' );
		self::assertSame( array(), $operator['queues'], 'No queue where the location does not allow it (#355).' );
		$manager = DayClose::view( $this->manager, $desk, $this->tick() );
		self::assertNotNull( $manager['location'] );
		self::assertTrue( $manager['location']['allowed'] );
		self::assertSame( array( $this->queue ), array_column( $manager['queues'], 'queue' ) );
		self::assertNotNull( DayClose::view( $admin, $desk, $this->tick() )['location'], 'An administrator manages locations.' );

		$this->allow();
		$offer = DayClose::view( $this->operator, $desk, $this->tick() )['queues'];
		self::assertSame( array( $this->queue ), array_column( $offer, 'queue' ) );
		self::assertFalse( $offer[0]['allowed'] );
		self::assertSame( 'waitcast_close_early', $offer[0]['refusal'] );
		self::assertNotSame( '', $offer[0]['why'] );

		// Not offered, an operator is still told a day was closed.
		self::assertTrue( Locations::update( $this->location, array( 'close_by_operators' => false ) ) );
		$this->sit( $this->manager, $this->desk );
		self::assertTrue( DayClose::close( $this->manager, '', $this->tick(), $this->queue ) );
		$after = DayClose::view( $this->operator, $desk, $this->tick() );
		self::assertSame( array(), $after['queues'] );
		self::assertSame( array( $this->queue ), array_column( $after['pending'], 'queue' ) );
		self::assertSame( array( 'Main' ), $after['closed_queues'] );
		self::assertSame( array(), $after['open_queues'] );
	}

	public function test_the_desk_rule_counts_only_desks_of_the_queue(): void {
		$this->weekdays();
		$this->allow();
		$this->clock = self::EVENING;
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->colleague, $this->other );
		self::assertSame( 'waitcast_close_desks_open', $this->code( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock, $this->queue ) ) );

		// A desk of another queue does not count.
		$elsewhere = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		self::assertTrue( Desks::setQueues( $this->other, array( $elsewhere ) ) );
		self::assertNull( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock, $this->queue ) );
		self::assertTrue( Desks::setQueues( $this->other, array() ) );

		$this->allow( Locations::CLOSE_ANY );
		self::assertNull( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock, $this->queue ) );

		$this->allow();
		self::assertTrue( Shift::release( $this->colleague, $this->tick() ) );
		self::assertNull( DayClose::refusal( $this->operator, Shift::desk( $this->operator, $this->clock ), $this->clock, $this->queue ), 'The last open desk.' );
	}

	public function test_nobody_closes_while_a_ticket_is_being_served(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_ANY );
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->manager, $this->other );
		$this->issue( array(), 'Ana Silva' );
		$this->clock = self::EVENING;
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, $this->tick() ) );

		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::close( $this->manager, '', $this->tick() ) ) );
		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::close( $this->manager, '', $this->tick(), $this->queue ) ) );
		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::close( $this->operator, '', $this->tick(), $this->queue ) ) );
	}

	public function test_nothing_moves_in_the_undo_window_and_undo_restores_the_day(): void {
		$this->weekdays();
		$this->sit( $this->manager, $this->desk );
		$tickets = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$before  = array_map( array( $this, 'now' ), $tickets );
		$row     = Locations::find( $this->location );

		$at = $this->tick();
		self::assertTrue( DayClose::close( $this->manager, Locations::LEFTOVER_CARRY, $at ) );
		self::assertSame( 'waitcast_day_closed', $this->code( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $at + 1 ) ) );
		self::assertSame( 'waitcast_day_closed', $this->code( TicketService::callNext( $this->desk, $this->manager, $at + 1 ) ) );
		self::assertSame( 'waitcast_desk_closed', $this->code( Shift::choose( $this->colleague, $this->other, $at + 1 ) ) );
		self::assertSame( OpeningHours::PHASE_CLOSED, Board::hours( $this->location, $at + 1 )['phase'] );

		DayClose::settleDue( $at + DayClose::UNDO_SECONDS - 1 );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ), 'Nothing moves before the window ends.' );

		self::assertSame( 'waitcast_close_not_yours', $this->code( $this->undoAs( $this->colleague, $at + 2 ) ) );
		self::assertTrue( DayClose::undo( $this->manager, $at + 5 ) );
		self::assertFalse( wp_next_scheduled( DayClose::HOOK, array( $this->location ) ), 'The backup event goes with the close.' );
		self::assertSame( $row, Locations::find( $this->location ), 'The location is as it was.' );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ) );
		self::assertSame( 'waitcast_close_none', $this->code( DayClose::undo( $this->manager, $at + 6 ) ) );

		DayClose::settleDue( $at + 60 );
		self::assertSame( $before, array_map( array( $this, 'now' ), $tickets ), 'An undone close never settles.' );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->manager, $at + 61 ) );
	}

	/**
	 * Undo as a user sitting at the other desk.
	 *
	 * @param int $user  The user.
	 * @param int $at    The moment.
	 * @param int $queue The queue, or 0 for the location.
	 * @return true|WP_Error
	 */
	private function undoAs( int $user, int $at, int $queue = 0 ): true|WP_Error {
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
		return DayClose::undo( $user, $at, $queue );
	}

	public function test_a_manager_may_undo_and_nobody_after_the_window(): void {
		$this->weekdays();
		$this->allow( Locations::CLOSE_ANY );
		$this->clock = self::EVENING;
		$this->sit( $this->operator, $this->desk );
		$this->sit( $this->manager, $this->other );
		$at = $this->tick();
		self::assertTrue( DayClose::close( $this->operator, '', $at, $this->queue ) );
		self::assertSame( 'waitcast_close_none', $this->code( DayClose::undo( $this->manager, $at + 2 ) ), 'Undo names the queue it undoes.' );
		self::assertTrue( DayClose::undo( $this->manager, $at + 3, $this->queue ) );

		self::assertTrue( DayClose::close( $this->operator, '', $at + 4, $this->queue ) );
		self::assertSame( 'waitcast_close_late', $this->code( DayClose::undo( $this->operator, $at + 4 + DayClose::UNDO_SECONDS, $this->queue ) ) );
	}

	public function test_discard_marks_the_waiting_tickets_unattended_once_the_window_ends(): void {
		$this->weekdays();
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
		$this->weekdays();
		$this->sit( $this->manager, $this->desk );
		$account = self::factory()->user->create();
		$tickets = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$tickets = array_merge( $tickets, $this->issue( array( 'user_id' => $account ), 'Carla Dias' ) );
		$this->closeAndSettle( $this->manager, Locations::LEFTOVER_CARRY );
		self::assertSame( array(), $this->sent, 'Carrying sends no notice, even to a ticket tied to an account (#526).' );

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
		$this->weekdays();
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
		$this->weekdays();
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
		$this->weekdays();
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

	public function test_a_carried_ticket_keeps_its_sector_s_count(): void {
		$payment = $this->bySector();
		$carried = $this->issue( array(), 'Ana Silva' )[0];
		$sector  = (string) $carried['ticket']['sector'];
		self::assertNotSame( '', $sector );

		// Tuesday opened before the job: each sector gave away its 001.
		$tuesday = strtotime( '2026-12-08 09:00:00 UTC' );
		$main    = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Bruno Costa', TicketService::SOURCE_ISSUER, array(), $tuesday );
		$money   = TicketService::issue( $payment, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), $tuesday + 1 );
		self::assertIsArray( $main );
		self::assertIsArray( $money );
		self::assertSame( array( $sector . '001', 'FIN001' ), array( $main['ticket']['code'], $money['ticket']['code'] ) );

		DailyJob::run( $tuesday + 5 * MINUTE_IN_SECONDS );
		$moved = $this->now( $carried );
		self::assertSame( self::TUESDAY, $moved['day'] );
		self::assertSame( $sector . '002', $moved['code'], 'The next number of its own sector, never the location\'s.' );

		$next  = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Davi Lopes', TicketService::SOURCE_ISSUER, array(), $tuesday + 10 * MINUTE_IN_SECONDS );
		$other = TicketService::issue( $payment, TicketService::TYPE_GENERAL, 'Eva Rocha', TicketService::SOURCE_ISSUER, array(), $tuesday + 11 * MINUTE_IN_SECONDS );
		self::assertIsArray( $next );
		self::assertIsArray( $other );
		self::assertSame( $sector . '003', $next['ticket']['code'], 'The sector counts on after the carried ticket.' );
		self::assertSame( 'FIN002', $other['ticket']['code'], 'Another sector\'s count is untouched.' );
	}

	public function test_a_ticket_carried_with_its_number_free_moves_its_sector_s_count_on(): void {
		$payment  = $this->bySector();
		$monday   = $this->issue( array(), 'Ana Silva', 'Bruno Costa' );
		$sector   = (string) $monday[0]['ticket']['sector'];
		$tuesday  = strtotime( '2026-12-08 00:15:00 UTC' );
		DailyJob::run( $tuesday );
		self::assertSame( array( $sector . '001', $sector . '002' ), array( $this->now( $monday[0] )['code'], $this->now( $monday[1] )['code'] ) );

		$next  = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Carla Dias', TicketService::SOURCE_ISSUER, array(), strtotime( '2026-12-08 09:00:00 UTC' ) );
		$other = TicketService::issue( $payment, TicketService::TYPE_GENERAL, 'Davi Lopes', TicketService::SOURCE_ISSUER, array(), strtotime( '2026-12-08 09:01:00 UTC' ) );
		self::assertIsArray( $next );
		self::assertIsArray( $other );
		self::assertSame( $sector . '003', $next['ticket']['code'], 'The day\'s count starts after the carried numbers.' );
		self::assertSame( 'FIN001', $other['ticket']['code'] );
	}

	public function test_the_daily_job_keeps_the_mode_chosen_when_the_day_was_closed(): void {
		$this->weekdays();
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

	public function test_the_console_closes_and_undoes_a_queue_through_its_routes(): void {
		$this->siteClockAtNoon();
		do_action( 'rest_api_init', rest_get_server() );
		$this->allow( Locations::CLOSE_LAST, Locations::LEFTOVER_CARRY );
		wp_set_current_user( $this->operator );
		$this->sit( $this->operator, $this->desk, time() );
		$ticket = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Silva', TicketService::SOURCE_ISSUER, array(), time() );
		// Then hours that ended before now today, so the operator may close the queue.
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => (int) wp_date( 'w', time() ), 'opens' => '00:00', 'closes' => '00:01', 'last_issue' => '00:01' ) );

		$state = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/console' ) )->get_data();
		self::assertNull( $state['close']['location'] );
		self::assertCount( 1, $state['close']['queues'] );
		$offer = $state['close']['queues'][0];
		self::assertSame( $this->queue, $offer['queue'] );
		self::assertTrue( $offer['allowed'], (string) $offer['why'] );
		self::assertNull( $offer['refusal'] );
		self::assertSame( 0, $offer['open_desks'] );
		self::assertSame( Locations::LEFTOVER_CARRY, $offer['default_mode'] );
		self::assertSame( array(), $state['close']['pending'] );
		self::assertFalse( $state['close']['closed'] );
		self::assertFalse( $state['released'] );

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/close' );
		$request->set_param( 'mode', Locations::LEFTOVER_DISCARD );
		$request->set_param( 'queue', $this->queue );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		$close = $response->get_data()['close'];
		self::assertCount( 1, $close['pending'] );
		self::assertSame( $this->queue, $close['pending'][0]['queue'] );
		self::assertSame( Locations::LEFTOVER_DISCARD, $close['pending'][0]['mode'] );
		self::assertTrue( $close['pending'][0]['by_me'] );
		self::assertTrue( $close['pending'][0]['can_undo'] );
		self::assertGreaterThan( 0, $close['pending'][0]['seconds_left'] );
		self::assertSame( array(), $close['queues'], 'A closed queue is offered no more.' );
		self::assertSame( array( 'Main' ), $close['closed_queues'] );

		self::assertSame( 409, rest_get_server()->dispatch( $request )->get_status() );

		$location = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/close' );
		self::assertSame( 403, rest_get_server()->dispatch( $location )->get_status(), 'An operator never closes the location\'s day.' );

		$undo = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/close/undo' );
		$undo->set_param( 'queue', $this->queue );
		$undone = rest_get_server()->dispatch( $undo );
		self::assertSame( 200, $undone->get_status() );
		self::assertSame( array(), $undone->get_data()['close']['pending'] );
		self::assertTrue( $undone->get_data()['close']['queues'][0]['allowed'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
		self::assertIsArray( $ticket );
	}
}
