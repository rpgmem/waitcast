<?php
/**
 * An operator's pauses.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use DateTimeImmutable;
use WaitCast\Database\Schema;

/**
 * Every pause an operator takes at the console (#202): who, at which desk,
 * why and for how long, so the operator reports can count it.
 *
 * A pause frees the desk; it belongs to the operator, not to the desk, and
 * lasts until they resume, choose a desk or end the shift. One left open
 * past its day is ended by the daily job at the end of that day. A pause
 * keeps the reason's id and its text at the time, so a reason renamed later
 * still names the pauses it was given to. Rows are read and written here
 * only, straight from the table, never cached: they change on every pause.
 *
 * Every method takes moments as Unix UTC seconds.
 *
 * @phpstan-type Pause array{id: int, user_id: int, location_id: int, desk_id: int, reason: string, reason_label: string, started_at: int, ended_at: int|null}
 */
final class Pauses {

	/**
	 * The operator's pause started at or after a moment and not ended.
	 *
	 * @param int $user  The operator.
	 * @param int $since The start of the day.
	 * @return array<string, int|string|null>|null
	 * @phpstan-return Pause|null
	 */
	public static function open( int $user, int $since ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, changed on every pause; a cache would show a pause that ended.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d AND ended_at IS NULL AND started_at >= %d ORDER BY id DESC LIMIT 1', self::table(), $user, $since ), ARRAY_A );
		return is_array( $row ) ? self::row( $row ) : null;
	}

	/**
	 * The pauses of a location open since a moment, oldest first.
	 *
	 * @param int $location The location.
	 * @param int $since    The start of the day.
	 * @return list<array<string, int|string|null>>
	 * @phpstan-return list<Pause>
	 */
	public static function openAt( int $location, int $since ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, changed on every pause.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE location_id = %d AND ended_at IS NULL AND started_at >= %d ORDER BY started_at, id', self::table(), $location, $since ), ARRAY_A );
		return array_values( array_map( array( self::class, 'row' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Start a pause, ending any the operator left open first.
	 *
	 * @param int    $user     The operator.
	 * @param int    $location The desk's location.
	 * @param int    $desk     The desk left.
	 * @param string $reason   The reason's id.
	 * @param string $label    The reason's text.
	 * @param int    $now      The moment.
	 */
	public static function start( int $user, int $location, int $desk, string $reason, string $label, int $now ): void {
		global $wpdb;
		self::end( $user, $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'user_id'      => $user,
				'location_id'  => $location,
				'desk_id'      => $desk,
				'reason'       => $reason,
				'reason_label' => $label,
				'started_at'   => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d' )
		);
	}

	/**
	 * End the operator's open pause, if any.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return bool Whether a pause ended.
	 */
	public static function end( int $user, int $now ): bool {
		global $wpdb;
		// GREATEST keeps a clock that went back from ending a pause before it started.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ended_at = GREATEST(started_at, %d) WHERE user_id = %d AND ended_at IS NULL', self::table(), $now, $user ) ) > 0;
	}

	/**
	 * End every pause started before a moment at the last second of its own
	 * day in the site's timezone: nobody resumed it, so the day's end is the
	 * most it can have lasted. The daily job's step.
	 *
	 * @param int $before The start of today.
	 * @return int How many ended.
	 */
	public static function endStale( int $before ): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, started_at FROM %i WHERE ended_at IS NULL AND started_at < %d', $table, $before ), ARRAY_A );
		$ended = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$start = (int) $row['started_at'];
			$end   = ( new DateTimeImmutable( (string) wp_date( 'Y-m-d', $start ) . ' 23:59:59', wp_timezone() ) )->getTimestamp();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$ended += (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ended_at = %d WHERE id = %d AND ended_at IS NULL', $table, max( $start, $end ), (int) $row['id'] ) );
		}
		return $ended;
	}

	/**
	 * Delete the pauses started before a moment.
	 *
	 * @param int $before Unix UTC seconds.
	 * @return int How many were deleted.
	 */
	public static function purge( int $before ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE started_at < %d', self::table(), $before ) );
	}

	/**
	 * The table's name.
	 */
	private static function table(): string {
		return Schema::table( Schema::PAUSES );
	}

	/**
	 * A row with its types.
	 *
	 * @param array<string, mixed> $row The row as read.
	 * @return array<string, int|string|null>
	 * @phpstan-return Pause
	 */
	private static function row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'user_id'      => (int) $row['user_id'],
			'location_id'  => (int) $row['location_id'],
			'desk_id'      => (int) $row['desk_id'],
			'reason'       => (string) $row['reason'],
			'reason_label' => (string) $row['reason_label'],
			'started_at'   => (int) $row['started_at'],
			'ended_at'     => null === $row['ended_at'] ? null : (int) $row['ended_at'],
		);
	}
}
