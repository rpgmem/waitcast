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
 * A desk serves the queues it is given. What it calls from them is `all` by
 * default, or narrowed to priority tickets, or to one service; or every
 * ticket with one service taken first (`prefer`, #367), which the call
 * order's Desk's service block reads ({@see \WaitCast\Queue\CallSequence}).
 * `service_id` names the one service of `service` and the preferred one of
 * `prefer`, and is null otherwise. An operator
 * opens it on starting and closes it on a break; the estimate counts open
 * desks only.
 */
final class Desks extends TableRepository {

	protected const TABLE = Schema::DESKS;

	public const SERVES_ALL      = 'all';
	public const SERVES_PRIORITY = 'priority';
	public const SERVES_SERVICE  = 'service';
	public const SERVES_PREFER   = 'prefer';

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
		'serves'      => array(
			'type'    => 'enum',
			'values'  => array( self::SERVES_ALL, self::SERVES_PRIORITY, self::SERVES_SERVICE, self::SERVES_PREFER ),
			'default' => self::SERVES_ALL,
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
	 * The service a desk takes first (#367), or null when it prefers none.
	 *
	 * @param array<string, mixed> $desk The desk.
	 */
	public static function preferred( array $desk ): ?int {
		return self::SERVES_PREFER === $desk['serves'] && null !== $desk['service_id'] ? (int) $desk['service_id'] : null;
	}

	/**
	 * Whether a service is one desks name in `service_id`: narrowed to it or
	 * taking it first.
	 *
	 * @param string $serves A desk's `serves`.
	 */
	public static function namesService( string $serves ): bool {
		return self::SERVES_SERVICE === $serves || self::SERVES_PREFER === $serves;
	}

	/**
	 * What a desk's narrowing matches, as a ticket filter: the priority type,
	 * one service, or nothing for a desk that serves all, or all with one
	 * service first.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @return array<string, int|string>
	 */
	public static function filter( array $desk ): array {
		if ( self::SERVES_PRIORITY === $desk['serves'] ) {
			return array( 'type' => 'priority' );
		}
		if ( self::SERVES_SERVICE === $desk['serves'] ) {
			return array( 'service_id' => (int) $desk['service_id'] );
		}
		return array();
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
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ) );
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
	 * Delete a desk and the list of queues it served.
	 *
	 * @param int $id Desk id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		self::deleteWhere( Schema::DESK_QUEUES, 'desk_id', $id );
		return parent::delete( $id );
	}

	/**
	 * A desk narrowed to one service, or taking one first (#367), names a
	 * service of its location, and only then.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( ! self::namesService( (string) $row['serves'] ) ) {
			return null === $row['service_id'] ? null : self::invalid( 'service_id' );
		}
		$service = null === $row['service_id'] ? null : Services::find( (int) $row['service_id'] );
		if ( null === $service || $service['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'service_id' );
		}
		return null;
	}
}
