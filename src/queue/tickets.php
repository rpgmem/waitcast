<?php
/**
 * The ticket table.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;

/**
 * Every query on `waitcast_tickets`. {@see TicketService} holds the rules;
 * this class only reads and writes, and never from a cache, because a ticket
 * changes state every few seconds while its queue moves.
 *
 * @phpstan-type Ticket array{id: int, location_id: int, queue_id: int, service_id: int, day: string, number: int, code: string, type: string, status: string, name_encrypted: string, name_hash: string, user_id: int|null, source: string, source_ref: string, token_hash: string, desk_id: int|null, called_by: int|null, issued_at: int, called_at: int|null, finished_at: int|null, recalled_at: int|null, forwarded_from: int|null, forwarded: bool}
 */
final class Tickets {

	/**
	 * The columns read back as integers; `forwarded` reads as a bool and the
	 * rest as strings.
	 */
	private const INTS = array( 'id', 'location_id', 'queue_id', 'service_id', 'number', 'user_id', 'desk_id', 'called_by', 'issued_at', 'called_at', 'finished_at', 'recalled_at', 'forwarded_from' );

	/**
	 * Insert a ticket.
	 *
	 * @param array<string, int|string|null> $row Column => value.
	 * @return int The new id, 0 when the database refused it.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$formats = array();
		foreach ( $row as $column => $value ) {
			$formats[] = in_array( $column, self::INTS, true ) || 'forwarded' === $column ? '%d' : '%s';
		}
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
		$done = $wpdb->insert( self::table(), $row, $formats );
		$wpdb->suppress_errors( $quiet );
		return false === $done ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * One ticket by id.
	 *
	 * @param int $id Ticket id.
	 * @return Ticket|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * Whether a service has a ticket waiting or being served under a name
	 * today.
	 *
	 * @param int    $service Service id.
	 * @param string $day     The day, `Y-m-d`.
	 * @param string $hash    The name's keyed hash.
	 */
	public static function activeWithName( int $service, string $day, string $hash ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE service_id = %d AND name_hash = %s AND day = %s AND status IN ('issued', 'called') LIMIT 1",
				self::table(),
				$service,
				$hash,
				$day
			)
		);
	}

	/**
	 * The ticket a desk is serving, if any.
	 *
	 * @param int $desk Desk id.
	 * @return Ticket|null
	 */
	public static function servingAt( int $desk ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE desk_id = %d AND status = 'called' ORDER BY called_at DESC LIMIT 1", self::table(), $desk ), ARRAY_A );
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * The first waiting ticket of a queue's day that matches: forwarded ones
	 * first, then the oldest.
	 *
	 * @param int                       $queue  Queue id.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type`, `service_id` or `forwarded` to match.
	 * @return array{id: int, issued_at: int, forwarded: bool}|null
	 */
	public static function firstWaiting( int $queue, string $day, array $filter ): ?array {
		global $wpdb;
		$sql  = "SELECT id, issued_at, forwarded FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued'";
		$args = array( self::table(), $queue, $day );
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id', 'forwarded' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sql .= ' ORDER BY forwarded DESC, issued_at, id LIMIT 1';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'id'        => (int) $row['id'],
			'issued_at' => (int) $row['issued_at'],
			'forwarded' => (bool) $row['forwarded'],
		);
	}

	/**
	 * How many general tickets a queue called today since its last priority
	 * call, which a ratio order compares with its N.
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 */
	public static function generalCallsSincePriority( int $queue, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE queue_id = %d AND day = %s AND type = 'general' AND called_at IS NOT NULL
				AND called_at > COALESCE( ( SELECT MAX(p.called_at) FROM %i p WHERE p.queue_id = %d AND p.day = %s AND p.type = 'priority' ), 0 )",
				self::table(),
				$queue,
				$day,
				self::table(),
				$queue,
				$day
			)
		);
	}

	/**
	 * How many tickets wait ahead in a queue's day: every waiting ticket for a
	 * general one, the waiting priority and forwarded ones for a priority one.
	 *
	 * @param int      $queue  Queue id.
	 * @param string   $day    The day, `Y-m-d`.
	 * @param string   $type   `general` or `priority`.
	 * @param int|null $before Count only tickets with a lower id, for a ticket already issued.
	 */
	public static function waitingAhead( int $queue, string $day, string $type, ?int $before = null ): int {
		global $wpdb;
		$sql  = "SELECT COUNT(*) FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued'";
		$args = array( self::table(), $queue, $day );
		if ( TicketService::TYPE_PRIORITY === $type ) {
			$sql .= " AND ( type = 'priority' OR forwarded = 1 )";
		}
		if ( null !== $before ) {
			$sql   .= ' AND id < %d';
			$args[] = $before;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * How many tickets a desk could call now from its queues' day, and how
	 * many of them are priority.
	 *
	 * @param int[]                     $queues Queue ids.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type` or `service_id` to match, the desk's narrowing.
	 * @phpstan-param list<int> $queues
	 * @return array{total: int, priority: int}
	 */
	public static function waitingFor( array $queues, string $day, array $filter ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array(
				'total'    => 0,
				'priority' => 0,
			);
		}
		$sql  = "SELECT COUNT(*) AS total, COALESCE(SUM(type = 'priority'), 0) AS priority FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day ), $queues );
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'total'    => is_array( $row ) ? (int) $row['total'] : 0,
			'priority' => is_array( $row ) ? (int) $row['priority'] : 0,
		);
	}

	/**
	 * The service time of a location's finished tickets on a day, of one
	 * service when given: total seconds from call to finish, and how many.
	 *
	 * @param int      $location Location id.
	 * @param string   $day      The day, `Y-m-d`.
	 * @param int|null $service  Service id, or null for the whole location.
	 * @return array{seconds: int, count: int}
	 */
	public static function serviceTime( int $location, string $day, ?int $service = null ): array {
		global $wpdb;
		$sql  = "SELECT COALESCE(SUM(GREATEST(finished_at, called_at) - called_at), 0) AS seconds, COUNT(*) AS count FROM %i
			WHERE location_id = %d AND day = %s AND status = 'finished' AND called_at IS NOT NULL AND finished_at IS NOT NULL";
		$args = array( self::table(), $location, $day );
		if ( null !== $service ) {
			$sql   .= ' AND service_id = %d';
			$args[] = $service;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'seconds' => is_array( $row ) ? (int) $row['seconds'] : 0,
			'count'   => is_array( $row ) ? (int) $row['count'] : 0,
		);
	}

	/**
	 * Move a ticket out of one status, only if it is still in it.
	 *
	 * The `WHERE status` is what keeps two desks from taking the same ticket:
	 * the second update matches no row, and its caller moves on to the next
	 * candidate.
	 *
	 * @param int                            $id   Ticket id.
	 * @param string                         $from The status it must still be in.
	 * @param array<string, int|string|null> $set  Column => value.
	 * @return bool Whether this call moved it.
	 */
	public static function claim( int $id, string $from, array $set ): bool {
		global $wpdb;
		$formats = array();
		foreach ( $set as $column => $value ) {
			$formats[] = in_array( $column, self::INTS, true ) || 'forwarded' === $column ? '%d' : '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		$changed = $wpdb->update(
			self::table(),
			$set,
			array(
				'id'     => $id,
				'status' => $from,
			),
			$formats,
			array( '%d', '%s' )
		);
		return 1 === $changed;
	}

	/**
	 * A row read from the table, typed.
	 *
	 * @param array<string, mixed> $row The row as the database returned it.
	 * @return Ticket
	 */
	private static function typed( array $row ): array {
		foreach ( $row as $column => $value ) {
			if ( 'forwarded' === $column ) {
				$row[ $column ] = (bool) $value;
			} elseif ( null !== $value && in_array( $column, self::INTS, true ) ) {
				$row[ $column ] = (int) $value;
			}
		}
		/**
		 * The row, its columns typed above.
		 *
		 * @var Ticket $row
		 */
		return $row;
	}

	/**
	 * The table's prefixed name.
	 */
	private static function table(): string {
		return Schema::table( Schema::TICKETS );
	}
}
