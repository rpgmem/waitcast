<?php
/**
 * The ticket figures at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketFigures;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the ticket figures (#957) answer at their edges: a service's own
 * service time, read as integers; and the waits and wait-target marks of
 * every queue asked for, the oldest wait read as an integer.
 *
 * @covers \WaitCast\Queue\TicketFigures
 */
final class TicketFiguresRulesTest extends WP_UnitTestCase {

	private const DAY = '2026-12-07';

	private int $location;
	private int $number = 0;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * A queue of the location with one service.
	 *
	 * @param string $name Its name.
	 * @return array{0: int, 1: int} The queue and the service.
	 */
	private function queue( string $name ): array {
		$queue   = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => $name,
			)
		);
		$service = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => $name,
			)
		);
		return array( $queue, $service );
	}

	/**
	 * Store a ticket.
	 *
	 * @param int                  $queue   Its queue.
	 * @param int                  $service Its service.
	 * @param array<string, mixed> $columns Other columns.
	 */
	private function ticket( int $queue, int $service, array $columns = array() ): void {
		++$this->number;
		self::assertGreaterThan(
			0,
			Tickets::insert(
				$columns + array(
					'location_id'    => $this->location,
					'queue_id'       => $queue,
					'service_id'     => $service,
					'day'            => self::DAY,
					'number'         => $this->number,
					'code'           => sprintf( 'A%03d', $this->number ),
					'type'           => TicketService::TYPE_GENERAL,
					'status'         => TicketService::STATUS_ISSUED,
					'name_encrypted' => '',
					'source'         => TicketService::SOURCE_ISSUER,
					'token_hash'     => hash( 'sha256', 'fake-token-' . $this->number ),
					'issued_at'      => 1000,
				)
			)
		);
	}

	public function test_a_service_s_time_is_its_own_in_integers(): void {
		list( $q1, $s1 ) = $this->queue( 'Enrolment' );
		list( $q2, $s2 ) = $this->queue( 'Records' );
		$finished        = array(
			'status'      => TicketService::STATUS_FINISHED,
			'called_at'   => 1100,
			'finished_at' => 1400,
		);
		$this->ticket( $q1, $s1, $finished );
		$this->ticket( $q2, $s2, $finished );
		self::assertSame(
			array(
				'seconds' => 300,
				'count'   => 1,
			),
			TicketFigures::serviceTime( $this->location, self::DAY, $s1 )
		);
		self::assertSame( 600, TicketFigures::serviceTime( $this->location, self::DAY )['seconds'] );
	}

	public function test_every_queue_asked_for_has_its_waits_and_marks(): void {
		list( $q1, $s1 ) = $this->queue( 'Enrolment' );
		list( $q2, $s2 ) = $this->queue( 'Records' );
		$this->ticket( $q1, $s1 );
		$this->ticket( $q2, $s2, array( 'issued_at' => 1200 ) );
		$waits = TicketFigures::queueWaits( array( $q1, $q2 ), self::DAY );
		self::assertSame(
			array(
				'waiting'  => 1,
				'priority' => 0,
				'oldest'   => 1200,
			),
			$waits[ $q2 ]
		);
		self::assertSame( array( $q1, $q2 ), array_keys( $waits ) );

		$marks = TicketFigures::targetWaits( array( $q1, $q2 ), self::DAY, 1000 + 3600, 10 );
		self::assertSame( array( $q1, $q2 ), array_keys( $marks ) );
	}
}
