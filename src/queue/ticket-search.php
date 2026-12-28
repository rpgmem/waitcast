<?php
/**
 * Finding and forgetting tickets by person.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;
use WaitCast\Panel\Signal;

/**
 * The reads by person and the erasure: an account's tickets for the
 * personal-data export, the Tickets screen's search (#253), and the
 * privacy eraser's blanking of a ticket's name.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class TicketSearch {

	/**
	 * A page of the tickets tied to an account, oldest first, for the
	 * personal data exporter and eraser (#104).
	 *
	 * @param int $user   The account's id.
	 * @param int $limit  How many.
	 * @param int $offset How many to skip.
	 * @return list<Ticket>
	 */
	public static function forUser( int $user, int $limit, int $offset ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket is never read from a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', self::table(), $user, $limit, $offset ), ARRAY_A );
		return array_values( array_map( array( Tickets::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * One page of a day's tickets for WaitCast → Tickets (#109), in issue
	 * order, and how many match. Each filter that is set narrows the list:
	 * a location, a service or a status of 0 or empty is every one, and the
	 * name is matched by its keyed hash only.
	 *
	 * @param array{day: string, location: int, service: int, status: string, name_hash: string} $filter The checked filter.
	 * @param int                                                                                $limit  Rows a page.
	 * @param int                                                                                $offset Rows skipped.
	 * @return array{rows: list<Ticket>, total: int}
	 */
	public static function search( array $filter, int $limit, int $offset ): array {
		global $wpdb;
		$where = array( 'day = %s' );
		$args  = array( $filter['day'] );
		foreach ( array(
			'location'  => 'location_id = %d',
			'service'   => 'service_id = %d',
			'status'    => 'status = %s',
			'name_hash' => 'name_hash = %s',
		) as $key => $piece ) {
			if ( ! empty( $filter[ $key ] ) ) {
				$where[] = $piece;
				$args[]  = $filter[ $key ];
			}
		}
		$sql = 'FROM %i WHERE ' . implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table; the clause is built from the fixed pieces above and every value is a placeholder.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $sql, self::table(), ...$args ) );
		$rows  = $total > 0 ? $wpdb->get_results( $wpdb->prepare( 'SELECT * ' . $sql . ' ORDER BY issued_at ASC, id ASC LIMIT %d OFFSET %d', self::table(), ...array_merge( $args, array( $limit, $offset ) ) ), ARRAY_A ) : array();
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return array(
			'rows'  => array_values( array_map( array( Tickets::class, 'typed' ), is_array( $rows ) ? $rows : array() ) ),
			'total' => $total,
		);
	}

	/**
	 * Remove a ticket's name and its link to an account, keeping the ticket
	 * for the day's totals. The board's version moves, so a panel that shows
	 * names drops it at its next poll.
	 *
	 * @param int    $id    Ticket id.
	 * @param string $blank The encrypted empty name.
	 */
	public static function forget( int $id, string $blank ): bool {
		global $wpdb;
		Signal::markAll();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return false !== $wpdb->update(
			self::table(),
			array(
				'name_encrypted' => $blank,
				'name_hash'      => '',
				'user_id'        => null,
				'changed_at'     => Tickets::stamp(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * The ticket table's prefixed name.
	 */
	private static function table(): string {
		return Schema::table( Schema::TICKETS );
	}
}
