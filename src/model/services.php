<?php
/**
 * Services.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * What a person comes for. A ticket's code is the service's prefix for its
 * type (general or priority) followed by the location's number of the day.
 */
final class Services extends TableRepository {

	protected const TABLE = Schema::SERVICES;

	protected const COLUMNS = array(
		'location_id'     => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'queue_id'        => array(
			'type' => 'int',
			'ref'  => Queues::class,
		),
		'name'            => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'prefix_general'  => array(
			'type'    => 'string',
			'max'     => 3,
			'pattern' => '/^[A-Z]{1,3}$/',
			'default' => 'A',
		),
		'prefix_priority' => array(
			'type'    => 'string',
			'max'     => 3,
			'pattern' => '/^[A-Z]{1,3}$/',
			'default' => 'P',
		),
		'position'        => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
		'active'          => array(
			'type'    => 'bool',
			'default' => true,
		),
	);

	/**
	 * The queue belongs to the service's location.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		$queue = Queues::find( (int) $row['queue_id'] );
		if ( null === $queue || $queue['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'queue_id' );
		}
		return null;
	}
}
