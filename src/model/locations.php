<?php
/**
 * Locations.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * A reception: its desks, queues, services and hours hang from it.
 */
final class Locations extends TableRepository {

	protected const TABLE = Schema::LOCATIONS;

	protected const COLUMNS = array(
		'name'   => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'active' => array(
			'type'    => 'bool',
			'default' => true,
		),
	);

	/**
	 * Delete a location with its configuration: hours, closures, queues,
	 * services, desks, paired devices, pending pairings and content items, with
	 * the captures those items' cards showed. Its tickets stay until retention removes them, and
	 * its daily figures stay, so a report still counts what it served.
	 *
	 * @param int $id Location id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		$items = ContentItems::where( array( 'location_id' => $id ) );
		foreach ( Desks::where( array( 'location_id' => $id ) ) as $desk ) {
			Desks::delete( (int) $desk['id'] );
		}
		foreach ( array( Schema::HOURS, Schema::CLOSURES, Schema::SERVICES, Schema::QUEUES, Schema::DEVICES, Schema::PAIRINGS, Schema::CONTENT ) as $table ) {
			self::deleteWhere( $table, 'location_id', $id );
		}
		ContentItems::release( $items );
		return parent::delete( $id );
	}
}
