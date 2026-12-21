<?php
/**
 * Desks.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * A desk serves the queues it is given, and each service of them in full,
 * priority tickets only, or not at all (#581): only the exceptions are kept,
 * in `waitcast_desk_services`, so a service a desk has no row for is served
 * in full, a service created later included. `service_id` names the one
 * service the desk takes first (#367), which the call order's Desk's service
 * block reads ({@see \WaitCast\Queue\CallSequence}), and is null when it
 * takes none first. An operator opens it on starting and closes it on a
 * break; the estimate counts open desks only.
 */
final class Desks extends TableRepository {

	protected const TABLE = Schema::DESKS;

	/**
	 * How a desk serves a service: every ticket, priority tickets only, or
	 * none. `all` is never stored: it is a service with no row.
	 */
	public const MODE_ALL      = 'all';
	public const MODE_PRIORITY = 'priority';
	public const MODE_NONE     = 'none';
	public const MODES         = array( self::MODE_NONE, self::MODE_ALL, self::MODE_PRIORITY );

	/**
	 * The least time between two stamps of a console's contact, in seconds.
	 */
	public const SEEN_EVERY = 60;

	/**
	 * How long a console counts as online after its last stamp: a visible
	 * console asks every few seconds, so three missed stamps mean it was
	 * closed, hidden or lost its connection.
	 */
	public const ONLINE_WITHIN = 180;

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'label'       => array(
			'type'    => 'string',
			'max'     => 50,
			'pattern' => '/\S/',
		),
		'service_id'  => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
			'ref'     => Services::class,
		),
		'is_open'     => array(
			'type'    => 'bool',
			'default' => false,
		),
		'opened_by'   => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'opened_at'   => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'seen_at'     => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'position'    => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
	);

	/**
	 * The ids of the queues a desk serves.
	 *
	 * @param int $desk Desk id.
	 * @return list<int>
	 */
	public static function queues( int $desk ): array {
		global $wpdb;
		$key = 'desk_queues:' . $desk . ':' . wp_cache_get_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_QUEUES );
		$ids = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $ids ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, cached here.
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT queue_id FROM %i WHERE desk_id = %d ORDER BY queue_id', Schema::table( Schema::DESK_QUEUES ), $desk ) ) );
			wp_cache_set( $key, $ids, self::CACHE_GROUP );
		}
		/**
		 * The ids this method cached.
		 *
		 * @var list<int> $ids
		 */
		return $ids;
	}

	/**
	 * The queues a desk calls from: those it was given, or every queue of its
	 * location when it was given none.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @return list<int>
	 */
	public static function servedQueues( array $desk ): array {
		$queues = self::queues( (int) $desk['id'] );
		if ( $queues ) {
			return $queues;
		}
		return array_values( array_map( 'intval', array_column( Queues::where( array( 'location_id' => (int) $desk['location_id'] ) ), 'id' ) ) );
	}

	/**
	 * The queues a desk serves whose working day is still open (#579): a
	 * queue closed early for the day is left out, and so is every queue once
	 * the location's day is.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @param string               $day  The working day, `Y-m-d`.
	 * @return list<int>
	 */
	public static function openQueues( array $desk, string $day ): array {
		$location = (int) $desk['location_id'];
		return array_values(
			array_filter(
				self::servedQueues( $desk ),
				static fn ( int $queue ): bool => ! LocationDay::queueClosedOn( $location, $queue, $day )
			)
		);
	}

	/**
	 * How a desk serves each service it does not serve in full, by service
	 * id (#581): `none` or `priority`.
	 *
	 * @param int $desk Desk id.
	 * @return array<int, string>
	 */
	public static function modes( int $desk ): array {
		global $wpdb;
		$key   = 'desk_services:' . $desk . ':' . wp_cache_get_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_SERVICES );
		$modes = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $modes ) ) {
			$modes = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, cached here.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT service_id, mode FROM %i WHERE desk_id = %d ORDER BY service_id', Schema::table( Schema::DESK_SERVICES ), $desk ), ARRAY_A ) as $row ) {
				$modes[ (int) $row['service_id'] ] = (string) $row['mode'];
			}
			wp_cache_set( $key, $modes, self::CACHE_GROUP );
		}
		/**
		 * The modes this method cached.
		 *
		 * @var array<int, string> $modes
		 */
		return $modes;
	}

	/**
	 * How a desk serves one service: `all`, `priority` or `none`.
	 *
	 * @param int $desk    Desk id.
	 * @param int $service Service id.
	 */
	public static function mode( int $desk, int $service ): string {
		return self::modes( $desk )[ $service ] ?? self::MODE_ALL;
	}

	/**
	 * Whether a desk serves a ticket of a service and kind, whatever its
	 * queue.
	 *
	 * @param array<string, mixed> $desk    The desk.
	 * @param int                  $service The ticket's service.
	 * @param string               $type    The ticket's kind, `general` or `priority`.
	 */
	public static function takes( array $desk, int $service, string $type ): bool {
		return self::serves( self::modes( (int) $desk['id'] ), $service, $type );
	}

	/**
	 * Whether a set of modes lets a desk serve a ticket of a service and
	 * kind.
	 *
	 * @param array<int, string> $modes   By service id, as {@see self::modes()}.
	 * @param int                $service The ticket's service.
	 * @param string             $type    The ticket's kind.
	 */
	public static function serves( array $modes, int $service, string $type ): bool {
		$mode = $modes[ $service ] ?? self::MODE_ALL;
		return self::MODE_ALL === $mode || ( self::MODE_PRIORITY === $mode && 'priority' === $type );
	}

	/**
	 * The service a desk takes first (#367), or null when it takes none
	 * first.
	 *
	 * @param array<string, mixed> $desk The desk.
	 */
	public static function preferred( array $desk ): ?int {
		return null === $desk['service_id'] ? null : (int) $desk['service_id'];
	}

	/**
	 * Set how a desk serves its location's services (#581). Every service
	 * left out is served in full; a desk that would serve none of the
	 * services of its queues is refused, and the service it takes first is
	 * forgotten once it no longer serves it.
	 *
	 * @param int                      $desk  Desk id.
	 * @param array<int|string, mixed> $modes `none`, `all` or `priority` by service id.
	 * @return true|WP_Error
	 */
	public static function setModes( int $desk, array $modes ): true|WP_Error {
		global $wpdb;
		$row = self::find( $desk );
		if ( null === $row ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$kept = array();
		foreach ( $modes as $service => $mode ) {
			$found = Services::find( (int) $service );
			if ( null === $found || $found['location_id'] !== $row['location_id'] || ! in_array( $mode, self::MODES, true ) ) {
				return self::invalid( 'mode' );
			}
			if ( self::MODE_ALL !== $mode ) {
				$kept[ (int) $service ] = (string) $mode;
			}
		}
		$served = false;
		foreach ( self::servedQueues( $row ) as $queue ) {
			foreach ( Services::where( array( 'queue_id' => $queue ) ) as $service ) {
				$served = $served || self::MODE_NONE !== ( $kept[ (int) $service['id'] ] ?? self::MODE_ALL );
			}
		}
		if ( ! $served && self::servicesOf( $row ) ) {
			return new WP_Error( 'waitcast_desk_no_service', __( 'The desk must serve at least one service.', 'waitcast' ), array( 'status' => 400 ) );
		}

		self::deleteWhere( Schema::DESK_SERVICES, 'desk_id', $desk );
		foreach ( $kept as $service => $mode ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
			$wpdb->insert(
				Schema::table( Schema::DESK_SERVICES ),
				array(
					'desk_id'    => $desk,
					'service_id' => $service,
					'mode'       => $mode,
				),
				array( '%d', '%d', '%s' )
			);
		}
		// Again after the inserts: a read between the delete and them must
		// not keep an empty table in the object cache.
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_SERVICES );
		if ( null !== $row['service_id'] && self::MODE_NONE === ( $kept[ (int) $row['service_id'] ] ?? self::MODE_ALL ) ) {
			return self::update( $desk, array( 'service_id' => null ) );
		}
		return true;
	}

	/**
	 * Whether any service belongs to the queues a desk serves.
	 *
	 * @param array<string, mixed> $desk The desk.
	 */
	private static function servicesOf( array $desk ): bool {
		foreach ( self::servedQueues( $desk ) as $queue ) {
			if ( Services::where( array( 'queue_id' => $queue ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether some desk serves a service and none of the other services of
	 * its queues (#581), so deleting the service would leave it serving
	 * nothing.
	 *
	 * @param int $service Service id.
	 */
	public static function onlyService( int $service ): bool {
		$row = Services::find( $service );
		if ( null === $row ) {
			return false;
		}
		foreach ( self::where( array( 'location_id' => (int) $row['location_id'] ) ) as $desk ) {
			$modes  = self::modes( (int) $desk['id'] );
			$queues = self::servedQueues( $desk );
			if ( ! in_array( (int) $row['queue_id'], $queues, true ) || self::MODE_NONE === ( $modes[ $service ] ?? self::MODE_ALL ) ) {
				continue;
			}
			// Only another service it does not serve makes this one its only:
			// with no other service at all the desk is left as it began.
			$others = 0;
			$served = 0;
			foreach ( $queues as $queue ) {
				foreach ( Services::where( array( 'queue_id' => $queue ) ) as $candidate ) {
					if ( (int) $candidate['id'] === $service ) {
						continue;
					}
					++$others;
					$served += self::MODE_NONE === ( $modes[ (int) $candidate['id'] ] ?? self::MODE_ALL ) ? 0 : 1;
				}
			}
			if ( $others > 0 && 0 === $served ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forget a service in every desk (#581): its modes, and the desks that
	 * took it first.
	 *
	 * @param int $service Service id.
	 */
	public static function forgetService( int $service ): void {
		self::deleteWhere( Schema::DESK_SERVICES, 'service_id', $service );
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_SERVICES );
		foreach ( self::where( array( 'service_id' => $service ) ) as $desk ) {
			self::update( (int) $desk['id'], array( 'service_id' => null ) );
		}
	}

	/**
	 * Open a desk for an operator, only if no one else holds it: it is
	 * closed, already theirs, or was opened before `$since` (a desk left open
	 * yesterday). One conditional update, so two operators choosing the same
	 * desk at once cannot both get it.
	 *
	 * @param int $desk  Desk id.
	 * @param int $user  The operator.
	 * @param int $now   The moment.
	 * @param int $since The start of the operator's day.
	 * @return bool Whether the desk is now open for this operator.
	 */
	public static function take( int $desk, int $user, int $now, int $since ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET is_open = 1, opened_by = %d, opened_at = %d, seen_at = %d WHERE id = %d AND ( is_open = 0 OR opened_by = %d OR opened_by IS NULL OR opened_at IS NULL OR opened_at < %d )',
				Schema::table( self::TABLE ),
				$user,
				$now,
				$now,
				$desk,
				$user,
				$since
			)
		);
		self::changed();
		if ( false === $done ) {
			return false;
		}
		$row = self::find( $desk );
		return null !== $row && $row['is_open'] && $user === $row['opened_by'];
	}

	/**
	 * Close every desk opened before its location's working day began
	 * ({@see LocationDay}, #348): a shift nobody ended lapses with its day,
	 * and a desk left open would still count as staffed. A location that
	 * turns over later than midnight keeps its desks open until then.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return int How many desks were closed.
	 */
	public static function closeStale( int $now ): int {
		global $wpdb;
		$done = 0;
		foreach ( Locations::where() as $location ) {
			$id    = (int) $location['id'];
			$since = LocationDay::start( $id, LocationDay::day( $id, $now ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
			$done += (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_open = 0 WHERE location_id = %d AND is_open = 1 AND ( opened_at IS NULL OR opened_at < %d )', Schema::table( self::TABLE ), $id, $since ) );
		}
		self::changed();
		return $done;
	}

	/**
	 * Close a desk, only if the operator holds it.
	 *
	 * @param int $desk Desk id.
	 * @param int $user The operator.
	 * @return bool Whether this call closed it.
	 */
	public static function release( int $desk, int $user ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_open = 0 WHERE id = %d AND opened_by = %d AND is_open = 1', Schema::table( self::TABLE ), $desk, $user ) );
		self::changed();
		return 1 === $done;
	}

	/**
	 * Record that the operator's console was heard from (#336): at most once
	 * per {@see self::SEEN_EVERY}, by one conditional update, and only while
	 * the operator still holds the desk, open or on a pause. The cache is
	 * retired only when a row changed, so a console's poll costs one cheap
	 * query most of the time.
	 *
	 * @param int $desk Desk id.
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return bool Whether the stamp was written.
	 */
	public static function seen( int $desk, int $user, int $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET seen_at = %d WHERE id = %d AND opened_by = %d AND ( seen_at IS NULL OR seen_at <= %d )', Schema::table( self::TABLE ), $now, $desk, $user, $now - self::SEEN_EVERY ) );
		if ( 1 !== $done ) {
			return false;
		}
		self::changed();
		return true;
	}

	/**
	 * Free a desk its operator left held (#336): close it and forget who held
	 * it, only while that operator still holds it open, so the operator's
	 * console asks for a desk again. A desk serving a ticket is refused by
	 * the caller.
	 *
	 * @param int $desk   Desk id.
	 * @param int $holder The operator who held it when the screen was read.
	 * @return bool Whether this call freed it.
	 */
	public static function free( int $desk, int $holder ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_open = 0, opened_by = NULL, opened_at = NULL, seen_at = NULL WHERE id = %d AND opened_by = %d AND is_open = 1', Schema::table( self::TABLE ), $desk, $holder ) );
		self::changed();
		return 1 === $done;
	}

	/**
	 * Replace the queues a desk serves. Each must be of the desk's location.
	 *
	 * @param int   $desk   Desk id.
	 * @param int[] $queues Queue ids.
	 * @return true|WP_Error
	 */
	public static function setQueues( int $desk, array $queues ): true|WP_Error {
		global $wpdb;
		$row = self::find( $desk );
		if ( null === $row ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$queues = array_values( array_unique( array_map( 'intval', $queues ) ) );
		foreach ( $queues as $queue ) {
			$found = Queues::find( $queue );
			if ( null === $found || $found['location_id'] !== $row['location_id'] ) {
				return self::invalid( 'queue_id' );
			}
		}

		self::deleteWhere( Schema::DESK_QUEUES, 'desk_id', $desk );
		foreach ( $queues as $queue ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
			$wpdb->insert(
				Schema::table( Schema::DESK_QUEUES ),
				array(
					'desk_id'  => $desk,
					'queue_id' => $queue,
				),
				array( '%d', '%d' )
			);
		}
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_QUEUES );
		return true;
	}

	/**
	 * Delete a desk, the list of queues it served and how it served each
	 * service.
	 *
	 * @param int $id Desk id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		self::deleteWhere( Schema::DESK_QUEUES, 'desk_id', $id );
		self::deleteWhere( Schema::DESK_SERVICES, 'desk_id', $id );
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . Schema::DESK_SERVICES );
		return parent::delete( $id );
	}

	/**
	 * The service a desk takes first (#367) is one of its location's.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( null === $row['service_id'] ) {
			return null;
		}
		$service = Services::find( (int) $row['service_id'] );
		if ( null === $service || $service['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'service_id' );
		}
		return null;
	}
}
