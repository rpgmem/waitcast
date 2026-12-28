<?php
/**
 * The ticket table.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Panel\Signal;

/**
 * The repository of `waitcast_tickets`: the row's shape, its writes and the
 * reads the call order and the console run on. {@see TicketService} holds
 * the rules; this class only reads and writes, and never from a cache,
 * because a ticket changes state every few seconds while its queue moves.
 * The reads of one screen live beside it (#749): {@see AbsentTickets},
 * {@see TicketFigures}, {@see TicketNotices} and {@see TicketSearch}, which
 * type their rows through {@see self::typed()}.
 *
 * A ticket marked absent may go back to the queue (#346): `returned_at` says
 * when, and `return_behind` lists, comma-separated, the ids of the tickets it
 * waits behind (#365): the ones the call order would have called before its
 * place at the moment of the return. It is due once none of them still
 * waits in its queue ({@see CallSequence}).
 *
 * A ticket carried to a later day when its day was closed (#349) takes that
 * day as its `day`, keeps its code and token, and says where it came from in
 * `carried_from`; `carried_at` is the moment its wait counts from again,
 * the opening of the day it was carried to. It keeps its `issued_at`, so
 * the call order ranks it ahead of that day's own tickets of its type by
 * its earlier issue, and never ahead of a priority ticket, which the
 * priority rule decides before any age (#361).
 *
 * @phpstan-type Waiting array{id: int, queue_id: int, service_id: int, type: string, tier?: string, issued_at: int, forwarded: bool, returned_at: int|null, absent_desk: int|null, behind: list<int>}
 * @phpstan-type Ticket array{id: int, location_id: int, queue_id: int, service_id: int, day: string, number: int, code: string, sector: string, type: string, tier: string, status: string, name_encrypted: string, name_hash: string, user_id: int|null, source: string, source_ref: string, device_id: int|null, token_hash: string, desk_id: int|null, called_by: int|null, issued_at: int, called_at: int|null, finished_at: int|null, recalled_at: int|null, forwarded_from: int|null, forwarded: bool, forward_reason: string, forward_reason_label: string, near_sent: bool, changed_at: int, absences: int, returns: int, absent_at: int|null, absent_desk: int|null, returned_at: int|null, return_behind: string|null, carried_from: string|null, carried_at: int|null, noshow_sent: bool, reclassified: bool}
 */
final class Tickets {

	/**
	 * The columns read back as bools; {@see INTS} as integers and the rest
	 * as strings.
	 */
	private const FLAGS = array( 'forwarded', 'near_sent', 'noshow_sent', 'reclassified' );

