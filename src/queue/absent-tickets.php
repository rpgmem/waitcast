<?php
/**
 * The absent tickets a console lists.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;

/**
 * The console's Absent tab (#346, #510): the tickets of a desk's queues
 * marked absent today, returned or not, and how many there are. Read from
 * the table {@see Tickets} owns, never from a cache.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class AbsentTickets {

	/**
	 * A page of a desk's absent tickets of a day, and those returned that
	 * wait again, the latest first (#346, #534): the console's Absent list.
	 *
	 * @param int[]                $queues Queue ids.
	 * @param string               $day    The day, `Y-m-d`.
	 * @param array<string, mixed> $filter `type` or `service_id` to match, or `modes`, a desk's {@see Desks::modes()}.
	 * @param int                  $limit  How many.
	 * @param int                  $offset How many to skip.
	 * @phpstan-param list<int> $queues
	 * @return list<Ticket>
	 */
	public static function absentList( array $queues, string $day, array $filter, int $limit, int $offset = 0 ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		list( $sql, $args ) = self::absentWhere( 'SELECT *', $queues, $day, $filter );
		$sql               .= ' ORDER BY COALESCE(returned_at, absent_at, 0) DESC, id DESC LIMIT %d OFFSET %d';
		$args[]             = $limit;
		$args[]             = max( 0, $offset );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array_values( array_map( array( Tickets::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * How many tickets {@see self::absentList()} holds in all, and how many
	 * of them are still absent rather than returned (#534): the size of the
	 * list and the count on its tab.
	 *
	 * @param int[]                $queues Queue ids.
	 * @param string               $day    The day, `Y-m-d`.
	 * @param array<string, mixed> $filter `type` or `service_id` to match, or `modes`, a desk's {@see Desks::modes()}.
	 * @phpstan-param list<int> $queues
	 * @return array{total: int, absent: int}
	 */
	public static function absentCounts( array $queues, string $day, array $filter ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array(
				'total'  => 0,
				'absent' => 0,
			);
		}
		list( $sql, $args ) = self::absentWhere( "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'absent'), 0) AS absent", $queues, $day, $filter );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'total'  => is_array( $row ) ? (int) $row['total'] : 0,
			'absent' => is_array( $row ) ? (int) $row['absent'] : 0,
		);
	}

	/**
	 * The query of the Absent list without its order: what the page and the
	 * counts share, so the two can never disagree about which tickets it holds.
	 *
	 * @param string               $select The SELECT clause.
	 * @param int[]                $queues Queue ids, at least one.
	 * @param string               $day    The day, `Y-m-d`.
	 * @param array<string, mixed> $filter `type` or `service_id` to match, or `modes`, a desk's {@see Desks::modes()}.
	 * @phpstan-param non-empty-list<int> $queues
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function absentWhere( string $select, array $queues, string $day, array $filter ): array {
		$sql                   = $select . " FROM %i WHERE day = %s AND ( status = 'absent' OR ( status = 'issued' AND returned_at IS NOT NULL ) ) AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args                  = array_merge( array( self::table(), $day ), $queues );
		list( $narrow, $more ) = Tickets::narrowing( $filter );
		$sql                  .= $narrow;
		$args                  = array_merge( $args, $more );
		return array( $sql, $args );
	}

	/**
	 * The ticket table's prefixed name.
	 */
	private static function table(): string {
		return Schema::table( Schema::TICKETS );
	}
}
