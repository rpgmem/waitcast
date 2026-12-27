<?php
/**
 * The operator locations at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\OperatorLocations;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What the operator locations (#963) answer at their edges: stored ids
 * read back as distinct integers; an operator of this location alone not
 * counted as working elsewhere; the list stored back after a location is
 * taken off; and the accounts serving every queue, administrators and
 * managers only, those allowed at the location, by name in natural order.
 *
 * @covers \WaitCast\Console\OperatorLocations
 */
final class OperatorLocationsRulesTest extends WP_UnitTestCase {

	private int $here;
	private int $there;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->here  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->there = (int) Locations::insert( array( 'name' => 'Annex' ) );
	}

	/**
	 * An account with a role and a display name.
	 *
	 * @param string $role The role.
	 * @param string $name The display name.
	 */
	private static function user( string $role, string $name ): int {
		return self::factory()->user->create(
			array(
				'role'         => $role,
				'display_name' => $name,
			)
		);
	}

	public function test_stored_ids_read_back_as_distinct_integers(): void {
		$user = self::user( Roles::OPERATOR, 'Ana' );
		update_user_meta( $user, OperatorLocations::META, array( (string) $this->here, $this->here ) );
		self::assertSame( array( $this->here ), OperatorLocations::of( $user ) );
	}

	public function test_an_operator_of_this_location_alone_does_not_work_elsewhere(): void {
		$user = self::user( Roles::OPERATOR, 'Ana' );
		update_user_meta( $user, OperatorLocations::META, array( $this->here ) );
		foreach ( OperatorLocations::forLocation( $this->here ) as $row ) {
			if ( $user === $row['id'] ) {
				self::assertTrue( $row['here'] );
				self::assertFalse( $row['elsewhere'] );
				return;
			}
		}
		self::fail( 'The operator is not listed.' );
	}

	public function test_taking_a_location_off_stores_the_rest_as_a_list(): void {
		$user = self::user( Roles::OPERATOR, 'Ana' );
		update_user_meta( $user, OperatorLocations::META, array( $this->here, $this->there ) );
		OperatorLocations::assign( $this->here, array() );
		self::assertSame( array( $this->there ), get_user_meta( $user, OperatorLocations::META, true ) );
	}

	public function test_the_accounts_serving_every_queue_are_those_allowed_here_by_name(): void {
		self::assertSame( 'admin', get_userdata( 1 )->display_name, 'The site\'s own administrator sorts between the two.' );
		self::user( 'subscriber', 'Bea' );
		$zoe   = self::user( Roles::MANAGER, 'Zoe' );
		$adam  = self::user( 'administrator', 'adam' );
		$other = self::user( 'administrator', 'Carl' );
		update_user_meta( $other, OperatorLocations::META, array( $this->there ) );
		self::assertSame(
			array(
				$adam => 'adam',
				1     => get_userdata( 1 )->display_name,
				$zoe  => 'Zoe',
			),
			OperatorLocations::servingAll( $this->here )
		);
	}
}
