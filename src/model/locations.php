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

	/**
	 * The screen list plays in its `position` order.
	 */
	public const ORDER_SEQUENTIAL = 'sequential';

	/**
	 * The screen list is drawn anew each round (#192).
	 */
	public const ORDER_RANDOM = 'random';

	/**
	 * The play orders of a location's screen list and, apart, of its music
	 * list (#194).
	 */
	public const ORDERS = array( self::ORDER_SEQUENTIAL, self::ORDER_RANDOM );

	/**
	 * What the console does with the day's absent tickets (#346), an ordered
	 * scale: nothing (today's behaviour), list them, or list them and return
	 * them to the queue.
	 */
	public const ABSENT_OFF    = 'off';
	public const ABSENT_SEE    = 'see';
	public const ABSENT_RETURN = 'return';
	public const ABSENT_MODES  = array( self::ABSENT_OFF, self::ABSENT_SEE, self::ABSENT_RETURN );

	/**
	 * Who may call a returned ticket: any desk serving its queue, or only the
	 * desk that marked it absent while that desk is open.
	 */
	public const CALLER_ANY  = 'any';
	public const CALLER_DESK = 'desk';

	/**
	 * The most returns a location may allow a ticket, and the longest window
	 * after the absence, in minutes (0 is until the end of the day).
	 */
	public const RETURNS_MAX = 5;
	public const WINDOW_MAX  = 480;

	protected const COLUMNS = array(
		'name'           => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'active'         => array(
			'type'    => 'bool',
			'default' => true,
		),
		'play_order'     => array(
			'type'    => 'enum',
			'values'  => self::ORDERS,
			'default' => self::ORDER_SEQUENTIAL,
		),
		'music_order'    => array(
			'type'    => 'enum',
			'values'  => self::ORDERS,
			'default' => self::ORDER_SEQUENTIAL,
		),
		'latitude'       => array(
			'type'    => 'string',
			'max'     => 12,
			'pattern' => self::COORDINATE,
			'default' => '',
		),
		'longitude'      => array(
			'type'    => 'string',
			'max'     => 12,
			'pattern' => self::COORDINATE,
			'default' => '',
		),
		'place'          => array(
			'type'    => 'string',
			'max'     => 150,
			'default' => '',
		),
		'absent_mode'    => array(
			'type'    => 'enum',
			'values'  => self::ABSENT_MODES,
			'default' => self::ABSENT_OFF,
		),
		'absent_returns' => array(
			'type'    => 'int',
			'range'   => array( 1, self::RETURNS_MAX ),
			'default' => 1,
		),
		'absent_window'  => array(
			'type'    => 'int',
			'range'   => array( 0, self::WINDOW_MAX ),
			'default' => 0,
		),
		'absent_caller'  => array(
			'type'    => 'enum',
			'values'  => array( self::CALLER_ANY, self::CALLER_DESK ),
			'default' => self::CALLER_ANY,
		),
		// When the location's day ends (#348), a wall-clock time checked
		// against LocationDay's range and step in check().
		'day_turnover'   => array(
			'type'    => 'time',
			'default' => LocationDay::MIDNIGHT,
		),
	);

	/**
	 * A coordinate in decimal degrees, up to six decimals, or empty for none.
	 * The range is checked in {@see self::check()}.
	 */
	public const COORDINATE = '/^(?:-?\d{1,3}(?:\.\d{1,6})?)?$/';

	/**
	 * The day turnover stays from 00:00 to 12:00 on a quarter-hour step
	 * (#348); the coordinates go together, each within its range: a location
	 * without them shows no weather (#225).
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( isset( $row['day_turnover'] ) && ! LocationDay::valid( (string) $row['day_turnover'] ) ) {
			return self::invalid( 'day_turnover' );
		}
		$latitude  = (string) ( $row['latitude'] ?? '' );
		$longitude = (string) ( $row['longitude'] ?? '' );
		if ( '' === $latitude && '' === $longitude ) {
			return null;
		}
		if ( '' === $latitude || abs( (float) $latitude ) > 90 ) {
			return self::invalid( 'latitude' );
		}
		if ( '' === $longitude || abs( (float) $longitude ) > 180 ) {
			return self::invalid( 'longitude' );
		}
		return null;
	}

	/**
	 * A location's coordinates, or null when it has none.
	 *
	 * @param array<string, mixed>|null $location The location.
	 * @return array{latitude: float, longitude: float}|null
	 */
	public static function coordinates( ?array $location ): ?array {
		$latitude  = (string) ( $location['latitude'] ?? '' );
		$longitude = (string) ( $location['longitude'] ?? '' );
		if ( '' === $latitude || '' === $longitude ) {
			return null;
		}
		return array(
			'latitude'  => (float) $latitude,
			'longitude' => (float) $longitude,
		);
	}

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
