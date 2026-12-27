<?php
/**
 * The estimate at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the estimate (#953) answers at its edges: the places of a queue
 * played from today's calls under a ratio, each restart after a priority
 * call included; a returned ticket counting only who still waits ahead; a
 * priority ticket counting by its own level; a returned ticket that does
 * not wait behind another counting before it; the open desks of the
 * location that call its queue, from the start of its day; and a
 * service's own mean from the daily figures.
 *
 * @covers \WaitCast\Queue\Estimate
 */
final class EstimateRulesTest extends WP_UnitTestCase {

	private const DAY = '2026-12-07';

	private int $location;
	private int $queue;
	private int $service;
	private int $number = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( PriorityTiers::OPTION );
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
	}

	/**
	 * Call by ratio 2 at the location.
	 */
	private function ratio(): void {
		CallOrder::saveOwn( $this->location, array( 'priority' => CallOrder::PRIORITY_RATIO ) + CallOrder::general() );
	}

	/**
	 * Store a ticket.
	 *
	 * @param array<string, mixed> $columns Columns to set.
	 * @return int Its id.
	 */
	private function ticket( array $columns = array() ): int {
		++$this->number;
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => $this->location,
				'queue_id'       => $this->queue,
				'service_id'     => $this->service,
				'day'            => self::DAY,
				'number'         => $this->number,
				'code'           => sprintf( 'A%03d', $this->number ),
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $this->number ),
				'issued_at'      => 1000 + $this->number,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * Two general tickets called today, so the ratio's counter stands at 2.
	 */
	private function twoGeneralCalls(): void {
		foreach ( array( 1, 2 ) as $i ) {
			$this->ticket(
				array(
					'status'    => TicketService::STATUS_FINISHED,
					'called_at' => 900 + $i,
				)
			);
		}
	}

	/**
	 * A priority ticket.
	 *
	 * @param array<string, mixed> $columns Other columns.
	 */
	private function priority( array $columns = array() ): int {
		return $this->ticket( $columns + array( 'type' => TicketService::TYPE_PRIORITY ) );
	}

	public function test_the_places_start_from_no_call_today(): void {
		$this->ratio();
		$first  = $this->ticket();
		$second = $this->ticket();
		$third  = $this->ticket();
		$level  = $this->priority();
		$places = Estimate::places( $this->location, $this->queue, self::DAY );
		self::assertSame( 0, $places[ $first ] );
		self::assertSame( 1, $places[ $second ] );
		self::assertSame( 3, $places[ $third ], 'One priority call comes after two general ones.' );
		self::assertSame( 2, $places[ $level ] );
	}

	public function test_the_places_count_today_s_calls_and_restart_after_each_priority_one(): void {
		$this->ratio();
		$this->twoGeneralCalls();
		$p1     = $this->priority();
		$p2     = $this->priority();
		$g1     = $this->ticket();
		$g2     = $this->ticket();
		$g3     = $this->ticket();
		$places = Estimate::places( $this->location, $this->queue, self::DAY );
		self::assertSame( 0, $places[ $p1 ] );
		self::assertSame( 1, $places[ $g1 ] );
		self::assertSame( 2, $places[ $g2 ] );
		self::assertSame( 4, $places[ $g3 ] );
		self::assertSame( 3, $places[ $p2 ] );
	}

	public function test_a_second_priority_call_waits_for_two_general_ones(): void {
		$this->ratio();
		$this->twoGeneralCalls();
		$this->priority();
		$this->priority();
		$this->ticket();
		$mine   = $this->ticket();
		$places = Estimate::places( $this->location, $this->queue, self::DAY );
		self::assertSame( 2, $places[ $mine ] );
	}

	public function test_a_returned_ticket_counts_only_who_still_waits_ahead(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$ahead = $this->ticket();
		$back  = $this->ticket(
			array(
				'returned_at'   => 2000,
				'return_behind' => $ahead . ',999999',
			)
		);
		self::assertSame( 1, Estimate::places( $this->location, $this->queue, self::DAY )[ $back ] );
	}

	public function test_a_returned_ticket_not_waiting_behind_a_ticket_is_ahead_of_it(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$this->ticket();
		$this->ticket( array( 'returned_at' => 2000 ) );
		$mine = $this->ticket();
		self::assertSame( 2, Estimate::places( $this->location, $this->queue, self::DAY )[ $mine ] );
	}

	public function test_a_priority_ticket_counts_by_its_own_level(): void {
		$tiers = PriorityTiers::ids();
		$this->priority( array( 'tier' => $tiers[1] ) );
		$high = $this->priority( array( 'tier' => $tiers[0] ) );
		self::assertSame( 0, Estimate::places( $this->location, $this->queue, self::DAY )[ $high ] );
	}

	/**
	 * Open a desk of a location at a moment.
	 *
	 * @param int $location The location.
	 * @param int $at       When it opened.
	 */
	private static function desk( int $location, int $at ): int {
		$id = Desks::insert(
				array(
					'location_id' => $location,
					'label'       => 'Desk',
					'is_open'     => true,
					'opened_by'   => 1,
					'opened_at'   => $at,
				)
		);
		self::assertIsInt( $id );
		return $id;
	}

	public function test_the_open_desks_are_the_location_s_from_the_start_of_its_day(): void {
		$now     = time();
		$since   = LocationDay::start( $this->location, LocationDay::day( $this->location, $now ) );
		$service = array(
			'id'          => $this->service,
			'location_id' => $this->location,
			'queue_id'    => $this->queue,
		);
		$elsewhere = self::desk( $this->location, $since );
		$queue     = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Annex queue',
			)
		);
		self::assertTrue( Desks::setQueues( $elsewhere, array( $queue ) ) );
		self::desk( $this->location, $since - 1 );
		self::desk( $this->location, $since );
		self::desk( $this->location, $since );
		self::desk( (int) Locations::insert( array( 'name' => 'Annex' ) ), $since );
		self::assertSame( 2, Estimate::desks( $service, TicketService::TYPE_GENERAL, $now ) );
	}

	public function test_a_service_s_mean_comes_from_its_own_figures(): void {
		global $wpdb;
		$other = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Records',
			)
		);
		foreach ( array( $this->service => 1500, $other => 300 ) as $service => $seconds ) {
			$wpdb->insert(
				Schema::table( Schema::DAILY_STATS ),
				array(
					'day'             => '2026-12-04',
					'location_id'     => $this->location,
					'service_id'      => $service,
					'service_seconds' => $seconds,
					'service_count'   => 3,
				)
			);
		}
		self::assertSame( 500.0, (float) Estimate::meanSeconds( $this->location, $this->service, self::DAY ) );
	}
}
