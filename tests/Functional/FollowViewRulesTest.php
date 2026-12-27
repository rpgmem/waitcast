<?php
/**
 * The follow view at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * What the follow view (#945) answers at its edges: a token of the wrong
 * shape refused before any lookup; a close settled before the ticket is
 * read; a ticket of a later day that was never carried refused; a called
 * ticket's place, desk, key and return; the codes of the latest calls with
 * their sector, one per queue that called; the date a carried ticket waits
 * for; and an etag that moves with the ticket, the location's name, the
 * sector it left and the hours its day resumes at.
 *
 * @covers \WaitCast\Follow\View
 */
final class FollowViewRulesTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const MONDAY  = '2026-12-07';
	private const TUESDAY = '2026-12-08';

	private int $location;
	private int $hr;
	private int $finance;
	private int $leave;
	private int $payment;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'      => 'Head office',
				'code_mode' => Locations::CODE_SECTOR,
			)
		);
		$this->hr       = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Recursos Humanos',
				'place'       => 'Ground floor',
			)
		);
		$this->finance  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Finance',
				'place'       => '2nd floor',
			)
		);
		$this->leave    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'Leave' ) );
		$this->payment  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payment' ) );
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( $this->location, $day );
		}
	}

	/**
	 * Store a weekday's hours, 08:00 to 17:00.
	 *
	 * @param int $location The location.
	 * @param int $weekday  The weekday.
	 */
	private function hours( int $location, int $weekday ): void {
		self::assertIsInt(
			OpeningHours::insert(
				array(
					'location_id' => $location,
					'queue_id'    => 0,
					'weekday'     => $weekday,
					'opens'       => '08:00',
					'last_issue'  => '16:30',
					'closes'      => '17:00',
				)
			)
		);
	}

	/**
	 * Issue a ticket at 10:00 on Monday.
	 *
	 * @param int $service The service.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issue( int $service = 0 ): array {
		$issued = TicketService::issue( $service ? $service : $this->leave, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_CONSOLE, array(), self::NOW );
		self::assertIsArray( $issued, $issued instanceof WP_Error ? $issued->get_error_message() : '' );
		return $issued;
	}

	/**
	 * Move a stored ticket's columns.
	 *
	 * @param int                  $id      The ticket.
	 * @param array<string, mixed> $columns The columns.
	 */
	private function move( int $id, array $columns ): void {
		global $wpdb;
		self::assertSame( 1, $wpdb->update( Schema::table( Schema::TICKETS ), $columns, array( 'id' => $id ) ) );
		wp_cache_flush();
	}

	/**
	 * A ticket as stored.
	 *
	 * @param array{ticket: array<string, mixed>, token: string} $issued The issue.
	 * @return array<string, mixed>
	 */
	private function stored( array $issued ): array {
		$ticket = Tickets::find( (int) $issued['ticket']['id'] );
		self::assertIsArray( $ticket );
		return $ticket;
	}

	/**
	 * A desk of the location.
	 */
	private function desk(): int {
		$desk = Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 7' ) );
		self::assertIsInt( $desk );
		return $desk;
	}

	public function test_a_token_of_the_wrong_shape_is_refused_whatever_it_hashes_to(): void {
		$issued = $this->issue();
		$this->move( (int) $issued['ticket']['id'], array( 'token_hash' => hash( 'sha256', 'fake-short' ) ) );
		self::assertNull( View::ticket( 'fake-short', self::NOW ) );
	}

	public function test_a_ticket_of_a_later_day_answers_only_when_it_was_carried(): void {
		$issued = $this->issue();
		$this->move( (int) $issued['ticket']['id'], array( 'day' => self::TUESDAY ) );
		self::assertNull( View::ticket( $issued['token'], self::NOW ) );
	}

	public function test_a_close_past_its_window_moves_the_ticket_before_it_is_read(): void {
		$location = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue    = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Main' ) );
		$service  = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( $location, $day );
		}
		$desk    = (int) Desks::insert( array( 'location_id' => $location, 'label' => 'Desk 1' ) );
		$manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		self::assertIsArray( Shift::choose( $manager, $desk, self::NOW ) );
		$issued = TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER, array(), self::NOW + 10 );
		self::assertIsArray( $issued );
		$at = self::NOW + 20;
		self::assertTrue( DayClose::close( $manager, Locations::LEFTOVER_CARRY, $at ) );

		$ticket = View::ticket( $issued['token'], $at + DayClose::UNDO_SECONDS );
		self::assertSame( self::TUESDAY, $ticket['day'] ?? null );
	}

	public function test_a_called_ticket_has_no_place_ahead_even_while_it_waits_for_its_day(): void {
		$issued = $this->issue();
		$this->move(
			(int) $issued['ticket']['id'],
			array(
				'status'       => TicketService::STATUS_CALLED,
				'day'          => self::TUESDAY,
				'carried_from' => self::MONDAY,
			)
		);
		self::assertNull( View::of( $this->stored( $issued ), self::NOW )['ahead'] );
	}

	public function test_a_waiting_ticket_shows_no_desk_and_no_return_it_did_not_make(): void {
		$issued = $this->issue();
		$this->move( (int) $issued['ticket']['id'], array( 'desk_id' => $this->desk() ) );
		$view = View::of( $this->stored( $issued ), self::NOW );
		self::assertSame( '', $view['counter'] );
		self::assertFalse( $view['returned'] );

		$this->move(
			(int) $issued['ticket']['id'],
			array(
				'status'      => TicketService::STATUS_CALLED,
				'returned_at' => self::NOW,
			)
		);
		self::assertFalse( View::of( $this->stored( $issued ), self::NOW )['returned'] );
	}

	public function test_a_call_s_key_is_its_id_and_its_latest_call(): void {
		$issued = $this->issue();
		$id     = (int) $issued['ticket']['id'];
		$this->move(
			$id,
			array(
				'status'      => TicketService::STATUS_CALLED,
				'called_at'   => self::NOW + 5,
				'recalled_at' => self::NOW + 9,
			)
		);
		self::assertSame( $id . '-' . ( self::NOW + 9 ), View::of( $this->stored( $issued ), self::NOW + 10 )['key'] );
	}

	public function test_the_latest_calls_name_their_sector_one_per_queue_that_called(): void {
		$waiting = $this->issue();
		$first   = $this->issue( $this->payment );
		$this->move(
			(int) $first['ticket']['id'],
			array(
				'status'    => TicketService::STATUS_CALLED,
				'called_at' => self::NOW + 5,
			)
		);
		$calling = View::of( $this->stored( $waiting ), self::NOW + 10 )['calling'];
		self::assertSame( array( Codes::shown( $this->stored( $first ), true ) ), array_column( $calling, 'code' ) );
		self::assertNotSame( Codes::shown( $this->stored( $first ), false ), $calling[0]['code'] );

		$second = $this->issue();
		$this->move(
			(int) $second['ticket']['id'],
			array(
				'status'    => TicketService::STATUS_CALLED,
				'called_at' => self::NOW + 6,
			)
		);
		self::assertCount( 2, View::of( $this->stored( $waiting ), self::NOW + 10 )['calling'] );
	}

	public function test_a_carried_ticket_names_the_date_it_waits_for(): void {
		$issued = $this->issue();
		$this->move(
			(int) $issued['ticket']['id'],
			array(
				'day'          => self::TUESDAY,
				'carried_from' => self::MONDAY,
			)
		);
		$expected = wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) strtotime( self::TUESDAY . ' 12:00:00' ) );
		self::assertSame( $expected, View::of( $this->stored( $issued ), self::NOW )['day'] );
	}

	public function test_the_etag_moves_with_the_ticket_and_the_location_s_name(): void {
		$one = $this->issue();
		$two = $this->issue();
		self::assertNotSame( View::etag( $this->stored( $one ), self::NOW ), View::etag( $this->stored( $two ), self::NOW ) );

		$before = View::etag( $this->stored( $one ), self::NOW );
		self::assertTrue( Locations::update( $this->location, array( 'name' => 'Main office' ) ) );
		self::assertNotSame( $before, View::etag( $this->stored( $one ), self::NOW ) );
	}

	public function test_the_etag_moves_with_the_sector_a_waiting_ticket_left(): void {
		$issued = $this->issue();
		$this->move( (int) $issued['ticket']['id'], array( 'forwarded_from' => $this->payment ) );
		$before = View::etag( $this->stored( $issued ), self::NOW );
		self::assertTrue( Queues::update( $this->finance, array( 'name' => 'Treasury' ) ) );
		self::assertNotSame( $before, View::etag( $this->stored( $issued ), self::NOW ) );
	}

	public function test_the_etag_of_a_carried_ticket_moves_with_the_hour_its_day_resumes(): void {
		$issued = $this->issue();
		$this->move(
			(int) $issued['ticket']['id'],
			array(
				'day'          => self::TUESDAY,
				'carried_from' => self::MONDAY,
			)
		);
		$before = View::etag( $this->stored( $issued ), self::NOW );
		global $wpdb;
		$wpdb->update(
			Schema::table( Schema::HOURS ),
			array( 'opens' => '09:00:00' ),
			array(
				'location_id' => $this->location,
				'weekday'     => 2,
			)
		);
		wp_cache_flush();
		self::assertNotSame( $before, View::etag( $this->stored( $issued ), self::NOW ) );
	}
}
