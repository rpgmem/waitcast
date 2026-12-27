<?php
/**
 * The tickets table at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the tickets table (#941) answers at its edges: a flag written as
 * false by an insert or a claim; a refused insert or carry kept quiet and
 * the error setting restored; no query without a queue; the waiting list's types; each priority
 * ticket counted once in its level, however its tier was written; the
 * filters together; a carry marking every board only when it moved; the
 * pending count of one location; and the stamp in milliseconds.
 *
 * @covers \WaitCast\Queue\Tickets
 */
final class TicketsRulesTest extends WP_UnitTestCase {

	private const DAY = '2026-12-07';

	private int $location;
	private int $queue;
	private int $service;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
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
		$this->other    = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Records',
			)
		);
		( new \ReflectionProperty( Signal::class, 'marked' ) )->setValue( null, array() );
	}

	/**
	 * A ticket row.
	 *
	 * @param string               $code    Its code.
	 * @param array<string, mixed> $columns Columns to set.
	 * @return array<string, int|string|null>
	 */
	private function row( string $code, array $columns = array() ): array {
		return $columns + array(
			'location_id'    => $this->location,
			'queue_id'       => $this->queue,
			'service_id'     => $this->service,
			'day'            => self::DAY,
			'number'         => (int) substr( $code, 1 ),
			'code'           => $code,
			'type'           => TicketService::TYPE_GENERAL,
			'status'         => TicketService::STATUS_ISSUED,
			'name_encrypted' => '',
			'source'         => TicketService::SOURCE_ISSUER,
			'token_hash'     => hash( 'sha256', 'fake-token-' . $code ),
			'issued_at'      => 1000,
		);
	}

	/**
	 * Insert a ticket.
	 *
	 * @param string               $code    Its code.
	 * @param array<string, mixed> $columns Columns to set.
	 */
	private function ticket( string $code, array $columns = array() ): int {
		$id = Tickets::insert( $this->row( $code, $columns ) );
		self::assertGreaterThan( 0, $id, $code );
		return $id;
	}

	/**
	 * The locations marked changed, or true for every one.
	 *
	 * @return array<int, true>|true
	 */
	private function marked(): array|bool {
		return ( new \ReflectionProperty( Signal::class, 'marked' ) )->getValue()[ Signal::BOARD ] ?? array();
	}

	public function test_a_flag_written_as_false_by_an_insert_or_a_claim_is_a_number(): void {
		$id = $this->ticket( 'A001', array( 'forwarded' => false ) );
		self::assertFalse( Tickets::find( $id )['forwarded'] ?? null );
		self::assertTrue(
			Tickets::claim(
				$id,
				TicketService::STATUS_ISSUED,
				array(
					'status'    => TicketService::STATUS_CALLED,
					'near_sent' => false,
				)
			)
		);
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( $id )['status'] ?? null );
	}

	public function test_a_refused_insert_or_carry_is_quiet_and_restores_the_error_setting(): void {
		global $wpdb;
		$this->ticket( 'A001' );
		$wait = $this->ticket( 'A002', array( 'day' => '2026-12-06' ) );
		$was  = $wpdb->suppress_errors( false );
		ob_start();
		$refused = Tickets::insert( $this->row( 'A001', array( 'token_hash' => hash( 'sha256', 'fake-other' ) ) ) );
		self::assertFalse( $wpdb->suppress_errors );
		$carried = Tickets::carry( $wait, '2026-12-06', self::DAY, 2000, 1, 'A001' );
		self::assertFalse( $wpdb->suppress_errors );
		$printed = (string) ob_get_clean();
		$wpdb->suppress_errors( $was );
		self::assertSame( 0, $refused );
		self::assertNull( $carried );
		self::assertSame( '', $printed );
	}

	public function test_no_queue_asks_the_database_nothing(): void {
		global $wpdb;
		$asks = array(
			static fn(): mixed => Tickets::waitingIn( array(), self::DAY ),
			static fn(): mixed => Tickets::generalCallsSincePriority( array(), self::DAY ),
			static fn(): mixed => Tickets::waitingFor( array(), self::DAY, array() )['total'],
			static fn(): mixed => Tickets::inOrder( array() ),
		);
		foreach ( $asks as $n => $ask ) {
			$wpdb->last_error = '';
			$wpdb->last_query = '';
			self::assertSame( 2 === $n ? 0 : array(), $ask() );
			self::assertSame( '', $wpdb->last_error, "Ask {$n}" );
			self::assertStringNotContainsString( 'waitcast_tickets', $wpdb->last_query, "Ask {$n}" );
		}
	}

	public function test_the_waiting_list_is_typed(): void {
		$id = $this->ticket( 'A001', array( 'returned_at' => 1500 ) );
		self::assertSame(
			array(
				array(
					'id'          => $id,
					'queue_id'    => $this->queue,
					'service_id'  => $this->service,
					'type'        => TicketService::TYPE_GENERAL,
					'tier'        => '',
					'issued_at'   => 1000,
					'forwarded'   => false,
					'returned_at' => 1500,
					'absent_desk' => null,
					'behind'      => array(),
				),
			),
			Tickets::waitingIn( array( $this->queue ), self::DAY )
		);
	}

	public function test_each_priority_ticket_counts_once_in_its_level_however_its_tier_was_written(): void {
		$tiers = PriorityTiers::ids();
		self::assertGreaterThanOrEqual( 2, count( $tiers ) );
		$default = PriorityTiers::resolve( 'fake-gone' )['id'];
		$this->ticket(
			'P001',
			array(
				'type' => TicketService::TYPE_PRIORITY,
				'tier' => $default,
			)
		);
		$this->ticket(
			'P002',
			array(
				'type' => TicketService::TYPE_PRIORITY,
				'tier' => 'fake-gone',
			)
		);
		$other = $tiers[0] === $default ? $tiers[1] : $tiers[0];
		$this->ticket(
			'P003',
			array(
				'type' => TicketService::TYPE_PRIORITY,
				'tier' => $other,
			)
		);
		$this->ticket( 'A004' );
		$count = Tickets::waitingFor( array( $this->queue ), self::DAY, array() );
		self::assertSame( 4, $count['total'] );
		self::assertSame( 3, $count['priority'] );
		self::assertSame( 2, $count['tiers'][ $default ] );
		self::assertSame( 1, $count['tiers'][ $other ] );
	}

	public function test_the_filters_narrow_together(): void {
		$this->ticket( 'A001' );
		$this->ticket( 'A002', array( 'service_id' => $this->other ) );
		$this->ticket(
			'P003',
			array(
				'type'       => TicketService::TYPE_PRIORITY,
				'service_id' => $this->other,
			)
		);
		$queues = array( $this->queue );
		self::assertSame( 2, Tickets::waitingFor( $queues, self::DAY, array( 'type' => TicketService::TYPE_GENERAL ) )['total'] );
		self::assertSame(
			1,
			Tickets::waitingFor(
				$queues,
				self::DAY,
				array(
					'type'       => TicketService::TYPE_GENERAL,
					'service_id' => $this->other,
				)
			)['total']
		);
		self::assertSame(
			1,
			Tickets::waitingFor(
				$queues,
				self::DAY,
				array(
					'type'  => TicketService::TYPE_GENERAL,
					'modes' => array( $this->other => Desks::MODE_NONE ),
				)
			)['total']
		);
	}

	public function test_a_carry_marks_every_board_only_when_it_moved(): void {
		$wait = $this->ticket( 'A001', array( 'day' => '2026-12-06' ) );
		( new \ReflectionProperty( Signal::class, 'marked' ) )->setValue( null, array() );
		self::assertFalse( Tickets::carry( $wait, '2026-12-05', self::DAY, 2000, 1, 'A001' ) );
		self::assertSame( array(), $this->marked() );
		self::assertTrue( Tickets::carry( $wait, '2026-12-06', self::DAY, 2000, 1, 'A001' ) );
		self::assertTrue( $this->marked() );
	}

	public function test_the_pending_count_of_one_location_leaves_the_others_out(): void {
		$this->ticket( 'A001' );
		$elsewhere = (int) Locations::insert( array( 'name' => 'Elsewhere' ) );
		$this->ticket( 'B001', array( 'location_id' => $elsewhere ) );
		self::assertSame( 1, Tickets::pending( $this->location ) );
		self::assertGreaterThan( Tickets::pending( $this->location ), Tickets::pending() );
	}

	public function test_the_stamp_is_the_moment_in_milliseconds(): void {
		$before = (int) floor( microtime( true ) * 1000 );
		$stamp  = Tickets::stamp();
		$after  = (int) floor( microtime( true ) * 1000 );
		self::assertGreaterThanOrEqual( $before, $stamp );
		self::assertLessThanOrEqual( $after, $stamp );
	}
}
