<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\View;
use WaitCast\Issuer\Issuer;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\Sectors;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The sector on the ticket (#591): the issuer's ticket, the follow page
 * and the console's forward name the sector and where it is wherever
 * several queues serve, and a ticket forwarded after its new queue closed
 * says why it waits and when its page asks again.
 *
 * @covers \WaitCast\Queue\Sectors
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Console\State
 */
final class SectorTicketTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const TUESDAY   = '2026-12-08';
	private const WEDNESDAY = '2026-12-09';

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
				'place'       => 'Ground floor, room 2',
			)
		);
		$this->finance  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Finance',
				'place'       => '2nd floor, room 204',
			)
		);
		$this->leave    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'Leave' ) );
		$this->payment  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payment' ) );
		// The location: Monday to Friday, 08:00 to 17:00.
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( 0, $day, '08:00', '16:30', '17:00' );
		}
		// Finance keeps its own: 08:00 to 09:30, and takes forwards late.
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( $this->finance, $day, '08:00', '09:00', '09:30' );
		}
		self::assertTrue(
			Queues::update(
				$this->finance,
				array(
					'own_hours'             => true,
					'accept_forwarded_late' => true,
				)
			)
		);
	}

	/**
	 * Store a weekday's hours.
	 *
	 * @param int    $queue   A queue, 0 for the location's own.
	 * @param int    $weekday The weekday.
	 * @param string $opens   Opens.
	 * @param string $last    Last issue.
	 * @param string $closes  Closes.
	 */
	private function hours( int $queue, int $weekday, string $opens, string $last, string $closes ): void {
		self::assertIsInt(
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'queue_id'    => $queue,
					'weekday'     => $weekday,
					'opens'       => $opens,
					'last_issue'  => $last,
					'closes'      => $closes,
				)
			)
		);
	}

	/**
	 * A paired issuer of the location.
	 *
	 * @return array<string, mixed>
	 */
	private function issuer(): array {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Hall', 1, self::NOW );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', self::NOW );
		self::assertIsArray( $claim );
		$device = Devices::find( (int) $claim['device']['id'] );
		self::assertIsArray( $device );
		return $device;
	}

	/**
	 * An open HR desk, held by a new operator.
	 *
	 * @return array{desk: int, user: int}
	 */
	private function desk(): array {
		$desk = Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		self::assertIsInt( $desk );
		self::assertTrue( Desks::setQueues( $desk, array( $this->hr ) ) );
		$user = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $user, $desk, self::NOW ) );
		return array(
			'desk' => $desk,
			'user' => $user,
		);
	}

	/**
	 * Issue an HR ticket at 10:00 on Monday.
	 *
	 * @param string $name The person's name.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issue( string $name = 'Ana Souza' ): array {
		$issued = TicketService::issue( $this->leave, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_CONSOLE, array(), self::NOW );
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
	}

	/**
	 * The follow view of a token at a moment.
	 *
	 * @param string $token The ticket's token.
	 * @param int    $now   The moment.
	 * @return array<string, mixed>
	 */
	private function view( string $token, int $now ): array {
		$ticket = View::ticket( $token, $now );
		self::assertIsArray( $ticket, 'The follow link answers.' );
		return View::of( $ticket, $now );
	}

	public function test_several_queues_mean_only_queues_with_an_active_service(): void {
		self::assertTrue( Sectors::several( $this->location ) );
		self::assertSame(
			array(
				'name'  => 'Finance',
				'place' => '2nd floor, room 204',
			),
			Sectors::of( $this->finance )
		);
		self::assertSame(
			array(
				'name'  => '',
				'place' => '',
			),
			Sectors::of( 999999 ),
			'A queue that is gone names nothing.'
		);

		self::assertTrue( Services::update( $this->payment, array( 'active' => false ) ) );
		self::assertFalse( Sectors::several( $this->location ), 'A queue whose services are off serves nobody.' );
		self::assertTrue( Services::update( $this->payment, array( 'active' => true ) ) );
		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue = (int) Queues::insert( array( 'location_id' => $other, 'name' => 'Front' ) );
		Services::insert( array( 'location_id' => $other, 'queue_id' => $queue, 'name' => 'Any' ) );
		self::assertTrue( Sectors::several( $this->location ), 'Another location\'s queues do not count.' );
		self::assertFalse( Sectors::several( $other ) );
	}

	public function test_the_issuer_s_ticket_names_the_sector_and_where_it_is(): void {
		$answer = Issuer::issue( $this->issuer(), $this->leave, TicketService::TYPE_GENERAL, 'Ana Souza', self::NOW );
		self::assertIsArray( $answer, $answer instanceof WP_Error ? $answer->get_error_message() : '' );
		self::assertSame( 'RH 001', $answer['code'], 'The code as the panel calls it.' );
		self::assertSame( 'Recursos Humanos', $answer['sector'] );
		self::assertSame( 'Ground floor, room 2', $answer['place'] );

		self::assertTrue( Services::update( $this->payment, array( 'active' => false ) ) );
		$alone = Issuer::issue( $this->issuer(), $this->leave, TicketService::TYPE_GENERAL, 'Bia Lima', self::NOW );
		self::assertIsArray( $alone );
		self::assertSame( '002', $alone['code'], 'With one queue serving, the short code.' );
		self::assertSame( '', $alone['sector'] );
		self::assertSame( '', $alone['place'] );
	}

	public function test_the_follow_page_names_the_sector_while_the_ticket_waits_today(): void {
		$view = $this->view( $this->issue()['token'], self::NOW + 60 );
		self::assertSame( 'RH 001', $view['code'] );
		self::assertSame( 'Recursos Humanos', $view['sector'] );
		self::assertSame( 'Ground floor, room 2', $view['place'] );
		self::assertSame( '', $view['from'] );
		self::assertSame( '', $view['reason'] );
		self::assertFalse( $view['tomorrow'] );
		self::assertSame( 0, $view['resume'], 'A ticket of today never pauses its page.' );
		self::assertSame( '', $view['opens'] );

		self::assertTrue( Services::update( $this->payment, array( 'active' => false ) ) );
		$alone = $this->view( $this->issue( 'Bia Lima' )['token'], self::NOW + 60 );
		self::assertSame( '002', $alone['code'], 'With one queue serving, the short code.' );
		self::assertSame( '', $alone['sector'] );
		self::assertSame( '', $alone['place'] );
	}

	public function test_a_ticket_forwarded_inside_its_sector_names_no_other(): void {
		$desk   = $this->desk();
		$other  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'Payroll' ) );
		$issued = $this->issue();
		self::assertIsArray( TicketService::callNext( $desk['desk'], $desk['user'], self::NOW + 10 ) );
		self::assertIsArray( TicketService::forward( (int) $issued['ticket']['id'], $desk['desk'], $other, self::NOW + 20 ) );
		$view = $this->view( $issued['token'], self::NOW + 30 );
		self::assertSame( 'Recursos Humanos', $view['sector'] );
		self::assertSame( '', $view['from'], 'Still in its sector, it came from nowhere else.' );
		self::assertSame( '', $view['reason'], 'Forwarded today, it waits today.' );
	}

	public function test_a_ticket_forwarded_after_closing_is_followed_the_next_day(): void {
		$desk   = $this->desk();
		$issued = $this->issue();
		self::assertIsArray( TicketService::callNext( $desk['desk'], $desk['user'], self::NOW + 10 ) );
		$moved = TicketService::forward( (int) $issued['ticket']['id'], $desk['desk'], $this->payment, self::NOW + 20 );
		self::assertIsArray( $moved, $moved instanceof WP_Error ? $moved->get_error_message() : '' );
		self::assertSame( self::TUESDAY, $moved['day'] );

		$view   = $this->view( $issued['token'], self::NOW + 30 );
		$resume = (int) strtotime( self::TUESDAY . ' 08:00:00' );
		self::assertSame( 'RH 001', $view['code'], 'A forwarded ticket keeps its code.' );
		self::assertSame( 'Finance', $view['sector'] );
		self::assertSame( '2nd floor, room 204', $view['place'] );
		self::assertSame( 'Recursos Humanos', $view['from'] );
		self::assertSame( 'forwarded', $view['reason'] );
		self::assertTrue( $view['tomorrow'] );
		self::assertSame( $resume, $view['resume'], 'Its page asks again when Finance opens.' );
		self::assertSame( $resume - ( self::NOW + 30 ), $view['resume_in'], 'And it is told how long that is, so the phone counts on its own clock (#707).' );
		self::assertSame( wp_date( (string) get_option( 'time_format' ), $resume ), $view['opens'] );

		// Tuesday at 08:30, the follow link still answers, and the ticket waits as any other.
		$next = $this->view( $issued['token'], $resume + 1800 );
		self::assertSame( 'RH 001', $next['code'] );
		self::assertSame( '', $next['reason'] );
		self::assertFalse( $next['tomorrow'] );
		self::assertSame( 0, $next['resume'] );
		self::assertSame( 0, $next['resume_in'] );
		self::assertSame( 'Recursos Humanos', $next['from'], 'Where it came from stays while it waits.' );

		// Called at a Finance desk, the page shows the call, not the move.
		$finance = Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		self::assertIsInt( $finance );
		self::assertTrue( Desks::setQueues( $finance, array( $this->finance ) ) );
		$user = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $user, $finance, $resume + 1800 ) );
		self::assertIsArray( TicketService::callNext( $finance, $user, $resume + 1810 ) );
		$called = $this->view( $issued['token'], $resume + 1820 );
		self::assertSame( 'Finance', $called['sector'] );
		self::assertSame( '', $called['from'], 'A called ticket is no longer on its way.' );
	}

	public function test_a_ticket_carried_at_closing_says_so_and_names_its_day(): void {
		$issued = $this->issue();
		$id     = (int) $issued['ticket']['id'];
		$this->move(
			$id,
			array(
				'day'          => self::TUESDAY,
				'carried_from' => '2026-12-07',
			)
		);
		$view = $this->view( $issued['token'], self::NOW + 30 );
		self::assertSame( 'closed', $view['reason'] );
		self::assertTrue( $view['tomorrow'] );
		self::assertSame( '', $view['from'], 'Never forwarded, it came from nowhere.' );
		self::assertSame( (int) strtotime( self::TUESDAY . ' 08:00:00' ), $view['resume'], 'A queue on the location\'s hours opens with the location.' );

		$this->move( $id, array( 'day' => self::WEDNESDAY ) );
		$later = $this->view( $issued['token'], self::NOW + 30 );
		self::assertFalse( $later['tomorrow'], 'Two days on is a date, not tomorrow.' );
		self::assertSame( (int) strtotime( self::WEDNESDAY . ' 08:00:00' ), $later['resume'] );
	}

	public function test_the_follow_etag_moves_with_the_sector_and_the_pause(): void {
		$issued = $this->issue();
		$ticket = Tickets::find( (int) $issued['ticket']['id'] );
		self::assertIsArray( $ticket );
		$before = View::etag( $ticket, self::NOW );
		self::assertTrue( Queues::update( $this->hr, array( 'place' => 'Annex' ) ) );
		self::assertNotSame( $before, View::etag( $ticket, self::NOW ), 'A new place reaches the page.' );

		$this->move(
			(int) $ticket['id'],
			array(
				'day'          => self::TUESDAY,
				'carried_from' => '2026-12-07',
			)
		);
		$carried = Tickets::find( (int) $ticket['id'] );
		self::assertIsArray( $carried );
		self::assertNotSame(
			View::etag( $carried, self::NOW ),
			View::etag( $carried, (int) strtotime( self::TUESDAY . ' 08:30:00' ) ),
			'The page learns its day began.'
		);
	}

	public function test_the_console_groups_the_forward_by_sector(): void {
		Queues::insert( array( 'location_id' => $this->location, 'name' => 'Archive' ) );
		$desk  = $this->desk();
		$state = State::forUser( $desk['user'], self::NOW );
		self::assertSame(
			array(
				array(
					'id'    => $this->leave,
					'name'  => 'Leave',
					'queue' => $this->hr,
				),
				array(
					'id'    => $this->payment,
					'name'  => 'Payment',
					'queue' => $this->finance,
				),
			),
			$state['services']
		);
		self::assertSame(
			array(
				array(
					'id'    => $this->hr,
					'name'  => 'Recursos Humanos',
					'place' => 'Ground floor, room 2',
				),
				array(
					'id'    => $this->finance,
					'name'  => 'Finance',
					'place' => '2nd floor, room 204',
				),
			),
			$state['sectors'],
			'A queue with no service to forward to is no choice.'
		);

		self::assertTrue( Services::update( $this->payment, array( 'active' => false ) ) );
		self::assertSame( array(), State::forUser( $desk['user'], self::NOW )['sectors'], 'One sector is no group.' );
	}
}
