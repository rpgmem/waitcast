<?php
/**
 * The operator queues at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\OperatorQueues;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WP_UnitTestCase;

/**
 * What the operator queues (#975) answer at their edges: the queues read
 * back as a list of distinct ids; a location's key written in any numeric
 * form; queue ids posted as text, and twice; an entry with no numeric
 * location dropped on the next write; and the map stored by location.
 *
 * @covers \WaitCast\Console\OperatorQueues
 */
final class OperatorQueuesRulesTest extends WP_UnitTestCase {

	private int $user;
	private int $location;
	private int $first;
	private int $second;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->user     = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->first    = $this->queue( $this->location, 'Main' );
		$this->second   = $this->queue( $this->location, 'Records' );
	}

	/**
	 * A queue of a location.
	 *
	 * @param int    $location The location.
	 * @param string $name     Its name.
	 */
	private function queue( int $location, string $name ): int {
		return (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => $name,
			)
		);
	}

	public function test_the_queues_read_back_as_a_list_of_distinct_ids(): void {
		update_user_meta( $this->user, OperatorQueues::META, array( $this->location => array( $this->first, $this->first, $this->second ) ) );
		self::assertSame( array( $this->first, $this->second ), OperatorQueues::stored( $this->user, $this->location ) );
	}

	public function test_a_location_s_key_is_read_in_any_numeric_form(): void {
		update_user_meta( $this->user, OperatorQueues::META, array( $this->location . '.0' => array( $this->first ) ) );
		self::assertSame( array( $this->first ), OperatorQueues::stored( $this->user, $this->location ) );
	}

	public function test_queue_ids_posted_as_text_and_twice_are_stored_once(): void {
		OperatorQueues::set( $this->user, $this->location, array( (string) $this->first, (string) $this->first ) );
		self::assertSame( array( $this->location => array( $this->first ) ), get_user_meta( $this->user, OperatorQueues::META, true ) );
	}

	public function test_an_entry_with_no_numeric_location_is_dropped_on_the_next_write(): void {
		update_user_meta(
			$this->user,
			OperatorQueues::META,
			array(
				'x' => array( $this->second ),
				'y' => 'z',
			)
		);
		OperatorQueues::set( $this->user, $this->location, array( $this->first ) );
		self::assertSame( array( $this->location => array( $this->first ) ), get_user_meta( $this->user, OperatorQueues::META, true ) );
	}

	public function test_the_map_is_stored_by_location(): void {
		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue = $this->queue( $other, 'Annex queue' );
		OperatorQueues::set( $this->user, $other, array( $queue ) );
		OperatorQueues::set( $this->user, $this->location, array( $this->first ) );
		self::assertSame( array( $this->location, $other ), array_keys( (array) get_user_meta( $this->user, OperatorQueues::META, true ) ) );
	}
}
