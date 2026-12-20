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
	 * Where an operator may serve, as a location's Desks tab says it (#363).
	 */
	public const WORKS_HERE      = 'here';
	public const WORKS_ELSEWHERE = 'elsewhere';
	public const WORKS_ANYWHERE  = 'anywhere';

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
	 * them: whether each works at this location, and whether at others too;
	 * where they may serve, one of the `WORKS_*` states; the queues ticked for
	 * them here (#363), and whether they are never limited to queues.
	 *
	 * @param int $location Location id.
	 * @return list<array{id: int, name: string, here: bool, elsewhere: bool, works: string, queues: list<int>, unlimited: bool}>
	 */
	public static function forLocation( int $location ): array {
		$rows = array();
		foreach ( self::operators() as $id => $name ) {
			$ids    = self::of( $id );
			$here   = in_array( $location, $ids, true );
			$rows[] = array(
				'id'        => $id,
				'name'      => $name,
				'here'      => $here,
				'elsewhere' => array() !== array_diff( $ids, array( $location ) ),
				'works'     => $here ? self::WORKS_HERE : ( array() === $ids ? self::WORKS_ANYWHERE : self::WORKS_ELSEWHERE ),
				'queues'    => OperatorQueues::stored( $id, $location ),
				'unlimited' => OperatorQueues::unlimited( $id ),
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
	 * @return array<positive-int, string> Display names by user id.
	 */
	public static function operators(): array {
		$names = array();
		foreach ( get_users(
			array(
				'capability' => Roles::CALL,
				'orderby'    => 'display_name',
				'fields'     => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$id = (int) $user->ID;
			if ( $id > 0 ) {
				$names[ $id ] = (string) $user->display_name;
			}
		}
		return $names;
	}

	/**
	 * The accounts that serve every queue of a location (#621): the
	 * operators who manage locations, and WordPress administrators, who hold
	 * every WaitCast capability through `user_has_cap` and so are not found
	 * by a query on the capability. Those allowed at the location, by name.
	 *
	 * @param int $location Location id.
	 * @return array<int, string> Account id => display name.
	 */
	public static function servingAll( int $location ): array {
		$names = array();
		foreach ( self::operators() as $id => $name ) {
			if ( OperatorQueues::unlimited( $id ) ) {
				$names[ $id ] = $name;
			}
		}
		foreach ( get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => array( 'ID', 'display_name' ),
			)
		) as $user ) {
			$names[ (int) $user->ID ] = (string) $user->display_name;
		}
		$names = array_filter( $names, static fn( int $id ): bool => self::allows( $id, $location ), ARRAY_FILTER_USE_KEY );
		asort( $names, SORT_NATURAL | SORT_FLAG_CASE );
		return $names;
	}
}
