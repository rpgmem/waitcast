<?php
/**
 * The queues an operator serves at a location.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\Queues;

/**
 * Which queues an operator serves at each location (#363), below the
 * location limit of {@see OperatorLocations}.
 *
 * Kept on the account in {@see META} as location id => list of queue ids,
 * set from the location's Desks tab, so one meta key holds every location
 * and a location is one entry of it. No queue at a location means every
 * queue of it, which is how a site that never sets it works. A queue that
 * was deleted, or moved out of the location, drops out on read, and an
 * operator left with none serves every queue again, as {@see
 * OperatorLocations::of()} does with deleted locations.
 *
 * An operator limited to queues opens a desk only when every queue the desk
 * calls from ({@see Desks::servedQueues()}) is theirs, so a desk given no
 * queue, which calls from the whole location, is only for an operator who
 * serves every queue there. A manager (`waitcast_manage_locations`, and so a
 * `manage_options` holder) is never limited: they set the limits. Only the
 * desk an operator may open is narrowed; forwarding a ticket stays free
 * within its location.
 */
final class OperatorQueues {

	/**
	 * The user meta holding the queue ids by location.
	 */
	public const META = 'waitcast_queues';

	/**
	 * Whether an account is never limited to queues.
	 *
	 * @param int $user The account.
	 */
	public static function unlimited( int $user ): bool {
		return user_can( $user, Roles::MANAGE_LOCATIONS );
	}

	/**
	 * The queues an operator serves at a location, among the location's
	 * queues that still exist; empty means every queue. A manager is never
	 * limited.
	 *
	 * @param int $user     The operator.
	 * @param int $location Location id.
	 * @return list<int> Queue ids.
	 */
	public static function of( int $user, int $location ): array {
		if ( self::unlimited( $user ) ) {
			return array();
		}
		return self::stored( $user, $location );
	}

	/**
	 * The queues ticked for an account at a location, as the Desks tab shows
	 * them, whether or not the account is limited by them.
	 *
	 * @param int $user     The account.
	 * @param int $location Location id.
	 * @return list<int> Queue ids.
	 */
	public static function stored( int $user, int $location ): array {
		$map = self::map( $user );
		if ( ! isset( $map[ $location ] ) ) {
			return array();
		}
		$ids = array();
		foreach ( $map[ $location ] as $id ) {
			$queue = Queues::find( $id );
			if ( null !== $queue && $location === (int) $queue['location_id'] ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether an operator may open a desk: they serve every queue there, or
	 * every queue the desk calls from is theirs.
	 *
	 * @param int                  $user The operator.
	 * @param array<string, mixed> $desk The desk.
	 */
	public static function opens( int $user, array $desk ): bool {
		$mine = self::of( $user, (int) $desk['location_id'] );
		return array() === $mine || array() === array_diff( Desks::servedQueues( $desk ), $mine );
	}

	/**
	 * Set the queues an operator serves at a location. Only queues of that
	 * location are kept; none removes the location's entry, and an empty
	 * list removes the meta.
	 *
	 * @param int   $user     The operator.
	 * @param int   $location Location id.
	 * @param int[] $queues   Queue ids.
	 */
	public static function set( int $user, int $location, array $queues ): void {
		$ids = array();
		foreach ( array_unique( array_map( 'intval', $queues ) ) as $id ) {
			$queue = Queues::find( $id );
			if ( null !== $queue && $location === (int) $queue['location_id'] ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		$map = self::map( $user );
		unset( $map[ $location ] );
		if ( array() !== $ids ) {
			$map[ $location ] = $ids;
		}
		self::write( $user, $map );
	}

	/**
	 * Save the Queues served of a location's operators from its Desks tab:
	 * for each operator who may serve there, the queues posted for them; for
	 * one who no longer may, the location's entry is dropped. A manager is
	 * left alone, whatever was posted.
	 *
	 * @param int                 $location The location.
	 * @param array<mixed, mixed> $posted  User id => posted queue ids.
	 */
	public static function assign( int $location, array $posted ): void {
		foreach ( array_keys( OperatorLocations::operators() ) as $id ) {
			if ( self::unlimited( $id ) ) {
				continue;
			}
			$queues = OperatorLocations::allows( $id, $location ) && is_array( $posted[ $id ] ?? null ) ? $posted[ $id ] : array();
			self::set( $id, $location, array_map( 'intval', array_values( array_filter( $queues, 'is_numeric' ) ) ) );
		}
	}

	/**
	 * Forget a location in every account, when the location is deleted.
	 *
	 * @param int $location Location id.
	 */
	public static function forget( int $location ): void {
		foreach ( get_users(
			array(
				'meta_key' => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a location's deletion, rare and on the manager's screen.
				'fields'   => 'ID',
			)
		) as $user ) {
			$map = self::map( (int) $user );
			if ( isset( $map[ $location ] ) ) {
				unset( $map[ $location ] );
				self::write( (int) $user, $map );
			}
		}
	}

	/**
	 * The stored map, location id => queue ids, read leniently.
	 *
	 * @param int $user The account.
	 * @return array<int, list<int>>
	 */
	private static function map( int $user ): array {
		$stored = get_user_meta( $user, self::META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$map = array();
		foreach ( $stored as $location => $ids ) {
			if ( ! is_numeric( $location ) || ! is_array( $ids ) ) {
				continue;
			}
			$list = array();
			foreach ( $ids as $id ) {
				if ( is_numeric( $id ) ) {
					$list[] = (int) $id;
				}
			}
			if ( array() !== $list ) {
				$map[ (int) $location ] = $list;
			}
		}
		return $map;
	}

	/**
	 * Store the map, or delete the meta when it is empty.
	 *
	 * @param int                   $user The account.
	 * @param array<int, list<int>> $map  Location id => queue ids.
	 */
	private static function write( int $user, array $map ): void {
		if ( array() === $map ) {
			if ( $user > 0 ) {
				delete_user_meta( $user, self::META );
			}
			return;
		}
		ksort( $map );
		update_user_meta( $user, self::META, $map );
	}
}
