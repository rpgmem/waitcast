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
 * default, or narrowed to priority tickets, or to one service. An operator
 * opens it on starting and closes it on a break; the estimate counts open
 * desks only.
 */
final class Desks extends TableRepository {

	protected const TABLE = Schema::DESKS;

	public const SERVES_ALL      = 'all';
	public const SERVES_PRIORITY = 'priority';
	public const SERVES_SERVICE  = 'service';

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
			'values'  => array( self::SERVES_ALL, self::SERVES_PRIORITY, self::SERVES_SERVICE ),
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
	 * A desk narrowed to one service names a service of its location, and only
	 * then.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( self::SERVES_SERVICE !== $row['serves'] ) {
			return null === $row['service_id'] ? null : self::invalid( 'service_id' );
		}
		$service = null === $row['service_id'] ? null : Services::find( (int) $row['service_id'] );
		if ( null === $service || $service['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'service_id' );
		}
		return null;
	}
}
