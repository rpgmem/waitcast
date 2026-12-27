<?php
/**
 * Services at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a service (#860) relies on at its edges: every card colour's name,
 * the status of each refusal, and the shared letters of one location or of
 * them all.
 *
 * @covers \WaitCast\Model\Services
 */
final class ServicesRulesTest extends WP_UnitTestCase {

	/**
	 * A refusal's status.
	 *
	 * @param mixed $error What was answered.
	 */
	private static function status( mixed $error ): int {
		self::assertInstanceOf( WP_Error::class, $error );
		return (int) ( $error->get_error_data()['status'] ?? 0 );
	}

	/**
	 * A location with a queue.
	 *
	 * @param array<string, mixed> $fields The location's fields.
	 * @return array{0: int, 1: int} The location and its queue.
	 */
	private static function place( array $fields = array() ): array {
		$location = (int) Locations::insert( $fields + array( 'name' => 'Reception' ) );
		$queue    = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Front',
			)
		);
		return array( $location, $queue );
	}

	/**
	 * A service of a queue.
	 */
	private static function service( int $location, int $queue, string $name, string $letter ): int {
		$id = Services::insert(
			array(
				'location_id'    => $location,
				'queue_id'       => $queue,
				'name'           => $name,
				'prefix_general' => $letter,
			)
		);
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	public function test_every_card_colour_has_its_own_name(): void {
		$names = array();
		foreach ( array( 'blue', 'teal', 'green', 'purple', 'pink', 'red', 'orange', 'yellow', 'slate', 'anything' ) as $slug ) {
			$names[] = Services::cardColorName( $slug );
		}
		self::assertSame( array( 'Blue', 'Teal', 'Green', 'Purple', 'Pink', 'Red', 'Orange', 'Yellow', 'Slate', 'Slate' ), $names );
	}

	public function test_a_service_in_use_is_a_conflict(): void {
		[ $location, $queue ] = self::place();
		$enrol                = self::service( $location, $queue, 'Enrolment', 'A' );
		$records              = self::service( $location, $queue, 'Records', 'R' );
		self::assertSame( 409, self::status( self::refused( $location, $queue, 'Other', 'A' ) ), 'A taken letter.' );

		self::assertIsArray( TicketService::issue( $records, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER, array(), time() ) );
		self::assertSame( 409, self::status( Services::delete( $records ) ), 'Its waiting tickets.' );

		$desk = (int) Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk 1',
			)
		);
		self::assertTrue( Desks::setModes( $desk, array( $records => Desks::MODE_NONE ) ) );
		self::assertSame( 409, self::status( Services::delete( $enrol ) ), 'The only service of a desk.' );
	}

	/**
	 * A service the model refuses.
	 */
	private static function refused( int $location, int $queue, string $name, string $letter ): int|WP_Error {
		return Services::insert(
			array(
				'location_id'    => $location,
				'queue_id'       => $queue,
				'name'           => $name,
				'prefix_general' => $letter,
			)
		);
	}

	public function test_shared_letters_are_listed_for_one_location_or_all(): void {
		$sector = array( 'code_mode' => Locations::CODE_SECTOR );
		[ $first, $front ]   = self::place( $sector );
		[ $second, $other ]  = self::place( $sector );
		self::service( $first, $front, 'Enrolment', 'A' );
		self::service( $first, $front, 'Records', 'A' );
		self::service( $second, $other, 'Finance', 'F' );
		self::service( $second, $other, 'Fees', 'F' );

		self::assertSame(
			array(
				array(
					'location_id' => $first,
					'letter'      => 'A',
					'names'       => array( 'Enrolment', 'Records' ),
				),
			),
			Services::letterClashes( $first )
		);
		self::assertSame( array( $first, $second ), array_column( Services::letterClashes(), 'location_id' ) );
	}
}
