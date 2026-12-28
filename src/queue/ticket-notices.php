<?php
/**
 * The notices sent once per ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;

/**
 * The tickets owed a notice and the once-only marks that claim it: the
 * "near" push to an account (#68) and a booking's no-show report (#488).
 * Each mark is a claim decided in one statement (#709).
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class TicketNotices {

	/**
	 * The waiting tickets of a queue's day that belong to an account and were
	 * not told yet that their turn is near (#68).
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 * @return list<Ticket>
	 */
	public static function awaitingNear( int $queue, string $day ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued' AND user_id IS NOT NULL AND near_sent = 0 ORDER BY id", self::table(), $queue, $day ), ARRAY_A );
		return array_values( array_map( array( Tickets::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Mark a ticket as told that its turn is near, once: only the call that
	 * flips the flag gets true, so two desks calling at once send one notice.
	 * The board's version is left alone, since no panel shows the flag.
	 *
	 * @param int $id Ticket id.
	 */
	public static function markNear( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return 1 === $wpdb->update(
			self::table(),
			array( 'near_sent' => 1 ),
			array(
				'id'        => $id,
				'near_sent' => 0,
			),
			array( '%d' ),
			array( '%d', '%d' )
		);
	}

	/**
	 * The bookings of closed days whose person never came (#488): each
	 * `source_ref` and day whose tickets ended absent or unattended, none of
	 * them finished, and not reported yet.
	 *
	 * @param string           $closed The closed-day condition on the alias `t`, placeholders only ({@see LocationDay::closedSql()}).
	 * @param list<int|string> $args Its values.
	 * @return list<array{source_ref: string, day: string}>
	 */
	public static function unreportedNoShows( string $closed, array $args ): array {
		global $wpdb;
		$sql = 'SELECT t.source_ref, t.day FROM %i t WHERE ' . $closed . " AND t.source = 'booking' AND t.source_ref <> '' AND t.noshow_sent = 0 AND t.status IN ('absent', 'unattended')"
			. " AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_ref = t.source_ref AND f.day = t.day AND f.status = 'finished')"
			. ' GROUP BY t.source_ref, t.day ORDER BY t.day, t.source_ref';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table() ), $args, array( self::table() ) ) ), ARRAY_A );
		$list = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'source_ref' => (string) $row['source_ref'],
				'day'        => (string) $row['day'],
			);
		}
		return $list;
	}

	/**
	 * Claim a booking's day for its no-show report: mark its tickets of that
	 * day as reported, so the next night does not tell its source again. The
	 * mark is the claim: only tickets not yet marked change, so when two runs
	 * of the daily job overlap, only the one that changed a row tells the
	 * source (#709). Only past days are marked, so no panel's board changes.
	 *
	 * @param string $source_ref The ticket's `source_ref`.
	 * @param string $day        The day, `Y-m-d`.
	 * @return bool Whether this call marked it, so the caller tells the source.
	 */
	public static function markNoShowSent( string $source_ref, string $day ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return 0 < (int) $wpdb->update(
			self::table(),
			array( 'noshow_sent' => 1 ),
			array(
				'source_ref'  => $source_ref,
				'day'         => $day,
				'noshow_sent' => 0,
			),
			array( '%d' ),
			array( '%s', '%s', '%d' )
		);
	}

	/**
	 * The ticket table's prefixed name.
	 */
	private static function table(): string {
		return Schema::table( Schema::TICKETS );
	}
}
