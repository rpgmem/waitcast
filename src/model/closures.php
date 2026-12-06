<?php
/**
 * Days a location is closed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;

/**
 * A holiday or any other date a location issues no ticket, on the wall clock.
 */
final class Closures extends TableRepository {

	protected const TABLE = Schema::CLOSURES;

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'day'         => array( 'type' => 'date' ),
		'label'       => array(
			'type'    => 'string',
			'max'     => 100,
			'default' => '',
		),
	);
}
