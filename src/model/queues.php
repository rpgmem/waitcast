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
use WaitCast\Queue\Tickets;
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

	/**
	 * Where a ticket returned from absent enters the queue (#346), counted in
	 * calls of the queue after the return: at the next call, after the next
	 * call, after `return_after` calls, or behind everyone waiting then.
	 */
	public const RETURN_NEXT   = 'next';
	public const RETURN_SECOND = 'second';
	public const RETURN_AFTER  = 'after';
	public const RETURN_END    = 'end';
	public const RETURNS       = array( self::RETURN_NEXT, self::RETURN_SECOND, self::RETURN_AFTER, self::RETURN_END );

	protected const COLUMNS = array(
		'location_id'     => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'name'            => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'priority_order'  => array(
			'type'    => 'enum',
			'values'  => array( self::ORDER_ALWAYS, self::ORDER_RATIO ),
			'default' => self::ORDER_ALWAYS,
		),
		'priority_ratio'  => array(
			'type'    => 'int',
			'range'   => array( 1, 20 ),
			'default' => 2,
		),
		'position'        => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
		'return_position' => array(
			'type'    => 'enum',
			'values'  => self::RETURNS,
			'default' => self::RETURN_SECOND,
		),
		'return_after'    => array(
			'type'    => 'int',
			'range'   => array( 1, 20 ),
			'default' => 3,
		),
	);

	/**
	 * Delete a queue no service belongs to and no ticket waits in today, and
	 * take it off every desk. A service moved away leaves its waiting tickets
	 * in the queue they were issued to, which is why both are checked.
	 *
	 * @param int $id Queue id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		if ( Services::where( array( 'queue_id' => $id ) ) ) {
			return new WP_Error( 'waitcast_in_use', __( 'Move the services of this queue to another queue before deleting it.', 'waitcast' ) );
		}
		$row = self::find( $id );
		$day = LocationDay::day( null === $row ? 0 : (int) $row['location_id'], time() );
		if ( Tickets::waitingFor( array( $id ), $day, array() )['total'] > 0 ) {
			return new WP_Error( 'waitcast_in_use', __( 'Tickets still wait in this queue today. Delete it once they are called.', 'waitcast' ) );
		}
		self::deleteWhere( Schema::DESK_QUEUES, 'queue_id', $id );
		return parent::delete( $id );
	}
}
