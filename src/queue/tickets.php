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
 * A ticket marked absent may go back to the queue (#346): `returned_at` says
 * when, and it is called once `return_calls` calls of its queue have
 * happened since; {@see self::firstWaiting()} leaves such a ticket out, so it
 * is reached only through {@see self::returnedWaiting()}.
 *
 * A ticket carried to a later day when its day was closed (#349) takes that
 * day as its `day`, keeps its code and token, and says where it came from in
 * `carried_from`; `carried_at` is the moment its wait counts from again,
 * the opening of the day it was carried to.
 *
 * @phpstan-type Ticket array{id: int, location_id: int, queue_id: int, service_id: int, day: string, number: int, code: string, type: string, status: string, name_encrypted: string, name_hash: string, user_id: int|null, source: string, source_ref: string, device_id: int|null, token_hash: string, desk_id: int|null, called_by: int|null, issued_at: int, called_at: int|null, finished_at: int|null, recalled_at: int|null, forwarded_from: int|null, forwarded: bool, near_sent: bool, changed_at: int, absences: int, returns: int, absent_at: int|null, absent_desk: int|null, returned_at: int|null, return_calls: int, carried_from: string|null, carried_at: int|null}
 */
final class Tickets {

	/**
	 * The columns read back as integers; `forwarded` and `near_sent` read as
	 * bools and the rest as strings.
	 */
	private const INTS = array( 'id', 'location_id', 'queue_id', 'service_id', 'number', 'user_id', 'device_id', 'desk_id', 'called_by', 'issued_at', 'called_at', 'finished_at', 'recalled_at', 'forwarded_from', 'changed_at', 'absences', 'returns', 'absent_at', 'absent_desk', 'returned_at', 'return_calls', 'carried_at' );

	/**
	 * Insert a ticket.
	 *
	 * @param array<string, int|string|null> $row Column => value.
	 * @return int The new id, 0 when the database refused it.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$row['changed_at'] = self::stamp();
		$formats           = array();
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
	 * One ticket of a day by the SHA-256 of its follow token.
	 *
	 * @param string $hash The token's hash.
	 * @param string $day  The day, `Y-m-d`; a ticket of another day is not found.
	 * @return Ticket|null
	 */
	public static function findByToken( string $hash, string $day ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s AND day = %s', self::table(), $hash, $day ), ARRAY_A );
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
	 * Whether a booking already gave a ticket today that is waiting, being
	 * served or finished; one marked absent leaves the booking usable again.
	 *
	 * @param string $source_ref The booking, `<source>:<ref>`.
	 * @param string $day        The day, `Y-m-d`.
	 */
	public static function bookedToday( string $source_ref, string $day ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE source = 'booking' AND source_ref = %s AND day = %s AND status IN ('issued', 'called', 'finished') LIMIT 1",
				self::table(),
				$source_ref,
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
	 * first, then the oldest. A ticket returned from absent is not one of
	 * them: it waits for its own turn ({@see self::returnedWaiting()}).
	 *
	 * @param int                       $queue  Queue id.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type`, `service_id` or `forwarded` to match, and `carried` (1) for the tickets carried from an earlier day only (#349).
	 * @return array{id: int, issued_at: int, forwarded: bool}|null
	 */
	public static function firstWaiting( int $queue, string $day, array $filter ): ?array {
		global $wpdb;
		$sql  = "SELECT id, issued_at, forwarded FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued' AND returned_at IS NULL";
		$args = array( self::table(), $queue, $day );
		if ( ! empty( $filter['carried'] ) ) {
			$sql .= ' AND carried_from IS NOT NULL';
		}
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id', 'forwarded' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sql .= ' ORDER BY forwarded DESC, issued_at, id LIMIT 1';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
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
	 * general one, the waiting priority, forwarded and carried ones for a
	 * priority one.
	 *
	 * @param int      $queue  Queue id.
	 * @param string   $day    The day, `Y-m-d`.
	 * @param string   $type   `general` or `priority`.
	 * @param int|null $before Count only tickets with a lower id, for a ticket already issued; for a ticket returned from absent, the calls it still waits for.
	 */
	public static function waitingAhead( int $queue, string $day, string $type, ?int $before = null ): int {
		global $wpdb;
		$returned = null === $before ? null : self::find( $before );
		if ( null !== $returned && null !== $returned['returned_at'] && TicketService::STATUS_ISSUED === $returned['status'] ) {
			// A returned ticket is called after the calls it waits for (#346),
			// never after more people than are waiting.
			$left   = max( 0, $returned['return_calls'] - self::callsSince( $queue, $day, $returned['returned_at'] ) );
			$others = max( 0, self::waitingFor( array( $queue ), $day, array() )['total'] - 1 );
			return min( $left, $others );
		}
		$sql  = "SELECT COUNT(*) FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued'";
		$args = array( self::table(), $queue, $day );
		if ( TicketService::TYPE_PRIORITY === $type ) {
			// A carried ticket goes before the day's own (#349).
			$sql .= " AND ( type = 'priority' OR forwarded = 1 OR carried_from IS NOT NULL )";
		}
		if ( null !== $before ) {
			$sql   .= ' AND id < %d';
			$args[] = $before;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * How many tickets of the queues' day a desk is serving now: called and
	 * not yet finished or marked absent (#144).
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 */
	public static function serving( array $queues, string $day ): int {
		global $wpdb;
		if ( ! $queues ) {
			return 0;
		}
		$sql  = 'SELECT COUNT(*) FROM %i WHERE day = %s AND status = %s AND queue_id IN (' . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day, TicketService::STATUS_CALLED ), $queues );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'total'    => is_array( $row ) ? (int) $row['total'] : 0,
			'priority' => is_array( $row ) ? (int) $row['priority'] : 0,
		);
	}

	/**
	 * Per queue, the tickets waiting, the priority ones among them and when
	 * the oldest was issued (a carried one from the opening of its day, #349): the Overview's "now" detail (#213). A queue with
	 * nobody waiting is absent.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 * @return array<int, array{waiting: int, priority: int, oldest: int}> By queue id.
	 */
	public static function queueWaits( array $queues, string $day ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql = "SELECT queue_id, COUNT(*) AS waiting, COALESCE(SUM(type = 'priority'), 0) AS priority, MIN(COALESCE(carried_at, issued_at)) AS oldest FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') GROUP BY queue_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table(), $day ), $queues ) ), ARRAY_A );
		$waits = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$waits[ (int) $row['queue_id'] ] = array(
				'waiting'  => (int) $row['waiting'],
				'priority' => (int) $row['priority'],
				'oldest'   => (int) $row['oldest'],
			);
		}
		return $waits;
	}

	/**
	 * The tickets waiting in a desk's queues, forwarded ones first, then the
	 * oldest: the console's list. It is the order of arrival, not a promise of
	 * the order of call, which also weighs priority.
	 *
	 * @param int[]                     $queues Queue ids.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type` or `service_id` to match.
	 * @param int                       $limit  How many.
	 * @phpstan-param list<int> $queues
	 * @return list<Ticket>
	 */
	public static function waitingList( array $queues, string $day, array $filter, int $limit ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql  = "SELECT * FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day ), $queues );
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sql   .= ' ORDER BY forwarded DESC, issued_at, id LIMIT %d';
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * The ticket a desk closed last on a day, finished or absent.
	 *
	 * @param int    $desk Desk id.
	 * @param string $day  The day, `Y-m-d`.
	 * @return Ticket|null
	 */
	public static function lastClosedAt( int $desk, string $day ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE desk_id = %d AND day = %s AND status IN ('finished', 'absent') ORDER BY called_at DESC, id DESC LIMIT 1", self::table(), $desk, $day ), ARRAY_A );
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * How many tickets of a location wait on a day, in every queue.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 */
	public static function waitingAtLocation( int $location, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE location_id = %d AND day = %s AND status = 'issued'", self::table(), $location, $day ) );
	}

	/**
	 * A location's figures of a day so far: tickets finished and marked
	 * absent (once returned too, #346), and
	 * the total and count of waits (issue to call; for a carried ticket, from
	 * the opening of its day, #349) and of services (call to finish).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array{finished: int, absent: int, wait_seconds: int, wait_count: int, service_seconds: int, service_count: int}
	 */
	public static function dayFigures( int $location, string $day ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(status = 'finished'), 0) AS finished, COALESCE(SUM(status = 'absent' OR absences > 0), 0) AS absent,
				COALESCE(SUM(CASE WHEN called_at IS NOT NULL THEN GREATEST(called_at, COALESCE(carried_at, issued_at)) - COALESCE(carried_at, issued_at) END), 0) AS wait_seconds,
				COALESCE(SUM(called_at IS NOT NULL), 0) AS wait_count,
				COALESCE(SUM(CASE WHEN status = 'finished' AND finished_at IS NOT NULL THEN GREATEST(finished_at, called_at) - called_at END), 0) AS service_seconds,
				COALESCE(SUM(status = 'finished' AND finished_at IS NOT NULL), 0) AS service_count
				FROM %i WHERE location_id = %d AND day = %s",
				self::table(),
				$location,
				$day
			),
			ARRAY_A
		);
		$out = array();
		foreach ( array( 'finished', 'absent', 'wait_seconds', 'wait_count', 'service_seconds', 'service_count' ) as $key ) {
			$out[ $key ] = is_array( $row ) ? (int) $row[ $key ] : 0;
		}
		/**
		 * The figures, each read as an integer above.
		 *
		 * @var array{finished: int, absent: int, wait_seconds: int, wait_count: int, service_seconds: int, service_count: int} $out
		 */
		return $out;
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'seconds' => is_array( $row ) ? (int) $row['seconds'] : 0,
			'count'   => is_array( $row ) ? (int) $row['count'] : 0,
		);
	}

	/**
	 * How many tickets of a queue's day were called at or after a moment:
	 * the calls a returned ticket waits for (#346). A ticket called again
	 * keeps its first call, so a call again does not count.
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 * @param int    $since The moment, Unix UTC seconds.
	 */
	public static function callsSince( int $queue, string $day, int $since ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE queue_id = %d AND day = %s AND called_at >= %d', self::table(), $queue, $day, $since ) );
	}

	/**
	 * The tickets of a queue's day that were returned from absent and wait
	 * again, in the order they were returned (#346), matching a desk's
	 * narrowing.
	 *
	 * @param int                       $queue  Queue id.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type` or `service_id` to match.
	 * @return list<array{id: int, issued_at: int, returned_at: int, return_calls: int, absent_desk: int|null}>
	 */
	public static function returnedWaiting( int $queue, string $day, array $filter ): array {
		global $wpdb;
		$sql  = "SELECT id, issued_at, returned_at, return_calls, absent_desk FROM %i WHERE queue_id = %d AND day = %s AND status = 'issued' AND returned_at IS NOT NULL";
		$args = array( self::table(), $queue, $day );
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sql .= ' ORDER BY returned_at, id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'           => (int) $row['id'],
				'issued_at'    => (int) $row['issued_at'],
				'returned_at'  => (int) $row['returned_at'],
				'return_calls' => (int) $row['return_calls'],
				'absent_desk'  => null === $row['absent_desk'] ? null : (int) $row['absent_desk'],
			);
		}
		return $out;
	}

	/**
	 * A desk's absent tickets of a day, and those returned that wait again,
	 * the latest first (#346): the console's Absent list.
	 *
	 * @param int[]                     $queues Queue ids.
	 * @param string                    $day    The day, `Y-m-d`.
	 * @param array<string, int|string> $filter `type` or `service_id` to match.
	 * @param int                       $limit  How many.
	 * @phpstan-param list<int> $queues
	 * @return list<Ticket>
	 */
	public static function absentList( array $queues, string $day, array $filter, int $limit ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql  = "SELECT * FROM %i WHERE day = %s AND ( status = 'absent' OR ( status = 'issued' AND returned_at IS NOT NULL ) ) AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day ), $queues );
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = $value;
		}
		$sql   .= ' ORDER BY COALESCE(returned_at, absent_at, 0) DESC, id DESC LIMIT %d';
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * One ticket by the SHA-256 of its follow token, whatever its day: the
	 * caller decides whether that day may still be followed. The token is
	 * unique, so at most one ticket matches.
	 *
	 * @param string $hash The token's hash.
	 * @return Ticket|null
	 */
	public static function findByTokenHash( string $hash ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', self::table(), $hash ), ARRAY_A );
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	/**
	 * How many tickets of a location's day a desk is serving now (#349).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 */
	public static function servingAtLocation( int $location, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE location_id = %d AND day = %s AND status = 'called'", self::table(), $location, $day ) );
	}

	/**
	 * The tickets of a location still waiting on its days before a day, in
	 * the order they were issued (#349): what closing a day, or the daily
	 * job, discards or carries. With `$before` the day after a day, that day
	 * alone is among them.
	 *
	 * @param int    $location Location id.
	 * @param string $before   The first day left out, `Y-m-d`.
	 * @return list<Ticket>
	 */
	public static function waitingBefore( int $location, string $before ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE location_id = %d AND day < %s AND status = 'issued' ORDER BY day, issued_at, id", self::table(), $location, $before ), ARRAY_A );
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Move a waiting ticket to a later day (#349), only while it still waits
	 * on the day it left: one conditional update, so two runs cannot both
	 * carry it. It keeps its code and token; a return to the queue it was
	 * waiting on (#346) is spent, and it is told of its turn again.
	 *
	 * @param int    $id     Ticket id.
	 * @param string $from   The day it waits on, `Y-m-d`.
	 * @param string $day    The day it goes to, `Y-m-d`.
	 * @param int    $at     The moment its wait counts from there, Unix UTC seconds.
	 * @param int    $number Its number on that day.
	 * @param string $code   Its code on that day: its own, unless the number changed.
	 * @return bool|null Whether this call moved it; null when the number is taken on that day.
	 */
	public static function carry( int $id, string $from, string $day, int $at, int $number, string $code ): ?bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET day = %s, number = %d, code = %s, carried_from = %s, carried_at = %d, returned_at = NULL, return_calls = 0, near_sent = 0, changed_at = %d WHERE id = %d AND day = %s AND status = 'issued' AND carried_from IS NULL",
				self::table(),
				$day,
				$number,
				$code,
				$from,
				$at,
				self::stamp(),
				$id,
				$from
			)
		);
		$wpdb->suppress_errors( $quiet );
		return false === $done ? null : 1 === $done;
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
		$set['changed_at'] = self::stamp();
		$formats           = array();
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
	 * The board's version for a location and day: the moment, in
	 * milliseconds, of the last change to any of its tickets, or 0. Every
	 * write here stamps `changed_at`, so a panel can ask this one indexed
	 * question and learn whether anything moved.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 */
	public static function boardVersion( int $location, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; the version is what decides whether a cache holds.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(changed_at) FROM %i WHERE location_id = %d AND day = %s', self::table(), $location, $day ) );
	}

	/**
	 * The latest calls of a day among some queues, the latest first: the
	 * ticket's last call is `recalled_at` when there is one.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @param int    $limit  How many.
	 * @phpstan-param list<int> $queues
	 * @return list<Ticket>
	 */
	public static function latestCalls( array $queues, string $day, int $limit ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql  = 'SELECT * FROM %i WHERE day = %s AND called_at IS NOT NULL AND queue_id IN (' . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') ORDER BY GREATEST(called_at, COALESCE(recalled_at, 0)) DESC, id DESC LIMIT %d';
		$args = array_merge( array( self::table(), $day ), $queues, array( $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
	}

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
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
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
		return array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) );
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
			'rows'  => array_values( array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() ) ),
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return false !== $wpdb->update(
			self::table(),
			array(
				'name_encrypted' => $blank,
				'name_hash'      => '',
				'user_id'        => null,
				'changed_at'     => self::stamp(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * The moment of a write, in milliseconds.
	 */
	private static function stamp(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * A row read from the table, typed.
	 *
	 * @param array<string, mixed> $row The row as the database returned it.
	 * @return Ticket
	 */
	private static function typed( array $row ): array {
		foreach ( $row as $column => $value ) {
			if ( 'forwarded' === $column || 'near_sent' === $column ) {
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
