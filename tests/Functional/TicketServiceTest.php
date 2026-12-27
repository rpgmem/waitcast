<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\CallOrder;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WaitCast\Tests\Support\RefusalStatus;
use WP_Error;
use WP_UnitTestCase;

/**
 * A ticket's life from the issuer to the desk, and the rules every source
 * shares.
 *
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Model\Sequences
 * @covers \WaitCast\Model\OpeningHours
 */
final class TicketServiceTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = $this->openDesk();
	}

	/**
	 * An open desk of the location.
	 *
	 * @param array<string, mixed> $columns Extra columns.
	 */
	private function openDesk( array $columns = array() ): int {
		$desk = Desks::insert( $columns + array( 'location_id' => $this->location, 'label' => 'Desk', 'is_open' => true ) );
		self::assertIsInt( $desk );
		return $desk;
	}

	/**
	 * A ticket issued at a moment.
	 *
	 * @param string   $name    The name.
	 * @param string   $type    The type.
	 * @param int      $offset  Seconds after NOW.
	 * @param int|null $service Service id.
	 * @return array<string, mixed>
	 */
	private function issued( string $name, string $type = TicketService::TYPE_GENERAL, int $offset = 0, ?int $service = null ): array {
		$result = TicketService::issue( $service ?? $this->service, $type, $name, TicketService::SOURCE_ISSUER, array(), self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * The codes a desk calls, in order, until nothing waits.
	 *
	 * @param int $desk Desk id.
	 * @return list<string>
	 */
	private function callAll( int $desk ): array {
		$codes = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$ticket = TicketService::callNext( $desk, 1, self::NOW + 1000 + $i );
			if ( null === $ticket ) {
				return $codes;
			}
			self::assertIsArray( $ticket );
			$codes[] = $ticket['code'];
			self::assertIsArray( TicketService::finish( $ticket['id'], $desk, self::NOW + 1000 + $i ) );
		}
		self::fail( 'The queue never emptied.' );
	}

	public function test_an_issued_ticket_carries_its_code_day_and_an_encrypted_name(): void {
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, "  Maria   Silva\tOliveira ", TicketService::SOURCE_ISSUER, array( 'user_id' => 7, 'source_ref' => 'booking-9' ), self::NOW );
		self::assertIsArray( $result );
		$ticket = $result['ticket'];

		self::assertSame( 'A001', $ticket['code'] );
		self::assertSame( '2026-12-07', $ticket['day'] );
		self::assertSame( TicketService::STATUS_ISSUED, $ticket['status'] );
		self::assertSame( self::NOW, $ticket['issued_at'] );
		self::assertSame( 7, $ticket['user_id'] );
		self::assertSame( 'booking-9', $ticket['source_ref'] );
		self::assertSame( 'Maria Silva Oliveira', Encryption::decrypt( $ticket['name_encrypted'] ) );
		self::assertStringNotContainsString( 'Maria', $ticket['name_encrypted'] . $ticket['name_hash'] );
		self::assertSame( hash( 'sha256', $result['token'] ), $ticket['token_hash'], 'Only the token\'s hash is kept.' );
		self::assertGreaterThanOrEqual( 43, strlen( $result['token'] ) );
	}

	public function test_numbering_is_shared_by_the_location_and_restarts_each_day(): void {
		$second = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'B' ) );

		self::assertSame( 'A001', $this->issued( 'One' )['code'] );
		self::assertSame( 'PB002', $this->issued( 'Two', TicketService::TYPE_PRIORITY, 1, $second )['code'] );
		self::assertSame( 'PA003', $this->issued( 'Three', TicketService::TYPE_PRIORITY, 2 )['code'] );
		self::assertSame( 'A001', $this->issued( 'Four', TicketService::TYPE_GENERAL, DAY_IN_SECONDS )['code'], 'The next day starts again.' );

		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		self::assertSame( 1, Sequences::next( $other, '2026-12-07' ), 'Another location has its own count.' );
		self::assertSame( 4, Sequences::next( $this->location, '2026-12-07' ) );
	}

	public function test_a_request_outside_the_rules_is_refused(): void {
		$cases = array(
			'type'     => array( $this->service, 'vip', 'Ana', TicketService::SOURCE_ISSUER, 'waitcast_invalid' ),
			'source'   => array( $this->service, TicketService::TYPE_GENERAL, 'Ana', 'kiosk', 'waitcast_invalid' ),
			'service'  => array( 999999, TicketService::TYPE_GENERAL, 'Ana', TicketService::SOURCE_ISSUER, 'waitcast_unavailable' ),
			'no name'  => array( $this->service, TicketService::TYPE_GENERAL, " \t ", TicketService::SOURCE_ISSUER, 'waitcast_name_required' ),
		);
		foreach ( $cases as $label => $case ) {
			self::assertSame( $case[4], RefusalStatus::code( TicketService::issue( $case[0], $case[1], $case[2], $case[3], array(), self::NOW ) ), $label );
		}

		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, '', TicketService::SOURCE_CONSOLE, array(), self::NOW ), 'The console may issue without a name.' );

		Services::update( $this->service, array( 'active' => false ) );
		self::assertSame( 'waitcast_unavailable', $this->errorCode( 'Ana' ) );
		Services::update( $this->service, array( 'active' => true ) );
		Locations::update( $this->location, array( 'active' => false ) );
		self::assertSame( 'waitcast_unavailable', $this->errorCode( 'Ana' ) );
	}

	/**
	 * The error code an issue at NOW returns.
	 *
	 * @param string $name The name.
	 */
	private function errorCode( string $name ): string {
		return $this->errorCodeAt( $name, self::NOW );
	}

	/**
	 * The error code an issue from the issuer at a moment returns.
	 *
	 * @param string $name The name.
	 * @param int    $now  The moment.
	 */
	private function errorCodeAt( string $name, int $now ): string {
		return RefusalStatus::code( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), $now ) );
	}

	public function test_a_second_active_ticket_under_the_same_name_is_refused_within_the_window(): void {
		$first = $this->issued( 'José da Silva' );
		self::assertSame( 'waitcast_duplicate', $this->errorCode( '  jose  DA silva ' ), 'No case, no accents, no extra spaces.' );

		$other = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records' ) );
		$this->issued( 'José da Silva', TicketService::TYPE_GENERAL, 1, $other );

		$called = TicketService::callNext( $this->desk, 1, self::NOW + 10 );
		self::assertIsArray( $called );
		self::assertSame( $first['id'], $called['id'] );
		self::assertSame( 'waitcast_duplicate', $this->errorCode( 'José da Silva' ), 'Still active while it is served.' );
		TicketService::finish( $first['id'], $this->desk, self::NOW + 20 );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'José da Silva', TicketService::SOURCE_ISSUER, array(), self::NOW + 30 ) );
	}

	public function test_a_homonym_gets_a_ticket_once_the_window_has_passed(): void {
		$this->issued( 'Maria Souza' );
		self::assertSame( 5 * 60, TicketService::DUPLICATE_WINDOW, 'Five minutes, decided on #1 (#405).' );
		$edge = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Souza', TicketService::SOURCE_ISSUER, array(), self::NOW + 300 );
		self::assertInstanceOf( WP_Error::class, $edge, 'The window includes its last second.' );
		self::assertSame( 'waitcast_duplicate', $edge->get_error_code() );

		$later = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Souza', TicketService::SOURCE_ISSUER, array(), self::NOW + 301 );
		self::assertIsArray( $later, 'The first ticket is still waiting, and a second person under the same name gets one.' );
		self::assertSame( 'waitcast_duplicate', $this->errorCodeAt( 'Maria Souza', self::NOW + 302 ), 'The window starts again from the newest ticket.' );
	}

	public function test_a_booking_is_not_held_to_the_name_window(): void {
		$this->issued( 'Paulo Reis' );
		$booked = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Paulo Reis', TicketService::SOURCE_BOOKING, array( 'source_ref' => 'ffc:41' ), self::NOW + 1 );
		self::assertIsArray( $booked, 'A booking is read from its code, and the booking itself guards against a second ticket.' );
	}

	public function test_the_console_never_refuses_on_the_name(): void {
		$this->issued( 'Ana Lima' );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Lima', TicketService::SOURCE_CONSOLE, array(), self::NOW + 1 ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Lima', TicketService::SOURCE_CONSOLE, array(), self::NOW + 2 ), 'Not even against its own ticket.' );
	}

	public function test_tickets_are_issued_only_inside_the_opening_hours(): void {
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'No hours set', TicketService::SOURCE_ISSUER, array(), self::NOW ) );

		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		$at = static fn( string $time ): int => (int) strtotime( '2026-12-07 ' . $time . ' UTC' );

		self::assertTrue( OpeningHours::issuing( $this->location, $at( '08:00:00' ) ) );
		self::assertTrue( OpeningHours::issuing( $this->location, $at( '16:29:59' ) ) );
		self::assertFalse( OpeningHours::issuing( $this->location, $at( '07:59:59' ) ) );
		self::assertFalse( OpeningHours::issuing( $this->location, $at( '16:30:00' ) ), 'The last issue time is already closed.' );
		self::assertFalse( OpeningHours::issuing( $this->location, $at( '10:00:00' ) + DAY_IN_SECONDS ), 'Tuesday has no hours.' );

		update_option( 'timezone_string', 'America/Sao_Paulo' );
		self::assertTrue( OpeningHours::issuing( $this->location, $at( '19:00:00' ) ), '16:00 in São Paulo.' );
		update_option( 'timezone_string', '' );

		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-07' ) );
		self::assertFalse( OpeningHours::issuing( $this->location, $at( '10:00:00' ) ) );
		self::assertSame( 'waitcast_closed', $this->errorCode( 'Ana' ) );
	}

	public function test_an_issue_outside_the_hours_says_why_and_when_it_resumes(): void {
		update_option( 'time_format', 'H:i' );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		$at    = static fn( string $day, string $time ): int => (int) strtotime( $day . ' ' . $time . ' UTC' );
		$issue = fn( int $now ): string => TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana', TicketService::SOURCE_CONSOLE, array(), $now )->get_error_message();

		self::assertSame( 'Ticket not issued: the location is outside its issuing hours. Issuing resumes at 08:00.', $issue( $at( '2026-12-07', '07:00:00' ) ), 'Before opening, the same day.' );
		self::assertSame( 'Ticket not issued: the location is outside its issuing hours. Issuing resumes Monday at 08:00.', $issue( $at( '2026-12-07', '16:45:00' ) ), 'After the last issue: next Monday.' );

		// Two Mondays closed leave nothing within the two weeks ahead.
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-07' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-14' ) );
		self::assertSame( 'Ticket not issued: the location is outside its issuing hours.', $issue( $at( '2026-12-07', '10:00:00' ) ) );
	}

	public function test_a_call_takes_priority_first_by_default_then_the_oldest(): void {
		$this->issued( 'G1', TicketService::TYPE_GENERAL, 0 );
		$this->issued( 'G2', TicketService::TYPE_GENERAL, 1 );
		$this->issued( 'P1', TicketService::TYPE_PRIORITY, 2 );
		$this->issued( 'P2', TicketService::TYPE_PRIORITY, 3 );

		self::assertSame( array( 'PA003', 'PA004', 'A001', 'A002' ), $this->callAll( $this->desk ) );
	}

	public function test_a_ratio_calls_one_priority_after_n_general(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 2 );
		foreach ( array( 'G1', 'G2', 'G3', 'G4', 'G5' ) as $i => $name ) {
			$this->issued( $name, TicketService::TYPE_GENERAL, $i );
		}
		$this->issued( 'P1', TicketService::TYPE_PRIORITY, 10 );
		$this->issued( 'P2', TicketService::TYPE_PRIORITY, 11 );

		self::assertSame( array( 'A001', 'A002', 'PA006', 'A003', 'A004', 'PA007', 'A005' ), $this->callAll( $this->desk ) );
	}

	public function test_a_narrowed_desk_calls_only_what_it_serves(): void {
		$second   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'B' ) );
		$priority = $this->openDesk( array() );
		self::assertTrue( Desks::setModes( $priority, array( $this->service => Desks::MODE_PRIORITY, $second => Desks::MODE_PRIORITY ) ) );
		$records = $this->openDesk( array() );
		self::assertTrue( Desks::setModes( $records, array( $this->service => Desks::MODE_NONE ) ) );
		$this->issued( 'G1', TicketService::TYPE_GENERAL, 0 );
		$this->issued( 'B1', TicketService::TYPE_GENERAL, 1, $second );
		$this->issued( 'P1', TicketService::TYPE_PRIORITY, 2 );
		$this->issued( 'Q1', TicketService::TYPE_PRIORITY, 3, $second );

		self::assertSame( array( 'PB004', 'B002' ), $this->callAll( $records ) );
		self::assertSame( array( 'PA003' ), $this->callAll( $priority ) );
		self::assertSame( array( 'A001' ), $this->callAll( $this->desk ) );
	}

	public function test_a_desk_serves_its_queues_and_takes_the_oldest_head(): void {
		$annex   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Annex' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $annex, 'name' => 'Annex', 'prefix_general' => 'X' ) );
		$main    = $this->openDesk();
		Desks::setQueues( $main, array( $this->queue ) );

		$this->issued( 'X1', TicketService::TYPE_GENERAL, 0, $service );
		$this->issued( 'A1', TicketService::TYPE_GENERAL, 1 );
		$this->issued( 'X2', TicketService::TYPE_GENERAL, 2, $service );

		self::assertSame( array( 'A002' ), $this->callAll( $main ), 'Only its queue.' );
		self::assertSame( array( 'X001', 'X003' ), $this->callAll( $this->desk ), 'No queue set: every queue of the location.' );
	}

	public function test_a_desk_must_be_open_and_free_to_call(): void {
		$this->issued( 'G1' );
		$this->issued( 'G2', TicketService::TYPE_GENERAL, 1 );
		$closed = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Closed' ) );

		$error = TicketService::callNext( $closed, 1, self::NOW );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'waitcast_desk_closed', $error->get_error_code() );
		self::assertInstanceOf( WP_Error::class, TicketService::callNext( 999999, 1, self::NOW ) );

		self::assertIsArray( TicketService::callNext( $this->desk, 1, self::NOW + 5 ) );
		$busy = TicketService::callNext( $this->desk, 1, self::NOW + 6 );
		self::assertInstanceOf( WP_Error::class, $busy );
		self::assertSame( 'waitcast_desk_busy', $busy->get_error_code() );
	}

	public function test_a_call_records_who_where_and_when(): void {
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 42, self::NOW + 60 );
		self::assertIsArray( $ticket );
		self::assertSame( TicketService::STATUS_CALLED, $ticket['status'] );
		self::assertSame( $this->desk, $ticket['desk_id'] );
		self::assertSame( 42, $ticket['called_by'] );
		self::assertSame( self::NOW + 60, $ticket['called_at'] );

		$done = TicketService::finish( $ticket['id'], $this->desk, self::NOW + 300 );
		self::assertIsArray( $done );
		self::assertSame( TicketService::STATUS_FINISHED, $done['status'] );
		self::assertSame( self::NOW + 300, $done['finished_at'] );
	}

	public function test_only_the_calling_desk_closes_a_ticket_and_only_once(): void {
		$ticket = $this->issued( 'G1' );
		$other  = $this->openDesk();
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::finish( $ticket['id'], $this->desk ) ), 'Not called yet.' );

		TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::absent( $ticket['id'], $other ) ) );

		$absent = TicketService::absent( $ticket['id'], $this->desk, self::NOW + 30 );
		self::assertIsArray( $absent );
		self::assertSame( TicketService::STATUS_ABSENT, $absent['status'] );
		self::assertNull( $absent['finished_at'] );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::finish( $ticket['id'], $this->desk ) ), 'An absent ticket does not come back.' );
		self::assertNull( TicketService::callNext( $this->desk, 1, self::NOW + 40 ) );
	}

	/**
	 * The code of an expected error.
	 *
	 * @param mixed $result A service result.
	 */
	private function code( mixed $result ): string {
		return RefusalStatus::code( $result );
	}

	public function test_a_recall_marks_the_moment_and_only_at_the_calling_desk(): void {
		$this->issued( 'Maria Silva' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW + 60 );
		self::assertIsArray( $ticket );
		$other = $this->openDesk( array( 'label' => 'Other' ) );

		self::assertSame( 'waitcast_recall_soon', $this->code( TicketService::recall( $ticket['id'], $this->desk, self::NOW + 60 + TicketService::RECALL_GAP - 1 ) ) );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::recall( $ticket['id'], $other, self::NOW + 120 ) ) );
		$recalled = TicketService::recall( $ticket['id'], $this->desk, self::NOW + 120 );
		self::assertIsArray( $recalled );
		self::assertSame( self::NOW + 120, $recalled['recalled_at'] );
		self::assertSame( self::NOW + 60, $recalled['called_at'], 'The first call stays, so the times do not move.' );
		self::assertSame( 'waitcast_recall_soon', $this->code( TicketService::recall( $ticket['id'], $this->desk, self::NOW + 121 ) ), 'The gap counts from the last call.' );

		TicketService::finish( $ticket['id'], $this->desk, self::NOW + 200 );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::recall( $ticket['id'], $this->desk, self::NOW + 300 ) ) );
	}

	public function test_a_forwarded_ticket_is_the_next_one_called_in_its_new_service(): void {
		$second = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'B' ) );
		$first  = $this->issued( 'G1' );
		$this->issued( 'B1', TicketService::TYPE_GENERAL, 1, $second );
		$this->issued( 'P1', TicketService::TYPE_PRIORITY, 2 );
		$records = $this->openDesk( array() );
		self::assertTrue( Desks::setModes( $records, array( $this->service => Desks::MODE_NONE ) ) );

		$called = TicketService::callNext( $this->desk, 1, self::NOW + 10 );
		self::assertIsArray( $called );
		self::assertSame( 'PA003', $called['code'] );
		TicketService::finish( $called['id'], $this->desk, self::NOW + 20 );
		$called = TicketService::callNext( $this->desk, 1, self::NOW + 30 );
		self::assertIsArray( $called );
		self::assertSame( $first['id'], $called['id'] );

		self::assertSame( 'waitcast_unavailable', $this->code( TicketService::forward( $first['id'], $this->desk, $this->service ) ), 'Not to its own service.' );
		self::assertSame( 'waitcast_unavailable', $this->code( TicketService::forward( $first['id'], $this->desk, 999999 ) ) );
		$moved = TicketService::forward( $first['id'], $this->desk, $second );
		self::assertIsArray( $moved );
		self::assertSame( TicketService::STATUS_ISSUED, $moved['status'] );
		self::assertSame( $second, $moved['service_id'] );
		self::assertSame( $this->service, $moved['forwarded_from'] );
		self::assertSame( 'A001', $moved['code'], 'The person keeps the number they hold.' );
		self::assertNull( $moved['desk_id'] );
		self::assertTrue( $moved['forwarded'] );

		self::assertSame( array( 'A001', 'B002' ), $this->callAll( $records ), 'Ahead of the older B002.' );
		self::assertFalse( Tickets::find( $first['id'] )['forwarded'] ?? true, 'Called again, it is no longer jumping the line.' );
	}

	public function test_two_desks_never_take_the_same_ticket(): void {
		$first  = $this->issued( 'G1' );
		$second = $this->issued( 'G2', TicketService::TYPE_GENERAL, 1 );
		$other  = $this->openDesk();

		// Another desk takes the head between this call's choice and its write.
		$raced = false;
		$race  = function ( string $sql ) use ( &$raced, $first, $other ): string {
			global $wpdb;
			if ( ! $raced && str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, Schema::table( Schema::TICKETS ) ) ) {
				$raced = true;
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'called', desk_id = %d WHERE id = %d", Schema::table( Schema::TICKETS ), $other, $first['id'] ) );
			}
			return $sql;
		};
		add_filter( 'query', $race );
		$called = TicketService::callNext( $this->desk, 1, self::NOW + 10 );
		remove_filter( 'query', $race );

		self::assertTrue( $raced );
		self::assertIsArray( $called );
		self::assertSame( $second['id'], $called['id'], 'It lost the head and took the next one.' );
		self::assertSame( $other, Tickets::find( $first['id'] )['desk_id'] ?? null );
	}

	public function test_a_call_that_keeps_losing_gives_up_with_an_error(): void {
		$this->issued( 'G1' );
		$lose = static function ( string $sql ): string {
			return str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, Schema::table( Schema::TICKETS ) ) ? str_replace( "`status` = 'issued'", "`status` = 'nobody'", $sql ) : $sql;
		};
		add_filter( 'query', $lose );
		$result = TicketService::callNext( $this->desk, 1, self::NOW );
		remove_filter( 'query', $lose );

		self::assertSame( 'waitcast_contended', $this->code( $result ) );
	}

	public function test_a_call_tries_ten_times_before_it_gives_up(): void {
		$this->issued( 'G1' );
		$tries = 0;
		$lose  = static function ( string $sql ) use ( &$tries ): string {
			if ( str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, Schema::table( Schema::TICKETS ) ) ) {
				++$tries;
				return str_replace( "`status` = 'issued'", "`status` = 'nobody'", $sql );
			}
			return $sql;
		};
		add_filter( 'query', $lose );
		$result = TicketService::callNext( $this->desk, 1, self::NOW );
		remove_filter( 'query', $lose );

		self::assertSame( 'waitcast_contended', $this->code( $result ) );
		self::assertSame( 10, $tries, 'Ten claims, then the operator is told to try again.' );
	}

	public function test_a_recall_is_allowed_from_the_gap_itself(): void {
		$this->issued( 'Maria Silva' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );

		$recalled = TicketService::recall( $ticket['id'], $this->desk, self::NOW + TicketService::RECALL_GAP );
		self::assertIsArray( $recalled, 'The gap waited in full is enough.' );
		self::assertSame( self::NOW + TicketService::RECALL_GAP, $recalled['recalled_at'] );
	}

	public function test_only_the_calling_desk_finishes_and_a_missing_ticket_is_not_served(): void {
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );
		$other = $this->openDesk( array( 'label' => 'Other' ) );

		self::assertSame( 'waitcast_not_served', $this->code( TicketService::finish( $ticket['id'], $other, self::NOW + 10 ) ) );
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( $ticket['id'] )['status'] ?? null, 'Another desk finishes nothing.' );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::finish( 999999, $this->desk, self::NOW + 10 ) ) );
	}

	public function test_the_absences_count_stops_at_what_its_column_holds(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );
		$this->setColumns( $ticket['id'], array( 'absences' => 255 ) );

		$absent = TicketService::absent( $ticket['id'], $this->desk, self::NOW + 10 );
		self::assertIsArray( $absent, 'A count at its ceiling still lets the ticket be marked absent.' );
		self::assertSame( 255, $absent['absences'] );
	}

	public function test_a_returned_ticket_counts_the_return_and_may_be_near_again(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$this->order( array( CallOrder::RETURNED => array( 'max_returns' => CallOrder::RETURNS_MAX ) ) );
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::absent( $ticket['id'], $this->desk, self::NOW + 10 ) );
		$this->setColumns( $ticket['id'], array( 'returns' => 2, 'near_sent' => 1 ) );

		$back = TicketService::returnToQueue( $ticket['id'], $this->desk, 0, self::NOW + 20 );
		self::assertIsArray( $back, $back instanceof WP_Error ? $back->get_error_code() : '' );
		self::assertSame( 3, $back['returns'] );
		self::assertFalse( $back['near_sent'], 'Back in the queue, it may be told again that it is near.' );
	}

	public function test_a_reclassified_ticket_may_be_near_again(): void {
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );
		$this->setColumns( $ticket['id'], array( 'near_sent' => 1 ) );

		$moved = TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_PRIORITY, 't1' );
		self::assertIsArray( $moved, $moved instanceof WP_Error ? $moved->get_error_code() : '' );
		self::assertFalse( $moved['near_sent'] );
	}

	public function test_a_forward_goes_only_to_an_active_service_and_keeps_its_reason(): void {
		Settings::update(
			array(
				'forward_reasons' => array(
					array(
						'id'    => 'doc',
						'label' => 'Missing document',
					),
				),
			)
		);
		$closed = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Closed', 'prefix_general' => 'C' ) );
		self::assertTrue( Services::update( $closed, array( 'active' => false ) ) );
		$open = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'B' ) );
		$this->issued( 'G1' );
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW );
		self::assertIsArray( $ticket );

		self::assertSame( 'waitcast_unavailable', $this->code( TicketService::forward( $ticket['id'], $this->desk, $closed, self::NOW + 10 ) ), 'Not to a service turned off.' );
		$moved = TicketService::forward( $ticket['id'], $this->desk, $open, self::NOW + 10, 'doc' );
		self::assertIsArray( $moved );
		self::assertSame( array( 'doc', 'Missing document' ), array( $moved['forward_reason'], $moved['forward_reason_label'] ) );
	}

	/**
	 * Write columns of a ticket directly, to set up a state no step reaches
	 * quickly.
	 *
	 * @param int                  $ticket  Ticket id.
	 * @param array<string, mixed> $columns Column => value.
	 */
	private function setColumns( int $ticket, array $columns ): void {
		global $wpdb;
		self::assertSame( 1, $wpdb->update( Schema::table( Schema::TICKETS ), $columns, array( 'id' => $ticket ) ) );
	}

	public function test_yesterdays_waiting_tickets_are_not_called_today(): void {
		$this->issued( 'G1', TicketService::TYPE_GENERAL, -DAY_IN_SECONDS );
		self::assertNull( TicketService::callNext( $this->desk, 1, self::NOW ) );
	}
}
