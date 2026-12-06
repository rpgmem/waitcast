<?php
/**
 * Pending device pairings.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;

/**
 * A pairing a manager created and a device has not claimed yet: what the
 * device will be (kind, location, label) and a keyed hash of its code.
 */
final class DevicePairings extends TableRepository {

	protected const TABLE = Schema::PAIRINGS;

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'kind'        => array(
			'type'   => 'enum',
			'values' => Devices::KINDS,
		),
		'label'       => array(
			'type'    => 'string',
			'max'     => 50,
			'pattern' => '/\S/',
		),
		'code_hash'   => array(
			'type'    => 'string',
			'max'     => 64,
			'pattern' => Devices::HASH_PATTERN,
		),
		'created_by'  => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'created_at'  => array( 'type' => 'int' ),
		'expires_at'  => array( 'type' => 'int' ),
		'used_at'     => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'device_id'   => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
	);

	/**
	 * Spend a pairing: mark it used, provided nobody did and it has not
	 * expired. Two devices sending the same code cannot both pair.
	 *
	 * @param int $id  Pairing id.
	 * @param int $now Unix UTC timestamp.
	 * @return bool Whether this call spent it.
	 */
	public static function spend( int $id, int $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a conditional write that retires its cache below.
		$done = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %d WHERE id = %d AND used_at IS NULL AND expires_at > %d', Schema::table( self::TABLE ), $now, $id, $now ) );
		self::changed();
		return 1 === $done;
	}

	/**
	 * Delete the pairings that expired more than a day ago, claimed or not:
	 * once the device has its token, the pairing has nothing left to say.
	 *
	 * @param int $now Unix UTC timestamp.
	 */
	public static function prune( int $now ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', Schema::table( self::TABLE ), $now - DAY_IN_SECONDS ) );
		self::changed();
	}
}
