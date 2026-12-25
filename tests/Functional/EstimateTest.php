<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * The wait: who is ahead, the mean it is worked out from, and the desks it
 * is shared by.
 *
 * @covers \WaitCast\Queue\Estimate
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketFigures
 */
final class EstimateTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07 10:00 UTC; the test site runs on UTC.
	 */
	private const NOW = 1796637600;

	private const TODAY = '2026-12-07';

	private int $location;
	private int $queue;
	private int $service;
	private int $other;
	private int $number = 0;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->other    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'B' ) );
	}

	/**
	 * The service as the estimate reads it.
	 *
	 * @param int|null $service Service id.
	 * @return array{id: int, location_id: int, queue_id: int}
	 */
	private function service( ?int $service = null ): array {
		return array(
			'id'          => $service ?? $this->service,
			'location_id' => $this->location,
			'queue_id'    => $this->queue,
		);
	}

	/**
	 * A ticket row.
	 *
	 * @param array<string, mixed> $columns Columns to override.
	 */
	private function ticket( array $columns = array() ): int {
		++$this->number;
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => $this->location,
				'queue_id'       => $this->queue,
				'service_id'     => $this->service,
				'day'            => self::TODAY,
				'number'         => $this->number,
				'code'           => 'A' . $this->number,
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => 'v1:fake',
				'name_hash'      => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-estimate-' . $this->number ),
				'issued_at'      => self::NOW - 600 + $this->number,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * Finished tickets of a service on a day, each served in `$seconds`.
	 *
	 * @param int    $count   How many.
	 * @param int    $seconds Service time of each.
	 * @param int    $service Service id.
	 * @param string $day     The day.
	 */
	private function served( int $count, int $seconds, int $service, string $day = self::TODAY ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$this->ticket(
				array(
					'service_id'  => $service,
					'day'         => $day,
					'status'      => TicketService::STATUS_FINISHED,
					'called_at'   => 1000,
					'finished_at' => 1000 + $seconds,
				)
			);
		}
	}

	/**
	 * A row of daily figures.
	 *
	 * @param string $day     The day.
	 * @param int    $service Service id.
	 * @param int    $count   Finished tickets.
	 * @param int    $seconds Their total service time.
	 */
	private function figures( string $day, int $service, int $count, int $seconds ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( Schema::DAILY_STATS ),
			array(
				'day'             => $day,
				'location_id'     => $this->location,
				'service_id'      => $service,
				'service_count'   => $count,
				'service_seconds' => $seconds,
			)
		);
	}

	/**
	 * Waiting tickets, general unless said.
	 *
	 * @param int    $count How many.
	 * @param string $type  Type.
	 */
	private function waiting( int $count, string $type = TicketService::TYPE_GENERAL ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$this->ticket( array( 'type' => $type ) );
		}
	}

	public function test_nobody_ahead_is_no_wait_even_without_a_mean(): void {
		self::assertSame( array( 'ahead' => 0, 'minutes' => 0 ), Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW ) );
	}

	public function test_without_a_day_with_enough_service_there_is_no_estimate(): void {
		$this->waiting( 2 );
		$this->served( 2, 300, $this->service );
		$this->figures( '2026-12-04', $this->service, 2, 600 );
		self::assertSame( array( 'ahead' => 2, 'minutes' => null ), Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW ) );
	}

	public function test_the_days_mean_counts_from_three_finished_tickets(): void {
		$this->served( 3, 240, $this->service );
		$this->waiting( 3 );
		// 3 ahead × 240 s ÷ 1 desk = 12 min.
		self::assertSame( array( 'ahead' => 3, 'minutes' => 12 ), Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW ) );
	}

	public function test_the_larger_of_the_service_and_location_means_is_used(): void {
		$this->served( 3, 120, $this->service );
		$this->served( 3, 600, $this->other );
		// Location: 6 tickets, 2160 s, 360 s each; the service's own is 120 s.
		self::assertSame( 360.0, Estimate::meanSeconds( $this->location, $this->service, self::TODAY ) );
		$this->waiting( 1 );
		self::assertSame( 6, Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW )['minutes'] );
	}

	public function test_a_short_day_falls_back_to_the_last_day_with_service(): void {
		$this->served( 2, 60, $this->service );
		$this->figures( '2026-11-30', $this->service, 4, 4 * 900 );
		$this->figures( '2026-12-04', $this->service, 3, 3 * 300 );
		$this->figures( '2026-12-05', $this->service, 2, 2 * 50 );
		$this->figures( self::TODAY, $this->service, 10, 10 );
		self::assertSame( 300.0, Estimate::meanSeconds( $this->location, $this->service, self::TODAY ), 'The last earlier day with three or more, never today’s row or a short day.' );
	}

	public function test_the_location_mean_sums_every_service_of_a_past_day(): void {
		$this->figures( '2026-12-04', $this->service, 1, 100 );
		$this->figures( '2026-12-04', $this->other, 2, 2 * 700 );
		// The location reached three that day (1500 s ÷ 3), the service did not.
		self::assertSame( 500.0, Estimate::meanSeconds( $this->location, $this->service, self::TODAY ) );
	}

	public function test_under_always_a_priority_ticket_counts_only_priority_tickets_ahead(): void {
		$this->waiting( 3 );
		$this->waiting( 1, TicketService::TYPE_PRIORITY );
		$this->ticket( array( 'forwarded' => 1 ) );
		$this->ticket( array( 'status' => TicketService::STATUS_CALLED ) );
		$this->ticket( array( 'day' => '2026-12-04' ) );

		self::assertSame( 5, Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW )['ahead'] );
		self::assertSame( 1, Estimate::wait( $this->service(), TicketService::TYPE_PRIORITY, self::NOW )['ahead'], 'A forwarded general ticket does not pass a priority one.' );
	}

	public function test_an_issued_ticket_counts_only_who_came_before_it(): void {
		$this->waiting( 2 );
		$mine = $this->ticket();
		$this->waiting( 1 );
		self::assertSame( 2, Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW, $mine )['ahead'] );
	}

	public function test_the_wait_is_shared_by_the_open_desks_that_may_call_it(): void {
		$annex = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Annex' ) );
		$desk  = static fn( array $columns ): int => (int) Desks::insert( $columns + array( 'label' => 'Desk', 'is_open' => true, 'opened_at' => self::NOW - 60 ) );

		self::assertSame( 1, Estimate::desks( $this->service(), TicketService::TYPE_GENERAL, self::NOW ), 'At least one, before any desk opens.' );

		$desk( array( 'location_id' => $this->location ) );
		$desk( array( 'location_id' => $this->location ) );
		$desk( array( 'location_id' => $this->location, 'is_open' => false ) );
		$desk( array( 'location_id' => $this->location, 'opened_at' => self::NOW - DAY_IN_SECONDS ) );
		Desks::setModes(
			$desk( array( 'location_id' => $this->location ) ),
			array(
				$this->service => Desks::MODE_PRIORITY,
				$this->other   => Desks::MODE_PRIORITY,
			)
		);
		Desks::setModes( $desk( array( 'location_id' => $this->location ) ), array( $this->service => Desks::MODE_NONE ) );
		$elsewhere = $desk( array( 'location_id' => $this->location ) );
		Desks::setQueues( $elsewhere, array( $annex ) );

		self::assertSame( 2, Estimate::desks( $this->service(), TicketService::TYPE_GENERAL, self::NOW ), 'A desk left open yesterday is a shift nobody ended (#209).' );
		self::assertSame( 3, Estimate::desks( $this->service(), TicketService::TYPE_PRIORITY, self::NOW ) );
		self::assertSame( 3, Estimate::desks( $this->service( $this->other ), TicketService::TYPE_GENERAL, self::NOW ) );

		$this->served( 3, 600, $this->service );
		$this->waiting( 3 );
		// 3 ahead × 600 s ÷ 2 desks = 15 min.
		self::assertSame( 15, Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW )['minutes'] );
	}

	public function test_minutes_round_up(): void {
		$this->served( 3, 61, $this->service );
		$this->waiting( 1 );
		self::assertSame( 2, Estimate::wait( $this->service(), TicketService::TYPE_GENERAL, self::NOW )['minutes'] );
	}
}
