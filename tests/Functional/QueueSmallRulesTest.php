<?php
/**
 * The small queue classes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionProperty;
use WaitCast\Panel\Signal;
use WaitCast\Queue\AbsentTickets;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketSearch;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Turnover;
use WP_UnitTestCase;

/**
 * What the small queue classes (#977) answer at their edges: a negative
 * offset of the Absent list read as none; forgetting a ticket's name
 * marking every board; and a turnover run handing back everything the
 * daily job reported.
 *
 * @covers \WaitCast\Queue\AbsentTickets
 * @covers \WaitCast\Queue\TicketSearch
 * @covers \WaitCast\Queue\Turnover
 */
final class QueueSmallRulesTest extends WP_UnitTestCase {

	private const NOW = 1796637600;

	public function tear_down(): void {
		( new ReflectionProperty( Signal::class, 'marked' ) )->setValue( null, array() );
		wp_clear_scheduled_hook( Turnover::HOOK );
		parent::tear_down();
	}

	/**
	 * Store an absent ticket.
	 */
	private static function absent(): int {
		$id = Tickets::insert(
			array(
				'location_id'    => 1,
				'queue_id'       => 1,
				'service_id'     => 1,
				'day'            => '2026-12-07',
				'number'         => 1,
				'code'           => 'A001',
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ABSENT,
				'name_encrypted' => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-absent' ),
				'issued_at'      => 1000,
				'absent_at'      => 1100,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	public function test_a_negative_offset_of_the_absent_list_is_none(): void {
		$id = self::absent();
		self::assertSame( array( $id ), array_column( AbsentTickets::absentList( array( 1 ), '2026-12-07', array(), 10, -5 ), 'id' ) );
	}

	public function test_forgetting_a_name_marks_every_board(): void {
		$id = self::absent();
		self::assertTrue( TicketSearch::forget( $id, '' ) );
		self::assertTrue( ( new ReflectionProperty( Signal::class, 'marked' ) )->getValue()[ Signal::BOARD ] ?? false );
	}

	public function test_a_turnover_run_hands_back_the_whole_report(): void {
		self::assertGreaterThan( 1, count( Turnover::runAt( self::NOW ) ) );
	}
}
