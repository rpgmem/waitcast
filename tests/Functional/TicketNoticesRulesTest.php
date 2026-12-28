<?php
/**
 * The ticket notices at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\LocationDay;
use WaitCast\Queue\TicketNotices;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the ticket notices (#973) answer at their edges: the flags written
 * as 1; and each booking's no-show listed once a day, by day and booking.
 *
 * @covers \WaitCast\Queue\TicketNotices
 */
final class TicketNoticesRulesTest extends WP_UnitTestCase {

	private int $number = 0;

	/**
	 * Store a ticket.
	 *
	 * @param array<string, mixed> $columns Columns to set.
	 */
	private function ticket( array $columns ): int {
		++$this->number;
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => 1,
				'queue_id'       => 1,
				'service_id'     => 1,
				'day'            => '2026-12-06',
				'number'         => $this->number,
				'code'           => sprintf( 'A%03d', $this->number ),
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $this->number ),
				'issued_at'      => 1000,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * A ticket's flag as stored.
	 *
	 * @param int    $id     The ticket.
	 * @param string $column The flag.
	 */
	private static function flag( int $id, string $column ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE id = %d', $column, Schema::table( Schema::TICKETS ), $id ) );
	}

	public function test_the_flags_are_written_as_one(): void {
		$near = $this->ticket( array( 'user_id' => 3 ) );
		self::assertTrue( TicketNotices::markNear( $near ) );
		self::assertSame( '1', self::flag( $near, 'near_sent' ) );

		$absent = $this->ticket(
			array(
				'status'     => TicketService::STATUS_ABSENT,
				'source'     => TicketService::SOURCE_BOOKING,
				'source_ref' => 'fake-ref-a',
			)
		);
		self::assertTrue( TicketNotices::markNoShowSent( 'fake-ref-a', '2026-12-06' ) );
		self::assertSame( '1', self::flag( $absent, 'noshow_sent' ) );
	}

	public function test_each_no_show_is_listed_once_by_day_and_booking(): void {
		foreach ( array( 'fake-ref-b', 'fake-ref-a', 'fake-ref-b' ) as $ref ) {
			$this->ticket(
				array(
					'status'     => TicketService::STATUS_ABSENT,
					'source'     => TicketService::SOURCE_BOOKING,
					'source_ref' => $ref,
				)
			);
		}
		list( $closed, $args ) = LocationDay::closedSql( '2026-12-07', array(), 't.' );
		self::assertSame(
			array(
				array(
					'source_ref' => 'fake-ref-a',
					'day'        => '2026-12-06',
				),
				array(
					'source_ref' => 'fake-ref-b',
					'day'        => '2026-12-06',
				),
			),
			TicketNotices::unreportedNoShows( $closed, $args )
		);
	}
}
