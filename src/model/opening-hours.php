<?php
/**
 * A location's opening hours.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * One row per location and weekday it opens; a weekday with no row is closed.
 *
 * The three times are wall-clock values in the site's timezone. A ticket is
 * issued from `opens` until `last_issue`, which leaves the time up to `closes`
 * for the queue to empty.
 */
final class OpeningHours extends TableRepository {

	protected const TABLE = Schema::HOURS;

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'weekday'     => array(
			'type'  => 'int',
			'range' => array( 0, 6 ),
		),
		'opens'       => array( 'type' => 'time' ),
		'closes'      => array( 'type' => 'time' ),
		'last_issue'  => array( 'type' => 'time' ),
	);

	/**
	 * The last issue falls inside the day's hours: opens < last issue <= closes.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( ! ( $row['opens'] < $row['last_issue'] && $row['last_issue'] <= $row['closes'] ) ) {
			return self::invalid( 'last_issue' );
		}
		return null;
	}
}
