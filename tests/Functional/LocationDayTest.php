<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * A location's day ends at its turnover, not always at midnight (#348).
 *
 * @covers \WaitCast\Model\LocationDay
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Reports\Consolidation
 */
final class LocationDayTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 23:00 UTC.
	 */
	private const EVENING = 1796684400;

	/**
	 * Tuesday 2026-12-08, 00:15 UTC: the daily job's run.
	 */
	private const JOB = 1796688900;

	/**
	 * Tuesday 2026-12-08, 01:30 UTC.
	 */
	private const NIGHT = 1796693400;

	/**
	 * Tuesday 2026-12-08, 04:00 UTC.
	 */
	private const TURNOVER = 1796702400;

	/**
	 * Wednesday 2026-12-09, 00:15 UTC: the next night's run.
	 */
	private const NEXT_JOB = 1796775300;

	private int $location;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Night shelter', 'day_turnover' => '04:00' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Beds' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1', 'is_open' => true ) );
	}

	/**
	 * A ticket issued at a moment.
	 *
	 * @param int    $now  The moment.
	 * @param string $name The name.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issue( int $now, string $name ): array {
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), $now );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result;
	}

	public function test_midnight_is_the_calendar_date_and_an_unknown_location_turns_over_at_midnight(): void {
		$midnight = (int) Locations::insert( array( 'name' => 'Reception' ) );
		self::assertSame( LocationDay::MIDNIGHT, Locations::find( $midnight )['day_turnover'] ?? null, 'The default is midnight.' );
		self::assertSame( '2026-12-08', LocationDay::day( $midnight, self::NIGHT ) );
		self::assertSame( '2026-12-08', LocationDay::day( 0, self::NIGHT ) );
		self::assertSame( '2026-12-08', LocationDay::day( 999999, self::NIGHT ) );
		self::assertSame( strtotime( '2026-12-08 00:00:00 UTC' ), LocationDay::start( $midnight, '2026-12-08' ) );
		self::assertSame( strtotime( '2026-12-08 23:59:59 UTC' ), LocationDay::end( $midnight, '2026-12-08' ) );
		self::assertArrayNotHasKey( $midnight, LocationDay::held( self::NIGHT ), 'A midnight location is never held.' );
	}

	public function test_before_the_turnover_the_day_is_the_one_before(): void {
		self::assertSame( '2026-12-07', LocationDay::day( $this->location, self::EVENING ) );
		self::assertSame( '2026-12-07', LocationDay::day( $this->location, self::NIGHT ) );
		self::assertSame( '2026-12-07', LocationDay::day( $this->location, self::TURNOVER - 1 ) );
		self::assertSame( '2026-12-08', LocationDay::day( $this->location, self::TURNOVER ) );
		self::assertSame( self::TURNOVER, LocationDay::start( $this->location, '2026-12-08' ) );
		self::assertSame( self::TURNOVER - 1, LocationDay::end( $this->location, '2026-12-07' ) );
		self::assertSame( array( $this->location => '2026-12-07' ), LocationDay::held( self::NIGHT ) );
		self::assertSame( array(), LocationDay::held( self::TURNOVER ) );
		self::assertSame( array( $this->location => '04:00:00' ), LocationDay::late() );
	}

	public function test_the_turnover_keeps_its_wall_clock_time_when_the_clock_moves(): void {
		update_option( 'timezone_string', 'Europe/Lisbon' );
		Locations::update( $this->location, array( 'day_turnover' => '01:30' ) );

		// 2026-03-29: at 01:00 UTC Lisbon's clock jumps from 01:00 to 02:00,
		// skipping the turnover; the day begins at the jump.
		$jump = strtotime( '2026-03-29 01:00:00 UTC' );
		self::assertSame( '2026-03-28', LocationDay::day( $this->location, $jump - 1 ) );
		self::assertSame( '2026-03-29', LocationDay::day( $this->location, $jump ) );
		self::assertSame( $jump, LocationDay::start( $this->location, '2026-03-29' ) );
		self::assertSame( $jump - 1, LocationDay::end( $this->location, '2026-03-28' ) );
		self::assertSame( 23 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS, LocationDay::start( $this->location, '2026-03-30' ) - $jump, 'The next day begins at 01:30 on the clock.' );

		// 2026-10-25: at 01:00 UTC the clock goes back from 02:00 to 01:00,
		// repeating the turnover; the day begins at the first 01:30 and does
		// not go back at the second.
		$first = strtotime( '2026-10-25 00:30:00 UTC' );
		self::assertSame( $first, LocationDay::start( $this->location, '2026-10-25' ) );
		self::assertSame( '2026-10-24', LocationDay::day( $this->location, $first - 1 ) );
		self::assertSame( '2026-10-25', LocationDay::day( $this->location, $first ) );
		self::assertSame( '2026-10-25', LocationDay::day( $this->location, strtotime( '2026-10-25 01:10:00 UTC' ) ), 'The repeated hour stays on the new day.' );
		self::assertSame( 25 * HOUR_IN_SECONDS, LocationDay::start( $this->location, '2026-10-26' ) - LocationDay::start( $this->location, '2026-10-25' ), 'The day the clock goes back lasts 25 hours.' );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function turnovers(): array {
		return array(
			'midnight'      => array( '00:00', true ),
			'a quarter'     => array( '04:15', true ),
			'noon'          => array( '12:00', true ),
			'after noon'    => array( '12:15', false ),
			'off the step'  => array( '03:10', false ),
			'the afternoon' => array( '13:00', false ),
			'not a time'    => array( 'late', false ),
		);
	}

	/**
	 * @dataProvider turnovers
	 *
	 * @param string $value   The posted turnover.
	 * @param bool   $allowed Whether the model takes it.
	 */
	public function test_the_model_takes_a_turnover_from_midnight_to_noon_on_a_quarter( string $value, bool $allowed ): void {
		$result = Locations::update( $this->location, array( 'day_turnover' => $value ) );
		if ( $allowed ) {
			self::assertNotInstanceOf( WP_Error::class, $result );
			self::assertSame( $value . ':00', Locations::find( $this->location )['day_turnover'] ?? null );
			return;
		}
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( '04:00:00', Locations::find( $this->location )['day_turnover'] ?? null, 'A refused turnover changes nothing.' );
	}

	public function test_a_ticket_after_midnight_joins_the_day_before_with_its_numbering(): void {
		$evening = $this->issue( self::EVENING, 'Ana Souza' )['ticket'];
		$night   = $this->issue( self::NIGHT, 'Bia Lima' )['ticket'];
		$morning = $this->issue( self::TURNOVER, 'Caio Reis' )['ticket'];

		self::assertSame( array( '2026-12-07', 1 ), array( $evening['day'], $evening['number'] ) );
		self::assertSame( array( '2026-12-07', 2 ), array( $night['day'], $night['number'] ), 'The numbering goes on.' );
		self::assertSame( array( '2026-12-08', 1 ), array( $morning['day'], $morning['number'] ), 'The new day restarts it.' );

		$called = TicketService::callNext( $this->desk, 1, self::NIGHT + 60 );
		self::assertIsArray( $called );
		self::assertSame( $evening['id'], $called['id'], 'The day before is still being called after midnight.' );
	}

	public function test_the_console_panel_and_follow_page_keep_the_night_s_ticket(): void {
		$operator = self::factory()->user->create();
		self::assertIsArray( Shift::choose( $operator, $this->desk, self::EVENING ) );
		$issued = $this->issue( self::NIGHT, 'Bia Lima' );

		$state = State::forUser( $operator, self::NIGHT + 60 );
		self::assertSame( $this->desk, $state['desk']['id'] ?? null, 'The desk chosen in the evening is still the operator\'s.' );
		self::assertSame( '2026-12-07', $state['day'] );
		self::assertSame( array( $issued['ticket']['code'] ), array_column( $state['queue'], 'code' ) );

		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$panel = Devices::find( (int) $claim['device']['id'] );
		self::assertIsArray( $panel );
		$board = Board::view( $panel, LocationDay::day( $this->location, self::NIGHT ) );
		self::assertSame( 1, $board['waiting']['total'] );

		$followed = View::ticket( $issued['token'], self::NIGHT + 60 );
		self::assertSame( $issued['ticket']['id'], $followed['id'] ?? null );
		self::assertNull( View::ticket( $issued['token'], self::TURNOVER ), 'Its day is over at the turnover.' );

		self::assertNull( State::forUser( $operator, self::TURNOVER )['desk'], 'The desk is chosen again on the new day.' );
	}

	public function test_the_daily_job_leaves_a_day_open_until_its_turnover(): void {
		$waiting = $this->issue( self::NIGHT - 3600, 'Bia Lima' )['ticket'];
		$finished = $this->issue( self::EVENING, 'Ana Souza' )['ticket'];
		self::assertSame( $finished['id'], TicketService::callNext( $this->desk, 1, self::EVENING + 60 )['id'] ?? null );
		self::assertIsArray( TicketService::finish( (int) $finished['id'], $this->desk, self::EVENING + 360 ) );
		$midnight = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$other    = (int) Services::insert( array( 'location_id' => $midnight, 'queue_id' => (int) Queues::insert( array( 'location_id' => $midnight, 'name' => 'Main' ) ), 'name' => 'Enrolment' ) );
		$closed   = TicketService::issue( $other, TicketService::TYPE_GENERAL, 'Caio Reis', TicketService::SOURCE_ISSUER, array(), self::EVENING );
		self::assertIsArray( $closed );

		$run = DailyJob::run( self::JOB );

		self::assertSame( 1, $run['unattended'], 'Only the location already past its turnover is closed.' );
		self::assertSame( TicketService::STATUS_UNATTENDED, Tickets::find( (int) $closed['ticket']['id'] )['status'] ?? null );
		self::assertSame( TicketService::STATUS_ISSUED, Tickets::find( (int) $waiting['id'] )['status'] ?? null );
		self::assertNull( $this->stats( '2026-12-07', $this->location ), 'An open day is not counted.' );
		self::assertNotNull( $this->stats( '2026-12-07', $midnight ) );
		self::assertSame( 3, $this->issue( self::NIGHT, 'Davi Melo' )['ticket']['number'], 'The numbering survives the run.' );

		$next = DailyJob::run( self::NEXT_JOB );

		self::assertSame( 2, $next['unattended'] );
		self::assertSame( TicketService::STATUS_UNATTENDED, Tickets::find( (int) $waiting['id'] )['status'] ?? null );
		$stats = $this->stats( '2026-12-07', $this->location );
		self::assertSame( array( '3', '1', '2' ), array( $stats['issued'] ?? null, $stats['served'] ?? null, $stats['unattended'] ?? null ), 'The day is counted a night later.' );
		self::assertSame( 1, $this->issue( self::NEXT_JOB + 5 * HOUR_IN_SECONDS, 'Eva Dias' )['ticket']['number'] );
	}

	/**
	 * The figures of a day and location.
	 *
	 * @param string $day      The day.
	 * @param int    $location Location id.
	 * @return array<string, string>|null
	 */
	private function stats( string $day, int $location ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE day = %s AND location_id = %d', Schema::table( Schema::DAILY_STATS ), $day, $location ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the figures back.
		return is_array( $row ) ? $row : null;
	}
}
