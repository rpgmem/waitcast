<?php
/**
 * Desks at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a desk (#848) relies on at its edges: the queues and modes a read
 * between a write's delete and its inserts would have cached, every queue
 * a desk serves, a mode set aside, the statuses of a refusal, a desk with
 * services nowhere it calls from, the only service a later desk leaves,
 * a preferred service of another desk, the stale desks of every location,
 * and the minute between two "seen".
 *
 * @covers \WaitCast\Model\Desks
 */
final class DesksRulesTest extends WP_UnitTestCase {

	private int $location;

	private int $front;

	private int $finance;

	private int $enrol;

	private int $records;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->front    = $this->queue( 'Front' );
		$this->finance  = $this->queue( 'Finance' );
		$this->enrol    = $this->service( $this->front, 'Enrolment', 'A' );
		$this->records  = $this->service( $this->front, 'Records', 'R' );
	}

	/**
	 * A queue of the location.
	 */
	private function queue( string $name ): int {
		return (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => $name,
			)
		);
	}

	/**
	 * A service of a queue.
	 */
	private function service( int $queue, string $name, string $letter ): int {
		return (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => $name,
				'prefix_general' => $letter,
			)
		);
	}

	/**
	 * A desk of a location.
	 *
	 * @param array<string, mixed> $fields Fields to add.
	 */
	private function desk( string $label, array $fields = array(), int $location = 0 ): int {
		return (int) Desks::insert(
			$fields + array(
				'location_id' => $location > 0 ? $location : $this->location,
				'label'       => $label,
			)
		);
	}

	/**
	 * Run a read at the first insert into a table, as another request would
	 * between a write's delete and its inserts.
	 */
	private static function readAtInsert( string $table, callable $read ): void {
		$done = false;
		add_filter(
			'query',
			static function ( string $query ) use ( $table, $read, &$done ): string {
				if ( ! $done && str_starts_with( $query, 'INSERT INTO `' . Schema::table( $table ) . '`' ) ) {
					$done = true;
					$read();
				}
				return $query;
			}
		);
	}

	public function test_a_read_between_the_delete_and_the_inserts_is_not_kept(): void {
		$desk = $this->desk( 'Desk 1' );
		self::readAtInsert( Schema::DESK_QUEUES, static fn() => Desks::queues( $desk ) );
		self::assertTrue( Desks::setQueues( $desk, array( $this->front, $this->finance ) ) );
		self::assertSame( array( $this->front, $this->finance ), Desks::queues( $desk ) );

		self::readAtInsert( Schema::DESK_SERVICES, static fn() => Desks::modes( $desk ) );
		self::assertTrue( Desks::setModes( $desk, array( $this->records => Desks::MODE_PRIORITY ) ) );
		self::assertSame( array( $this->records => Desks::MODE_PRIORITY ), Desks::modes( $desk ) );
	}

	public function test_a_desk_serves_every_queue_it_was_given_once(): void {
		$desk = $this->desk( 'Desk 1' );
		self::assertTrue( Desks::setQueues( $desk, array( (string) $this->finance, $this->front, $this->finance ) ) );
		self::assertSame( array( $this->front, $this->finance ), Desks::servedQueues( (array) Desks::find( $desk ) ) );
	}

	public function test_a_mode_set_aside_reads_as_such(): void {
		$desk = $this->desk( 'Desk 1' );
		self::assertTrue( Desks::setModes( $desk, array( $this->records => Desks::MODE_NONE ) ) );
		self::assertSame( Desks::MODE_NONE, Desks::mode( $desk, $this->records ) );
		self::assertSame( Desks::MODE_ALL, Desks::mode( $desk, $this->enrol ) );
	}

	public function test_a_refusal_carries_its_status(): void {
		$status = static fn( $error ): int => $error instanceof WP_Error ? (int) ( $error->get_error_data()['status'] ?? 0 ) : 0;
		self::assertSame( 404, $status( Desks::setModes( 999999, array() ) ) );
		self::assertSame( 404, $status( Desks::setQueues( 999999, array() ) ) );
		$desk = $this->desk( 'Desk 1' );
		self::assertSame(
			400,
			$status(
				Desks::setModes(
					$desk,
					array(
						$this->enrol   => Desks::MODE_NONE,
						$this->records => Desks::MODE_NONE,
					)
				)
			)
		);
	}

	public function test_a_desk_whose_queues_have_no_service_needs_none(): void {
		$desk = $this->desk( 'Desk 1' );
		self::assertTrue( Desks::setQueues( $desk, array( $this->finance ) ) );
		self::assertTrue( Desks::setModes( $desk, array() ), 'Front has services, but the desk does not call from it.' );
	}

	public function test_a_later_desk_can_leave_a_service_its_only_one(): void {
		$finance = $this->desk( 'Finance desk' );
		Desks::setQueues( $finance, array( $this->finance ) );
		$front = $this->desk( 'Front desk' );
		Desks::setQueues( $front, array( $this->front ) );
		self::assertTrue( Desks::setModes( $front, array( $this->records => Desks::MODE_NONE ) ) );
		self::assertTrue( Desks::onlyService( $this->enrol ) );
	}

	public function test_one_served_service_before_one_set_aside_is_enough(): void {
		$extra = $this->service( $this->front, 'Extra', 'E' );
		$desk  = $this->desk( 'Desk 1' );
		self::assertTrue( Desks::setModes( $desk, array( $extra => Desks::MODE_NONE ) ) );
		self::assertFalse( Desks::onlyService( $this->enrol ), 'Records is still served.' );
	}

	public function test_forgetting_a_service_keeps_another_desk_s_first(): void {
		$first  = $this->desk( 'First', array( 'service_id' => $this->enrol ) );
		$second = $this->desk( 'Second', array( 'service_id' => $this->records ) );
		Desks::forgetService( $this->enrol );
		self::assertNull( Desks::find( $first )['service_id'] );
		self::assertSame( $this->records, Desks::find( $second )['service_id'] );
	}

	public function test_stale_desks_close_in_every_location_and_the_list_says_so(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$old   = time() - 3 * DAY_IN_SECONDS;
		$here  = $this->desk(
			'Here',
			array(
				'is_open'   => true,
				'opened_at' => $old,
			)
		);
		$this->desk(
			'There',
			array(
				'is_open'   => true,
				'opened_at' => $old,
			),
			$annex
		);
		self::assertTrue( Desks::find( $here )['is_open'], 'Read once, so the cache holds it.' );
		self::assertSame( 2, Desks::closeStale( time() ) );
		self::assertFalse( Desks::find( $here )['is_open'] );
	}

	public function test_a_desk_is_seen_at_most_once_a_minute(): void {
		$user = self::factory()->user->create();
		$desk = $this->desk(
			'Desk 1',
			array(
				'is_open'   => true,
				'opened_by' => $user,
				'opened_at' => time(),
			)
		);
		$now  = time();
		self::assertTrue( Desks::seen( $desk, $user, $now ) );
		self::assertFalse( Desks::seen( $desk, $user, $now + Desks::SEEN_EVERY - 1 ) );
		self::assertTrue( Desks::seen( $desk, $user, $now + Desks::SEEN_EVERY ) );
	}
}
