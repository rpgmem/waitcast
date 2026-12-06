<?php
/**
 * Queues.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * A queue groups services of one location, and decides how priority tickets
 * are ordered against general ones: always first, or one priority after every
 * `priority_ratio` general tickets.
 */
final class Queues extends TableRepository {

	protected const TABLE = Schema::QUEUES;

	public const ORDER_ALWAYS = 'always';
	public const ORDER_RATIO  = 'ratio';

	protected const COLUMNS = array(
		'location_id'    => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'name'           => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'priority_order' => array(
			'type'    => 'enum',
			'values'  => array( self::ORDER_ALWAYS, self::ORDER_RATIO ),
			'default' => self::ORDER_ALWAYS,
		),
		'priority_ratio' => array(
			'type'    => 'int',
			'range'   => array( 1, 20 ),
			'default' => 2,
		),
		'position'       => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
	);

	/**
	 * Delete a queue no service belongs to, and take it off every desk.
	 *
	 * @param int $id Queue id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		if ( Services::where( array( 'queue_id' => $id ) ) ) {
			return new WP_Error( 'waitcast_in_use', __( 'Move the services of this queue to another queue before deleting it.', 'waitcast' ) );
		}
		self::deleteWhere( Schema::DESK_QUEUES, 'queue_id', $id );
		return parent::delete( $id );
	}
}
