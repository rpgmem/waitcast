<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use DateTimeImmutable;
use WaitCast\Console\Pauses;
use WaitCast\Database\Schema;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Reports\Consolidation;
use WaitCast\Reports\WaitHistogram;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The daily job keeps, of every closed day, the figures per hour, per
 * operator and desk, and the pauses per reason, and the share within the
 * wait target (#206).
 *
 * @covers \WaitCast\Reports\Consolidation
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Reports\WaitHistogram
 */
final class ConsolidationTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC.
	 */
	private const NOW = 1796637600;

	/**
	 * The closed day the tests write.
	 */
	private const DAY = '2026-12-06';

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		delete_option( Settings::OPTION );
	}

	/**
	 * A moment of the closed day on the site's clock.
	 *
	 * @param string $time `H:i:s`.
	 */
	private function moment( string $time ): int {
		return ( new DateTimeImmutable( self::DAY . ' ' . $time, wp_timezone() ) )->getTimestamp();
	}

	/**
	 * A ticket row as it would stand at the end of its day.
	 *
	 * @param string               $status  The status.
	 * @param array<string, mixed> $columns Times and ids to override.
	 */
	private function ticket( string $status, array $columns = array() ): int {
		static $number = 0;
		++$number;
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => 1,
				'queue_id'       => 1,
				'service_id'     => 1,
				'day'            => self::DAY,
				'number'         => $number,
				'code'           => 'A' . $number,
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => $status,
				'name_encrypted' => 'v1:fake',
				'name_hash'      => str_repeat( 'a', 64 ),
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $number ),
				'issued_at'      => $this->moment( '09:00:00' ),
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * A service row with its own wait target.
	 *
	 * @param int $id      Its id.
	 * @param int $minutes Its target.
	 */
	private function service( int $id, int $minutes ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( Schema::SERVICES ),
			array(
				'id'          => $id,
				'location_id' => 1,
				'queue_id'    => 1,
				'name'        => 'Fake service',
				'wait_target' => $minutes,
			)
		);
	}

	/**
	 * Rows of a table for the closed day, ordered.
	 *
	 * @param string       $table   One of the Schema constants.
	 * @param list<string> $columns The columns to read.
	 * @param string       $order   The ORDER BY columns, fixed.
	 * @return list<array<string, string>>
	 */
	private function rows( string $table, array $columns, string $order ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column lists written by this test.
			$wpdb->prepare( 'SELECT ' . implode( ', ', $columns ) . ' FROM %i WHERE day = %s ORDER BY ' . $order, Schema::table( $table ), self::DAY ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public function test_the_share_within_target_follows_the_service_then_the_global_target(): void {
		$this->service( 5, 1 );
		$issued = $this->moment( '09:00:00' );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'service_id' => 5, 'called_at' => $issued + 50, 'finished_at' => $issued + 100 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'service_id' => 5, 'called_at' => $issued + 90, 'finished_at' => $issued + 100 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued + 120, 'finished_at' => $issued + 200 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued + 1000, 'finished_at' => $issued + 1100 ) );
		$this->ticket( TicketService::STATUS_ISSUED );

		DailyJob::run( self::NOW );

		$rows = $this->rows( Schema::DAILY_STATS, array( 'service_id', 'wait_count', 'within_target' ), 'service_id' );
		self::assertSame(
			array(
				array(
					'service_id'    => '1',
					'wait_count'    => '2',
					'within_target' => '1',
				),
				array(
					'service_id'    => '5',
					'wait_count'    => '2',
					'within_target' => '1',
				),
			),
			$rows,
			'Service 5 waits one minute; service 1, gone, follows the default of 15; a ticket never called is never within.'
		);

		Settings::update( array( 'wait_target' => 1 ) );
		DailyJob::run( self::NOW );

		self::assertSame( '0', $this->rows( Schema::DAILY_STATS, array( 'within_target' ), 'service_id' )[0]['within_target'], 'A day still in the table is counted with the target in force.' );
	}

	public function test_each_wait_is_counted_in_its_band_with_the_version_that_counted_it(): void {
		$issued = $this->moment( '09:00:00' );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued, 'finished_at' => $issued + 60 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued + 299, 'finished_at' => $issued + 400 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued + 300, 'finished_at' => $issued + 400 ) );
		$this->ticket( TicketService::STATUS_ABSENT, array( 'called_at' => $issued + 7200 ) );
		$this->ticket( TicketService::STATUS_UNATTENDED );
		$opening = $this->moment( '08:00:00' );
		$this->ticket(
			TicketService::STATUS_FINISHED,
			array(
				'issued_at'    => $opening - DAY_IN_SECONDS,
				'carried_from' => 1,
				'carried_at'   => $opening,
				'called_at'    => $opening + 600,
				'finished_at'  => $opening + 700,
			)
		);

		DailyJob::run( self::NOW );

		$row = $this->rows( Schema::DAILY_STATS, array_merge( array( 'wait_count', WaitHistogram::VERSION_COLUMN ), WaitHistogram::columns() ), 'service_id' )[0];
		self::assertSame( '5', $row['wait_count'] );
		self::assertSame( (string) WaitHistogram::VERSION, $row[ WaitHistogram::VERSION_COLUMN ] );
		self::assertSame(
			array( '2', '1', '1', '0', '0', '0', '0', '0', '0', '1' ),
			array_values( array_intersect_key( $row, array_flip( WaitHistogram::columns() ) ) ),
			'0 and 299 s fall under 5 minutes, 300 s opens the next band, a carried ticket waits 600 s from its opening and opens the third, two hours opens the last band, and a ticket never called is in no band.'
		);
	}

	public function test_forwards_count_by_the_service_left_the_one_reached_and_the_last_reason(): void {
		$issued = $this->moment( '09:00:00' );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'service_id' => 2, 'forwarded' => 1, 'forwarded_from' => 1, 'forward_reason' => 'doc', 'forward_reason_label' => 'Missing document', 'called_at' => $issued + 60, 'finished_at' => $issued + 120 ) );
		$this->ticket( TicketService::STATUS_ABSENT, array( 'service_id' => 2, 'forwarded' => 1, 'forwarded_from' => 1, 'forward_reason' => 'doc', 'forward_reason_label' => 'Missing document', 'called_at' => $issued + 60 ) );
		$this->ticket( TicketService::STATUS_ISSUED, array( 'service_id' => 2, 'forwarded' => 1, 'forwarded_from' => 1 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'service_id' => 3, 'forwarded' => 1, 'forwarded_from' => 2, 'forward_reason' => 'sign', 'forward_reason_label' => 'Signature', 'called_at' => $issued + 60, 'finished_at' => $issued + 120 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_at' => $issued + 60, 'finished_at' => $issued + 120 ) );

		DailyJob::run( self::NOW );

		self::assertSame(
			array(
				array( 'from_service_id' => '1', 'service_id' => '2', 'reason' => '', 'reason_label' => '', 'forwards' => '1' ),
				array( 'from_service_id' => '1', 'service_id' => '2', 'reason' => 'doc', 'reason_label' => 'Missing document', 'forwards' => '2' ),
				array( 'from_service_id' => '2', 'service_id' => '3', 'reason' => 'sign', 'reason_label' => 'Signature', 'forwards' => '1' ),
			),
			$this->rows( Schema::FORWARD_STATS, array( 'from_service_id', 'service_id', 'reason', 'reason_label', 'forwards' ), 'from_service_id, service_id, reason' ),
			'Whatever became of it, a forwarded ticket counts once; one never forwarded, not at all.'
		);

		DailyJob::run( self::NOW );
		self::assertCount( 3, $this->rows( Schema::FORWARD_STATS, array( 'reason' ), 'reason' ), 'A run again counts the day whole, never twice.' );
	}

	public function test_each_hour_of_issue_gets_its_own_row(): void {
		$this->ticket( TicketService::STATUS_FINISHED, array( 'issued_at' => $this->moment( '09:05:00' ), 'called_at' => $this->moment( '09:15:00' ), 'finished_at' => $this->moment( '09:20:00' ) ) );
		$this->ticket( TicketService::STATUS_ABSENT, array( 'issued_at' => $this->moment( '09:59:59' ), 'called_at' => $this->moment( '10:30:00' ) ) );
		$this->ticket( TicketService::STATUS_ISSUED, array( 'issued_at' => $this->moment( '14:00:00' ) ) );
		$this->ticket( TicketService::STATUS_ISSUED, array( 'issued_at' => $this->moment( '23:59:59' ) ) );

		DailyJob::run( self::NOW );

		self::assertSame(
			array(
				array(
					'hour'          => '9',
					'issued'        => '2',
					'served'        => '1',
					'absent'        => '1',
					'wait_seconds'  => '2401',
					'wait_count'    => '2',
					'within_target' => '1',
				),
				array(
					'hour'          => '14',
					'issued'        => '1',
					'served'        => '0',
					'absent'        => '0',
					'wait_seconds'  => '0',
					'wait_count'    => '0',
					'within_target' => '0',
				),
				array(
					'hour'          => '23',
					'issued'        => '1',
					'served'        => '0',
					'absent'        => '0',
					'wait_seconds'  => '0',
					'wait_count'    => '0',
					'within_target' => '0',
				),
			),
			$this->rows( Schema::HOURLY_STATS, array( 'hour', 'issued', 'served', 'absent', 'wait_seconds', 'wait_count', 'within_target' ), 'hour' )
		);
	}

	public function test_every_called_ticket_counts_for_its_operator_and_desk(): void {
		$issued = $this->moment( '09:00:00' );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_by' => 7, 'desk_id' => 3, 'called_at' => $issued + 60, 'finished_at' => $issued + 180 ) );
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_by' => 7, 'desk_id' => 3, 'called_at' => $issued + 60, 'finished_at' => $issued + 120 ) );
		$this->ticket( TicketService::STATUS_ABSENT, array( 'called_by' => 7, 'desk_id' => 3, 'called_at' => $issued + 60 ) );
		$this->ticket( TicketService::STATUS_CALLED, array( 'called_by' => 8, 'desk_id' => 4, 'called_at' => $issued + 60 ) );
		$this->ticket( TicketService::STATUS_ISSUED );

		DailyJob::run( self::NOW );

		self::assertSame(
			array(
				array(
					'user_id'         => '7',
					'desk_id'         => '3',
					'called'          => '3',
					'served'          => '2',
					'absent'          => '1',
					'service_seconds' => '180',
					'service_count'   => '2',
				),
				array(
					'user_id'         => '8',
					'desk_id'         => '4',
					'called'          => '1',
					'served'          => '0',
					'absent'          => '0',
					'service_seconds' => '0',
					'service_count'   => '0',
				),
			),
			$this->rows( Schema::OPERATOR_STATS, array( 'user_id', 'desk_id', 'called', 'served', 'absent', 'service_seconds', 'service_count' ), 'user_id' ),
			'A ticket left at a desk is called but neither served nor absent; one never called has no operator.'
		);
	}

	public function test_pauses_are_counted_per_reason_under_its_latest_name(): void {
		Pauses::start( 7, 1, 3, 'break', 'Break', $this->moment( '10:00:00' ) );
		Pauses::end( 7, $this->moment( '10:10:00' ) );
		Pauses::start( 7, 1, 3, 'break', 'Coffee', $this->moment( '15:00:00' ) );
		Pauses::end( 7, $this->moment( '15:05:00' ) );
		Pauses::start( 7, 1, 3, 'lunch', 'Lunch', $this->moment( '23:00:00' ) );

		$result = DailyJob::run( self::NOW );

		self::assertSame( 1, $result['pauses_ended'] );
		self::assertSame(
			array(
				array(
					'user_id'      => '7',
					'reason'       => 'break',
					'reason_label' => 'Coffee',
					'pauses'       => '2',
					'seconds'      => '900',
				),
				array(
					'user_id'      => '7',
					'reason'       => 'lunch',
					'reason_label' => 'Lunch',
					'pauses'       => '1',
					'seconds'      => '3599',
				),
			),
			$this->rows( Schema::PAUSE_STATS, array( 'user_id', 'reason', 'reason_label', 'pauses', 'seconds' ), 'reason' ),
			'A pause left open ends with its day before the day is counted.'
		);
	}

	public function test_a_day_keeps_its_figures_once_its_rows_are_gone_and_today_waits(): void {
		global $wpdb;
		$this->ticket( TicketService::STATUS_FINISHED, array( 'called_by' => 7, 'desk_id' => 3, 'called_at' => $this->moment( '09:01:00' ), 'finished_at' => $this->moment( '09:02:00' ) ) );
		$this->ticket( TicketService::STATUS_ISSUED, array( 'day' => '2026-12-07', 'issued_at' => self::NOW ) );
		Pauses::start( 7, 1, 3, 'break', 'Break', $this->moment( '10:00:00' ) );
		Pauses::end( 7, $this->moment( '10:10:00' ) );
		Pauses::start( 7, 1, 3, 'break', 'Break', self::NOW );

		DailyJob::run( self::NOW );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day = %s', Schema::table( Schema::TICKETS ), self::DAY ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE started_at < %d', Schema::table( Schema::PAUSES ), $this->moment( '23:59:59' ) ) );
		DailyJob::run( self::NOW );

		self::assertCount( 1, $this->rows( Schema::HOURLY_STATS, array( 'hour' ), 'hour' ) );
		self::assertCount( 1, $this->rows( Schema::OPERATOR_STATS, array( 'user_id' ), 'user_id' ) );
		self::assertCount( 1, $this->rows( Schema::PAUSE_STATS, array( 'reason' ), 'reason' ) );
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE day >= %s', Schema::table( Schema::HOURLY_STATS ), '2026-12-07' ) ), 'Today is counted once it closes.' );
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE day >= %s', Schema::table( Schema::PAUSE_STATS ), '2026-12-07' ) ) );
	}

	public function test_nothing_to_count_writes_nothing(): void {
		self::assertSame( 0, Consolidation::run( '2026-12-07', $this->moment( '23:59:59' ) + 1 ) );
	}
}
