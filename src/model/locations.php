<?php
/**
 * Locations.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Console\OperatorQueues;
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
	 * When an operator may close the day from the console (#349): only from
	 * the last open desk of the location, or even with other desks open.
	 */
	public const CLOSE_LAST = 'last';
	public const CLOSE_ANY  = 'any';

	/**
	 * What closing the day does with the tickets still waiting (#349):
	 * discard them (unattended, as the daily job always did) or carry them to
	 * the location's next open day. The default is the Normal queue block's
	 * `leftover` ({@see \WaitCast\Queue\CallOrder::leftover()}, #365); a
	 * close records the mode it used in `closing_mode`.
	 */
	public const LEFTOVER_DISCARD = 'discard';
	public const LEFTOVER_CARRY   = 'carry';
	public const LEFTOVER_MODES   = array( self::LEFTOVER_DISCARD, self::LEFTOVER_CARRY );

	/**
	 * How a location numbers its tickets (#502): one counter for every
	 * ticket, the letters telling them apart, or one for general tickets and
	 * one for priority ones ({@see Sequences}).
	 */
	public const NUMBERING_SINGLE   = 'single';
	public const NUMBERING_SEPARATE = 'separate';

	/**
	 * What opens a ticket's code (#569): the queue's sector code, each queue
	 * counting on its own (`RH012`), or the service's one letter on the
	 * location's count, as before (`A012`). The column's default is the
	 * service, so every location made before it keeps its codes; a location
	 * added on the admin screen starts on the sector
	 * ({@see \WaitCast\Admin\LocationsPage}).
	 */
	public const CODE_SECTOR  = 'sector';
	public const CODE_SERVICE = 'service';

	protected const COLUMNS = array(
		'name'               => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'active'             => array(
			'type'    => 'bool',
			'default' => true,
		),
		'play_order'         => array(
			'type'    => 'enum',
			'values'  => self::ORDERS,
			'default' => self::ORDER_SEQUENTIAL,
		),
		'music_order'        => array(
			'type'    => 'enum',
			'values'  => self::ORDERS,
			'default' => self::ORDER_SEQUENTIAL,
		),
		'latitude'           => array(
			'type'    => 'string',
			'max'     => 12,
			'pattern' => self::COORDINATE,
			'default' => '',
		),
		'longitude'          => array(
			'type'    => 'string',
			'max'     => 12,
			'pattern' => self::COORDINATE,
			'default' => '',
		),
		'place'              => array(
			'type'    => 'string',
			'max'     => 150,
			'default' => '',
		),
		// Whether an operator may mark a called ticket absent (#346, #365);
		// whether it may return is the Returned block of the call order.
		'absent_marking'     => array(
			'type'    => 'bool',
			'default' => true,
		),
		// Whether the console's Absent tab shows whole names (#510), so the
		// operator can call a person out loud; every other list abbreviates.
		'absent_full_names'  => array(
			'type'    => 'bool',
			'default' => false,
		),
		// When the location's day ends (#348), a wall-clock time checked
		// against LocationDay's range and step in check().
		'day_turnover'       => array(
			'type'    => 'time',
			'default' => LocationDay::MIDNIGHT,
		),
		// Closing the day (#349): whether operators may, and from which desk;
		// what becomes of the waiting tickets is the Normal queue block's
		// (CallOrder::leftover(), #365). The close itself (`closed_day`,
		// `closing_at`, `closing_mode`, `closing_by`) is not a setting: only
		// the conditional writes below touch it.
		'close_by_operators' => array(
			'type'    => 'bool',
			'default' => false,
		),
		'close_desk_rule'    => array(
			'type'    => 'enum',
			'values'  => array( self::CLOSE_LAST, self::CLOSE_ANY ),
			'default' => self::CLOSE_LAST,
		),
		// Locked while the location has an open desk or a pending ticket
		// (PriorityTiers::lock()), so a code never repeats in a day.
		'numbering'          => array(
			'type'    => 'enum',
			'values'  => array( self::NUMBERING_SINGLE, self::NUMBERING_SEPARATE ),
			'default' => self::NUMBERING_SINGLE,
		),
		// Locked like the numbering, for the same reason (#569).
		'code_mode'          => array(
			'type'    => 'enum',
			'values'  => array( self::CODE_SECTOR, self::CODE_SERVICE ),
			'default' => self::CODE_SERVICE,
		),
	);

	/**
	 * Whether a location's tickets open with their queue's sector code.
	 *
	 * @param array<string, mixed>|null $location The location row.
	 */
	public static function bySector( ?array $location ): bool {
		return self::CODE_SECTOR === ( $location['code_mode'] ?? self::CODE_SERVICE );
	}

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
	 * Start closing a location's working day (#349): record the day, when,
	 * how its waiting tickets go and who asked, in one conditional update, so
	 * of two closes at once only one is recorded. Refused while that day is
	 * already closed or another close is pending.
	 *
	 * @param int    $id   Location id.
	 * @param string $day  The working day, `Y-m-d`.
	 * @param string $mode One of {@see self::LEFTOVER_MODES}.
	 * @param int    $user Who closes it.
	 * @param int    $now  The moment, Unix UTC seconds.
	 * @return bool Whether this call recorded it.
	 */
	public static function beginClose( int $id, string $day, string $mode, int $user, int $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET closed_day = %s, closing_at = %d, closing_mode = %s, closing_by = %d WHERE id = %d AND closing_at IS NULL AND ( closed_day IS NULL OR closed_day <> %s )',
				Schema::table( self::TABLE ),
				$day,
				$now,
				$mode,
				$user,
				$id,
				$day
			)
		);
		return self::wrote( $done );
	}

	/**
	 * Take back a close still pending (#349): only the one that began at
	 * `$closing_at`, so an undo a moment late never takes back another.
	 *
	 * @param int $id         Location id.
	 * @param int $closing_at When the close began, Unix UTC seconds.
	 * @return bool Whether this call took it back.
	 */
	public static function undoClose( int $id, int $closing_at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE %i SET closed_day = NULL, closing_at = NULL, closing_mode = '', closing_by = NULL WHERE id = %d AND closing_at = %d", Schema::table( self::TABLE ), $id, $closing_at ) );
		return self::wrote( $done );
	}

	/**
	 * Mark a pending close applied (#349): the day stays closed, and only the
	 * call that clears `closing_at` gets true.
	 *
	 * @param int $id         Location id.
	 * @param int $closing_at When the close began, Unix UTC seconds.
	 * @return bool Whether this call marked it.
	 */
	public static function settleClose( int $id, int $closing_at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET closing_at = NULL WHERE id = %d AND closing_at = %d', Schema::table( self::TABLE ), $id, $closing_at ) );
		return self::wrote( $done );
	}

	/**
	 * Whether a conditional update changed one row, retiring the cached reads
	 * when it did.
	 *
	 * @param int|bool $done What `$wpdb->query()` returned.
	 */
	private static function wrote( int|bool $done ): bool {
		if ( 1 !== $done ) {
			return false;
		}
		self::changed();
		return true;
	}

	/**
	 * Give a location a call order of its own, as JSON, or NULL to inherit the
	 * general one (#365). The column is not one of {@see self::COLUMNS}:
	 * {@see \WaitCast\Queue\CallOrder} sanitises the value before it reaches
	 * here and again when it reads it.
	 *
	 * @param int         $id    Location id.
	 * @param string|null $order The order as JSON, or null.
	 * @return bool Whether the location exists.
	 */
	public static function setCallOrder( int $id, ?string $order ): bool {
		global $wpdb;
		if ( null === self::find( $id ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->update( Schema::table( self::TABLE ), array( 'call_order' => $order ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		self::changed();
		return false !== $done;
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
		// The queues operators served here go with it (#363).
		OperatorQueues::forget( $id );
		return parent::delete( $id );
	}
}
