<?php
/**
 * A panel's board at its edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionMethod;
use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What a panel's board (#836) shows at its edges: the day's mean wait as
 * whole minutes and never below one, a call that is exactly a minute old, a
 * call's key, no next tickets when the panel asks for none, the sector named
 * from its own location, and the version of the names it shows.
 *
 * @covers \WaitCast\Panel\Board
 */
final class BoardRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;

	/**
	 * The tickets issued so far, so each carries a name of its own.
	 */
	private int $issued = 0;

	/**
	 * A different person for each ticket.
	 */
	private const NAMES = array( 'Ana Souza', 'Bruno Lima', 'Carla Dias', 'Davi Rocha', 'Eva Nunes', 'Fabio Reis', 'Gina Prado', 'Hugo Melo', 'Iris Costa', 'Joao Paz', 'Kate Lobo', 'Luis Cruz' );

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main', 'code' => 'AA' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
	}

	/**
	 * Issue a ticket, and call it after a wait.
	 *
	 * @param int      $service The service.
	 * @param int|null $wait    Seconds until it is called, or null to leave it waiting.
	 * @return array<string, mixed> The ticket as issued.
	 */
	private function ticket( int $service, ?int $wait ): array {
		global $wpdb;
		$ticket = TicketService::issue( $service, TicketService::TYPE_GENERAL, self::NAMES[ $this->issued++ ], TicketService::SOURCE_ISSUER );
		self::assertIsArray( $ticket, $ticket instanceof \WP_Error ? $ticket->get_error_message() : '' );
		$ticket = $ticket['ticket'];
		if ( null !== $wait ) {
			$wpdb->update(
				Schema::table( Schema::TICKETS ),
				array(
					'called_at' => (int) $ticket['issued_at'] + $wait,
					'status'    => 'called',
				),
				array( 'id' => (int) $ticket['id'] )
			);
		}
		return $ticket;
	}

	/**
	 * A panel of the location.
	 *
	 * @param array<string, mixed> $settings Its settings.
	 * @return array<string, mixed>
	 */
	private function panel( array $settings = array() ): array {
		return array(
			'id'          => 99,
			'location_id' => $this->location,
			'settings'    => (string) wp_json_encode( $settings ),
		);
	}

	/**
	 * Call a private method of the board.
	 *
	 * @param string       $name The method.
	 * @param array<mixed> $args Its arguments.
	 */
	private static function call( string $name, array $args ): mixed {
		$method = new ReflectionMethod( Board::class, $name );
		return $method->invokeArgs( null, $args );
	}

	public function test_the_mean_wait_is_whole_minutes_rounded_and_never_below_one(): void {
		$day = '';
		foreach ( array( 80, 80 ) as $wait ) {
			$day = (string) $this->ticket( $this->service, $wait )['day'];
		}
		self::assertNull( Board::figures( $this->location, $day )['wait'], 'Fewer than three waits say nothing.' );

		$this->ticket( $this->service, 80 );
		self::assertSame( 1, Board::figures( $this->location, $day )['wait'], 'A minute and a third is one minute.' );

		$other   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue   = (int) Queues::insert( array( 'location_id' => $other, 'name' => 'Main' ) );
		$service = (int) Services::insert( array( 'location_id' => $other, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		foreach ( array( 90, 90, 90 ) as $wait ) {
			$this->ticket( $service, $wait );
		}
		self::assertSame( 2, Board::figures( $other, $day )['wait'], 'A minute and a half is two.' );

		$third   = (int) Locations::insert( array( 'name' => 'Desk' ) );
		$queue   = (int) Queues::insert( array( 'location_id' => $third, 'name' => 'Main' ) );
		$service = (int) Services::insert( array( 'location_id' => $third, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		foreach ( array( 10, 10, 10 ) as $wait ) {
			$this->ticket( $service, $wait );
		}
		self::assertSame( 1, Board::figures( $third, $day )['wait'], 'Seconds read as a minute.' );
	}

	public function test_a_call_a_minute_old_is_still_recent_and_its_key_names_its_last_call(): void {
		$ticket                = $this->ticket( $this->service, null );
		$ticket['called_at']   = 1000;
		$ticket['recalled_at'] = 1200;
		$ticket['desk_id']     = null;
		$shows                 = array(
			'service' => true,
			'place'   => false,
		);

		$recent = self::call( 'recent', array( array( $ticket ), 1200 + Board::RECENT_CALLS, false, false, false, $shows ) );
		self::assertCount( 1, $recent, 'Exactly a minute after its last call.' );
		self::assertSame( $ticket['id'] . '-1200', $recent[0]['key'] );
		self::assertSame( array(), self::call( 'recent', array( array( $ticket ), 1201 + Board::RECENT_CALLS, false, false, false, $shows ) ) );
	}

	public function test_a_panel_that_asks_for_no_next_tickets_shows_none_and_the_day_it_was_asked(): void {
		$this->ticket( $this->service, null );
		$view = Board::view( $this->panel( array( 'next_count' => 0 ) ), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( (string) wp_date( 'Y-m-d' ), $view['day'] );
		self::assertSame( array(), $view['next'] );
		self::assertSame( 1, $view['more'] );
	}

	public function test_the_sector_is_named_from_the_ticket_s_own_location(): void {
		Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) );
		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Elsewhere', 'code' => 'BB' ) );
		$second  = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Records', 'code' => 'BB' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $second, 'name' => 'Records' ) );
		$this->ticket( $service, 5 );

		$view = Board::view( $this->panel(), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( 'Records', $view['calls'][0]['sector'] ?? null );
	}

	public function test_the_names_version_follows_this_location_and_who_has_which_name(): void {
		$other = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'card_color' => '#00aa00' ) );
		Services::update( $this->service, array( 'card_color' => '#aa0000' ) );
		$second = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Side', 'code' => 'BB', 'place' => 'Room 2' ) );
		Queues::update( $this->queue, array( 'place' => 'Room 1' ) );
		$before = Board::namesVersion( $this->location );

		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue     = (int) Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Main' ) );
		Services::insert( array( 'location_id' => $elsewhere, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		self::assertSame( $before, Board::namesVersion( $this->location ), 'Another location changes nothing.' );

		Services::update( $this->service, array( 'name' => 'Records', 'card_color' => '#00aa00' ) );
		Services::update( $other, array( 'name' => 'Enrolment', 'card_color' => '#aa0000' ) );
		$swapped = Board::namesVersion( $this->location );
		self::assertNotSame( $before, $swapped, 'Two services trading names and colours.' );

		Queues::update( $this->queue, array( 'code' => 'CC' ) );
		Queues::update( $second, array( 'name' => 'Main', 'code' => 'AA', 'place' => 'Room 1' ) );
		Queues::update( $this->queue, array( 'name' => 'Side', 'code' => 'BB', 'place' => 'Room 2' ) );
		self::assertNotSame( $swapped, Board::namesVersion( $this->location ), 'Two queues trading names, codes and places.' );
	}
}