	/**
	 * The integer columns.
	 */
	private const INTS = array( 'id', 'location_id', 'queue_id', 'service_id', 'number', 'user_id', 'device_id', 'desk_id', 'called_by', 'issued_at', 'called_at', 'finished_at', 'recalled_at', 'forwarded_from', 'changed_at', 'absences', 'returns', 'absent_at', 'absent_desk', 'returned_at', 'carried_at' );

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
			$formats[] = in_array( $column, self::INTS, true ) || in_array( $column, self::FLAGS, true ) ? '%d' : '%s';
		}
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
		$done = $wpdb->insert( self::table(), $row, $formats );
		$wpdb->suppress_errors( $quiet );
		if ( false === $done ) {
			return 0;
		}
		Signal::mark( (int) ( $row['location_id'] ?? 0 ) );
		return (int) $wpdb->insert_id;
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
	 * today, issued at or after a moment.
	 *
	 * @param int    $service Service id.
	 * @param string $day     The day, `Y-m-d`.
	 * @param string $hash    The name's keyed hash.
	 * @param int    $since   The earliest issue time that counts (Unix seconds).
	 */
	public static function activeWithName( int $service, string $day, string $hash, int $since ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE service_id = %d AND name_hash = %s AND day = %s AND status IN ('issued', 'called') AND issued_at >= %d LIMIT 1",
				self::table(),
				$service,
				$hash,
				$day,
				$since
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
	 * The tickets waiting in some queues' day, as the call order needs them
	 * (#365): in issue order, the earliest first.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 * @return list<Waiting>
	 */
	public static function waitingIn( array $queues, string $day ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql = "SELECT id, queue_id, service_id, type, tier, issued_at, forwarded, returned_at, absent_desk, return_behind FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') ORDER BY issued_at, id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table(), $day ), $queues ) ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$behind = array();
			foreach ( explode( ',', (string) $row['return_behind'] ) as $id ) {
				if ( ctype_digit( $id ) ) {
					$behind[] = (int) $id;
				}
			}
			$out[] = array(
				'id'          => (int) $row['id'],
				'queue_id'    => (int) $row['queue_id'],
				'service_id'  => (int) $row['service_id'],
				'type'        => (string) $row['type'],
				'tier'        => (string) $row['tier'],
				'issued_at'   => (int) $row['issued_at'],
				'forwarded'   => (bool) $row['forwarded'],
				'returned_at' => null === $row['returned_at'] ? null : (int) $row['returned_at'],
				'absent_desk' => null === $row['absent_desk'] ? null : (int) $row['absent_desk'],
				'behind'      => $behind,
			);
		}
		return $out;
	}

	/**
	 * Per queue, the general tickets called today since the queue's last
	 * priority call: what a "one priority after N general" rule compares
	 * with N (#365). Every call of the queue counts, whatever block of the
	 * call order it came from.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 * @return array<int, int> Queue id => general calls.
	 */
	public static function generalCallsSincePriority( array $queues, string $day ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql = 'SELECT queue_id, type FROM %i WHERE day = %s AND called_at IS NOT NULL AND queue_id IN (' . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') ORDER BY called_at, id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table(), $day ), $queues ) ), ARRAY_A );
		$counters = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$queue = (int) $row['queue_id'];

			$counters[ $queue ] = TicketService::TYPE_PRIORITY === $row['type'] ? 0 : ( $counters[ $queue ] ?? 0 ) + 1;
		}
		return $counters;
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
	 * How many tickets of some queues' day other than one are waiting or
	 * being served (#545).
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @param int    $except The ticket left out.
	 * @phpstan-param list<int> $queues
	 */
	public static function activeExcept( array $queues, string $day, int $except ): int {
		global $wpdb;
		if ( ! $queues ) {
			return 0;
		}
		$sql  = 'SELECT COUNT(*) FROM %i WHERE day = %s AND status IN (%s, %s) AND id <> %d AND queue_id IN (' . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day, TicketService::STATUS_ISSUED, TicketService::STATUS_CALLED, $except ), $queues );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * When a ticket of some queues' day other than one last moved (#545):
	 * the latest `changed_at`, in milliseconds, or null when none did.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @param int    $except The ticket left out.
	 * @phpstan-param list<int> $queues
	 */
	public static function lastMovedExcept( array $queues, string $day, int $except ): ?int {
		global $wpdb;
		if ( ! $queues ) {
			return null;
		}
		$sql  = 'SELECT MAX(changed_at) FROM %i WHERE day = %s AND id <> %d AND queue_id IN (' . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args = array_merge( array( self::table(), $day, $except ), $queues );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$last = $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
		return null === $last ? null : (int) $last;
	}

	/**
	 * How many tickets a desk could call now from its queues' day, and how
	 * many of them are priority, and those per priority level (#504): every
	 * level, in calling order and with its zero, a ticket whose level is gone
	 * counted with the last one, where it waits.
	 *
	 * @param int[]                $queues Queue ids.
	 * @param string               $day    The day, `Y-m-d`.
	 * @param array<string, mixed> $filter `type` or `service_id` to match, or `modes`, a desk's {@see Desks::modes()}.
	 * @phpstan-param list<int> $queues
	 * @return array{total: int, priority: int, tiers: array<string, int>}
	 */
	public static function waitingFor( array $queues, string $day, array $filter ): array {
		global $wpdb;
		$out = array(
			'total'    => 0,
			'priority' => 0,
			'tiers'    => array_fill_keys( PriorityTiers::ids(), 0 ),
		);
		if ( ! $queues ) {
			return $out;
		}
		$sql                   = "SELECT type, tier, COUNT(*) AS n FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ')';
		$args                  = array_merge( array( self::table(), $day ), $queues );
		list( $narrow, $more ) = self::narrowing( $filter );
		$sql                  .= $narrow;
		$args                  = array_merge( $args, $more );
		$sql                  .= ' GROUP BY type, tier';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$count         = (int) $row['n'];
			$out['total'] += $count;
			if ( TicketService::TYPE_PRIORITY !== $row['type'] ) {
				continue;
			}
			$out['priority']      += $count;
			$tier                  = PriorityTiers::resolve( (string) $row['tier'] )['id'];
			$out['tiers'][ $tier ] = ( $out['tiers'][ $tier ] ?? 0 ) + $count;
		}
		return $out;
	}

	/**
	 * Tickets by id, in the order the ids are given: a list the call order
	 * already ranked ({@see CallSequence::first()}). An id that is gone is
	 * left out.
	 *
	 * @param int[] $ids Ticket ids, in the order wanted.
	 * @phpstan-param list<int> $ids
	 * @return list<Ticket>
	 */
	public static function inOrder( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$sql = 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table() ), $ids ) ), ARRAY_A );
		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (int) $row['id'] ] = self::typed( $row );
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$out[] = $found[ $id ];
			}
		}
		return $out;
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
	 * The SQL a filter adds: `type` and `service_id` match their column, and
	 * a desk's `modes` (#581) leave out the services it does not serve and
	 * the general tickets of those it serves priority only.
	 *
	 * @param array<string, mixed> $filter The filter.
	 * @return array{0: string, 1: list<int|string>}
	 */
	public static function narrowing( array $filter ): array {
		$sql  = '';
		$args = array();
		foreach ( array_intersect_key( $filter, array_flip( array( 'type', 'service_id' ) ) ) as $column => $value ) {
			$sql   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $column;
			$args[] = is_int( $value ) ? $value : (string) $value;
		}
		$modes = is_array( $filter['modes'] ?? null ) ? $filter['modes'] : array();
		$none  = array_map( 'intval', array_keys( $modes, Desks::MODE_NONE, true ) );
		$only  = array_map( 'intval', array_keys( $modes, Desks::MODE_PRIORITY, true ) );
		if ( $none ) {
			$sql .= ' AND service_id NOT IN (' . implode( ', ', array_fill( 0, count( $none ), '%d' ) ) . ')';
			$args = array_merge( $args, $none );
		}
		if ( $only ) {
			$sql   .= ' AND ( type = %s OR service_id NOT IN (' . implode( ', ', array_fill( 0, count( $only ), '%d' ) ) . ') )';
			$args[] = TicketService::TYPE_PRIORITY;
			$args   = array_merge( $args, $only );
		}
		return array( $sql, $args );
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
	 * How many tickets of a queue are being served on a day (#579): what
	 * keeps its day from closing.
	 *
	 * @param int    $queue Queue id.
	 * @param string $day   The day, `Y-m-d`.
	 */
	public static function servingInQueue( int $queue, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE queue_id = %d AND day = %s AND status = 'called'", self::table(), $queue, $day ) );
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
	 * @return bool|null Whether this call moved it; null when the code is taken on that day.
	 */
	public static function carry( int $id, string $from, string $day, int $at, int $number, string $code ): ?bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET day = %s, number = %d, code = %s, carried_from = %s, carried_at = %d, returned_at = NULL, return_behind = NULL, near_sent = 0, changed_at = %d WHERE id = %d AND day = %s AND status = 'issued' AND carried_from IS NULL",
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
		if ( 1 === $done ) {
			Signal::markAll();
		}
		return false === $done ? null : 1 === $done;
	}

	/**
	 * How many tickets are pending, on any day: waiting or being served. A
	 * ticket carried to a later day counts, which is what keeps the priority
	 * levels and a location's numbering from changing under it (#502).
	 *
	 * @param int|null $location One location, or null for every one.
	 */
	public static function pending( ?int $location = null ): int {
		global $wpdb;
		$sql  = "SELECT COUNT(*) FROM %i WHERE status IN ('issued', 'called')";
		$args = array( self::table() );
		if ( null !== $location ) {
			$sql   .= ' AND location_id = %d';
			$args[] = $location;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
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
			$formats[] = in_array( $column, self::INTS, true ) || in_array( $column, self::FLAGS, true ) ? '%d' : '%s';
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
		if ( 1 !== $changed ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, by its primary key; a ticket is never read from a cache.
		Signal::mark( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT location_id FROM %i WHERE id = %d', self::table(), $id ) ) );
		return true;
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
	 * The moment of a write, in milliseconds.
	 */
	public static function stamp(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * A row read from the table, typed; the read classes beside this one
	 * type theirs here too.
	 *
	 * @param array<string, mixed> $row The row as the database returned it.
	 * @return Ticket
	 */
	public static function typed( array $row ): array {
		foreach ( $row as $column => $value ) {
			if ( in_array( $column, self::FLAGS, true ) ) {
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
