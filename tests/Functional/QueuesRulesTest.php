<?php
/**
 * Queues at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a queue (#858) relies on at its edges: the code suggested once its
 * plain ones are taken, and the status of each refusal.
 *
 * @covers \WaitCast\Model\Queues
 */
final class QueuesRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * A queue of the location.
	 */
	private function queue( string $name, string $code = '' ): int {
		$id = Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => $name,
				'code'        => $code,
			)
		);
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * A refusal's status.
	 *
	 * @param mixed $error What was answered.
	 */
	private static function status( mixed $error ): int {
		self::assertInstanceOf( WP_Error::class, $error );
		return (int) ( $error->get_error_data()['status'] ?? 0 );
	}

	public function test_a_taken_code_gets_a_letter_after_its_first_three_then_its_first_two(): void {
		$this->queue( 'One', 'FRO' );
		$this->queue( 'Two', 'FRON' );
		self::assertSame( 'FROA', Queues::suggest( 'Front', $this->location ) );
		$this->queue( 'Three', 'FROA' );
		self::assertSame( 'FRA', Queues::suggest( 'Front', $this->location ) );
	}

	public function test_a_code_taken_in_the_location_is_a_conflict(): void {
		$this->queue( 'Front', 'FR' );
		self::assertSame(
			409,
			self::status(
				Queues::insert(
					array(
						'location_id' => $this->location,
						'name'        => 'Finance',
						'code'        => 'FR',
					)
				)
			)
		);
	}

	public function test_a_queue_in_use_is_a_conflict(): void {
		$queue   = $this->queue( 'Front' );
		$service = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Enrolment',
				'prefix_general' => 'A',
			)
		);
		self::assertSame( 409, self::status( Queues::delete( $queue ) ), 'Its services.' );

		self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER, array(), time() ) );
		Services::update( $service, array( 'queue_id' => $this->queue( 'Finance' ) ) );
		self::assertSame( 409, self::status( Queues::delete( $queue ) ), 'Its waiting tickets.' );
	}
}
