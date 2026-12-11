<?php
/**
 * An operator's pauses.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Database\Schema;
use WaitCast\Model\LocationDay;

/**
 * Every pause an operator takes at the console (#202): who, at which desk,
 * why and for how long, so the operator reports can count it.
 *
 * A pause frees the desk; it belongs to the operator, not to the desk, and
 * lasts until they resume, choose a desk or end the shift. One left open
 * past its day is ended by the daily job at the end of that day, the
 * location's working day ({@see LocationDay}, #348). A pause keeps the
 * reason's id and its text at the time, so a reason renamed later still
 * names the pauses it was given to. Rows are read and written here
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
	 * End every pause of a past day at the last second of its own day: the
	 * working day of its location, which ends at the location's turnover
	 * ({@see LocationDay}, #348), at midnight in the site's timezone by
	 * default. Nobody resumed it, so the day's end is the most it can have
	 * lasted. A pause whose day is still its location's day at `$before` is
	 * left open. The daily job's step.
	 *
	 * @param int $before The moment the days are judged at; a pause started
	 *                    from it on is never stale.
	 * @return int How many ended.
	 */
	public static function endStale( int $before ): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, location_id, started_at FROM %i WHERE ended_at IS NULL AND started_at < %d', $table, $before ), ARRAY_A );
		$ended = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$start    = (int) $row['started_at'];
			$location = (int) $row['location_id'];
			$day      = LocationDay::day( $location, $start );
			if ( LocationDay::day( $location, $before ) <= $day ) {
				continue;
			}
			$end = LocationDay::end( $location, $day );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$ended += (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ended_at = %d WHERE id = %d AND ended_at IS NULL', $table, max( $start, $end ), (int) $row['id'] ) );
		}
		return $ended;
	}

	/**
	 * Delete the pauses started before a moment, or, for the locations named
	 * apart, before their own moment: a location whose day turns over later
	 * than midnight (#348) loses a working day whole, never the part of it
	 * before midnight, so the day is never counted again from half its
	 * pauses.
	 *
	 * @param int             $before    Unix UTC seconds.
	 * @param array<int, int> $locations Location id => its own moment.
	 * @return int How many were deleted.
	 */
	public static function purge( int $before, array $locations = array() ): int {
		global $wpdb;
		$table = self::table();
		if ( array() === $locations ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE started_at < %d', $table, $before ) );
		}
		$ids = array_keys( $locations );
		$sql = 'DELETE FROM %i WHERE started_at < %d AND location_id NOT IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table; $sql holds placeholders only, every value goes through prepare().
		$deleted = (int) $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $table, $before ), $ids ) ) );
		foreach ( $locations as $location => $moment ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE location_id = %d AND started_at < %d', $table, $location, $moment ) );
		}
		return $deleted;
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
