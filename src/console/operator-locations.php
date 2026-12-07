<?php
/**
 * The locations an operator may work at.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;

/**
 * Which locations' desks an operator may choose on the console (#210).
 *
 * Kept on the account as a list of location ids in {@see META}, set from each
 * location's Desks tab. An operator with no location, or whose locations
 * were all deleted, may choose a desk anywhere, so a site that never sets it
 * works as before. Only the console reads it: a manager's screens are not
 * narrowed.
 */
final class OperatorLocations {

	/**
	 * The user meta holding the location ids.
	 */
	public const META = 'waitcast_locations';

	/**
	 * The locations an operator is limited to, among those that still exist;
	 * empty means every location.
	 *
	 * @param int $user The operator.
	 * @return list<int> Location ids.
	 */
	public static function of( int $user ): array {
		$stored = get_user_meta( $user, self::META, true );
		if ( ! is_array( $stored ) || array() === $stored ) {
			return array();
		}
		$ids = array();
		foreach ( $stored as $id ) {
			if ( is_numeric( $id ) && null !== Locations::find( (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether an operator may choose a desk of a location.
	 *
	 * @param int $user     The operator.
	 * @param int $location Location id.
	 */
	public static function allows( int $user, int $location ): bool {
		$ids = self::of( $user );
		return array() === $ids || in_array( $location, $ids, true );
	}

	/**
	 * The accounts that may call tickets, as a location's Desks tab lists
	 * them: whether each works at this location, and whether at others too.
	 *
	 * @param int $location Location id.
	 * @return list<array{id: int, name: string, here: bool, elsewhere: bool}>
	 */
	public static function forLocation( int $location ): array {
		$rows = array();
		foreach ( self::operators() as $id => $name ) {
			$ids    = self::of( $id );
			$rows[] = array(
				'id'        => $id,
				'name'      => $name,
				'here'      => in_array( $location, $ids, true ),
				'elsewhere' => array() !== array_diff( $ids, array( $location ) ),
			);
		}
		return $rows;
	}

	/**
	 * Set which operators work at a location: each one ticked gains it, each
	 * one not ticked loses it. An account that may not call tickets is left
	 * alone, whatever was posted.
	 *
	 * @param int   $location Location id.
	 * @param int[] $ticked   The operators ticked.
	 * @phpstan-param list<int> $ticked
	 */
	public static function assign( int $location, array $ticked ): void {
		foreach ( array_keys( self::operators() ) as $id ) {
			$ids = array_values( array_diff( self::of( $id ), array( $location ) ) );
			if ( in_array( $id, $ticked, true ) ) {
				$ids[] = $location;
			}
			if ( array() === $ids ) {
				delete_user_meta( $id, self::META );
			} else {
				update_user_meta( $id, self::META, $ids );
			}
		}
	}

	/**
	 * The accounts that may call tickets, by name.
	 *
	 * @return array<int, string> Display names by user id.
	 */
	private static function operators(): array {
		$names = array();
		foreach ( get_users(
			array(
				'capability' => Roles::CALL,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$names[ (int) $user->ID ] = (string) $user->display_name;
		}
		return $names;
	}
}
