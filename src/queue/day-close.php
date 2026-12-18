<?php
/**
 * Closing a location's working day from the console.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WP_Error;

/**
 * Close the day (#349): an operator at a desk, or a manager, ends the
 * location's working day before its hours do, and says what becomes of the
 * tickets still waiting.
 *
 * - **Who.** A holder of `waitcast_manage_locations` always may. An operator
 *   may only where the location's `close_by_operators` is on, and, with
 *   `close_desk_rule` `last`, only from the last desk open today. Nobody may
 *   while a desk of the location is serving a ticket.
 * - **When it applies.** The close is recorded at once (`closed_day`,
 *   `closing_at`, `closing_mode`, `closing_by`), which stops issuing,
 *   calling and sitting down for that working day, but no ticket moves for
 *   {@see self::UNDO_SECONDS}: the closer, or a manager, may undo it, which
 *   restores the day exactly. After that, the first of the console, the
 *   issuer, the panel, the follow page, the daily job or the backup event
 *   {@see self::HOOK} settles it. Settling first clears `closing_at` by a
 *   conditional update, so an Undo and a settle never both win; each ticket
 *   then moves by a conditional update of its own, so two settles never move
 *   one twice.
 * - **What happens to the waiting.** `discard` makes them unattended; `carry`
 *   moves each to the location's next open day ({@see self::nextDay()}),
 *   keeping its code, its follow token and its queue: `carried_from` holds
 *   the day it was issued on, and it goes before the day's own tickets of
 *   its type, never before a priority ticket ({@see Tickets}, #361). A
 *   ticket is carried once, and a booking's never: those become
 *   unattended. The next day's numbering continues after the highest
 *   number carried into it, so no code repeats in a day
 *   ({@see Sequences::atLeast()}).
 * - **What it stops.** From the close, {@see LocationDay::closed()} holds
 *   for that working day only, and {@see OpeningHours::issuing()},
 *   {@see TicketService} (issue, call, return) and {@see Shift::closedUntil()}
 *   refuse.
 * - **A day nobody closed.** The daily job applies the location's default,
 *   its Normal queue block's `leftover` ({@see CallOrder::leftover()}, #365),
 *   to its leftovers ({@see self::carryLeftovers()}), or the
 *   mode chosen when the day was closed.
 *
 * @phpstan-import-type Ticket from Tickets
 */
final class DayClose {

	/**
	 * How long an Undo stays possible, in seconds. Nothing moves before.
	 */
	public const UNDO_SECONDS = 15;

	/**
	 * The backup event that settles a close when nothing asks after it. It
	 * carries the location id, so two locations never share one event.
	 */
	public const HOOK = 'waitcast_settle_close';

	/**
	 * How many days ahead the next open day is looked for. With none, the
	 * waiting tickets are discarded.
	 */
	public const HORIZON_DAYS = 60;

	/**
	 * Hook the backup event.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ), 10, 1 );
	}

	/**
	 * Remove every backup event. The deactivation hook, and uninstall's.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * The backup event's callback.
	 *
	 * @param mixed $location The location id.
	 */
	public static function handle( $location ): void {
		self::settleDue( time(), (int) $location );
	}

	/**
	 * Why a user may not close the day at their desk now, or null when they
	 * may.
	 *
	 * @param int                       $user The user.
	 * @param array<string, mixed>|null $desk The desk they hold today.
	 * @param int                       $now  The moment.
	 */
	public static function refusal( int $user, ?array $desk, int $now ): ?WP_Error {
		if ( null === $desk ) {
			return new WP_Error( 'waitcast_close_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$id       = (int) $desk['location_id'];
		$location = Locations::find( $id );
		if ( null === $location ) {
			return new WP_Error( 'waitcast_close_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( LocationDay::closed( $id, $now ) ) {
			return new WP_Error( 'waitcast_close_done', __( 'The day is already closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$manager = self::isManager( $user );
		if ( ! $manager && empty( $location['close_by_operators'] ) ) {
			return new WP_Error( 'waitcast_close_off', __( 'Only a manager may close the day at this location.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( Tickets::servingAtLocation( $id, LocationDay::day( $id, $now ) ) > 0 ) {
			return new WP_Error( 'waitcast_close_serving', __( 'A ticket is being served at this location. Finish it first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! $manager && Locations::CLOSE_ANY !== $location['close_desk_rule'] && self::otherOpenDesks( $desk, $now ) > 0 ) {
			return new WP_Error( 'waitcast_close_desks_open', __( 'Other desks are still open. The day is closed from the last open desk.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Close the day of the location of the user's desk.
	 *
	 * @param int    $user The user.
	 * @param string $mode `discard` or `carry`; empty for the location's default.
	 * @param int    $now  The moment.
	 * @return true|WP_Error
	 */
	public static function close( int $user, string $mode, int $now ): true|WP_Error {
		$desk    = Shift::desk( $user, $now );
		$refused = self::refusal( $user, $desk, $now );
		if ( null !== $refused || null === $desk ) {
			return $refused ?? new WP_Error( 'waitcast_close_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$id   = (int) $desk['location_id'];
		$mode = '' === $mode ? CallOrder::leftover( $id ) : $mode;
		if ( ! in_array( $mode, Locations::LEFTOVER_MODES, true ) ) {
			return new WP_Error( 'waitcast_close_mode', __( 'Choose what happens to the tickets still waiting.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! Locations::beginClose( $id, LocationDay::day( $id, $now ), $mode, $user, $now ) ) {
			return new WP_Error( 'waitcast_close_done', __( 'The day is already closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		wp_schedule_single_event( $now + self::UNDO_SECONDS + 1, self::HOOK, array( $id ) );
		return true;
	}

	/**
	 * Undo a close while its window lasts: only its closer or a manager.
	 *
	 * @param int $user The user.
	 * @param int $now  The moment.
	 * @return true|WP_Error
	 */
	public static function undo( int $user, int $now ): true|WP_Error {
		$desk = Shift::desk( $user, $now );
		if ( null === $desk ) {
			return new WP_Error( 'waitcast_close_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$id      = (int) $desk['location_id'];
		$pending = self::pending( $id );
		if ( null === $pending ) {
			return new WP_Error( 'waitcast_close_none', __( 'There is no close to undo.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $now >= $pending['at'] + self::UNDO_SECONDS ) {
			return new WP_Error( 'waitcast_close_late', __( 'It is too late to undo: the day is closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $pending['by'] !== $user && ! self::isManager( $user ) ) {
			return new WP_Error( 'waitcast_close_not_yours', __( 'Only whoever closed the day, or a manager, may undo it.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( ! Locations::undoClose( $id, $pending['at'] ) ) {
			return new WP_Error( 'waitcast_close_none', __( 'There is no close to undo.', 'waitcast' ), array( 'status' => 409 ) );
		}
		wp_clear_scheduled_hook( self::HOOK, array( $id ) );
		return true;
	}

	/**
	 * A location's close still in its Undo window or not yet settled.
	 *
	 * @param int $location Location id.
	 * @return array{at: int, mode: string, by: int}|null
	 */
	public static function pending( int $location ): ?array {
		$row = Locations::find( $location );
		if ( null === $row || null === ( $row['closing_at'] ?? null ) || '' === (string) $row['closing_at'] ) {
			return null;
		}
		return array(
			'at'   => (int) $row['closing_at'],
			'mode' => (string) ( $row['closing_mode'] ?? '' ),
			'by'   => (int) ( $row['closing_by'] ?? 0 ),
		);
	}

	/**
	 * Settle every close whose window has passed, and any ticket a closed
	 * day still holds; or only one location's.
	 *
	 * @param int      $now      The moment.
	 * @param int|null $location One location, or null for all.
	 */
	public static function settleDue( int $now, ?int $location = null ): void {
		$rows = null === $location ? Locations::where() : array_filter( array( Locations::find( $location ) ) );
		foreach ( $rows as $row ) {
			$id  = (int) $row['id'];
			$day = (string) ( $row['closed_day'] ?? '' );
			if ( '' === $day ) {
				continue;
			}
			$pending = self::pending( $id );
			if ( null !== $pending ) {
				if ( $now < $pending['at'] + self::UNDO_SECONDS || ! Locations::settleClose( $id, $pending['at'] ) ) {
					continue;
				}
			} elseif ( LocationDay::day( $id, $now ) !== $day ) {
				// A day gone by is the daily job's, which uses the same mode.
				continue;
			}
			self::apply( $id, $day, (string) ( $row['closing_mode'] ?? '' ), $now );
		}
	}

	/**
	 * Carry the leftovers of past days at the locations that carry them: the
	 * daily job's first step, before it marks what is left unattended. A day
	 * closed from the console keeps the mode chosen then; any other day takes
	 * the ticket's queue's own rule, or the location's default, its Normal
	 * queue block's `leftover` (#365, #577).
	 *
	 * @param int $now The moment.
	 * @return int How many tickets were carried.
	 */
	public static function carryLeftovers( int $now ): int {
		$carried = 0;
		foreach ( Locations::where() as $row ) {
			$id     = (int) $row['id'];
			$closed = (string) ( $row['closed_day'] ?? '' );
			$mode   = (string) ( $row['closing_mode'] ?? '' );
			foreach ( Tickets::waitingBefore( $id, LocationDay::day( $id, $now ) ) as $ticket ) {
				$chosen = $ticket['day'] === $closed && '' !== $mode ? $mode : self::leftover( $id, $ticket['queue_id'] );
				if ( Locations::LEFTOVER_CARRY === $chosen && self::carry( $ticket, $now ) ) {
					++$carried;
				}
			}
		}
		return $carried;
	}

	/**
	 * The working day a ticket of a day is carried to: the first day after
	 * it, and not before yesterday's, on which the location opens, within
	 * {@see self::HORIZON_DAYS}; null with none. A location with no hours
	 * opens every day that is not closed. Given its queue, the day that
	 * queue opens, by its own hours where it keeps them (#577).
	 *
	 * @param int      $location Location id.
	 * @param string   $day      The ticket's day, `Y-m-d`.
	 * @param int      $now      The moment.
	 * @param int|null $queue    The ticket's queue, or null for any of them.
	 */
	public static function nextDay( int $location, string $day, int $now, ?int $queue = null ): ?string {
		$from = max( $day, LocationDay::shift( LocationDay::day( $location, $now ), -1 ) );
		for ( $i = 1; $i <= self::HORIZON_DAYS; $i++ ) {
			$next = LocationDay::shift( $from, $i );
			if ( OpeningHours::opensOn( $location, $next, $queue ) ) {
				return $next;
			}
		}
		return null;
	}

	/**
	 * What the console shows about closing the day at a desk. `offered` is
	 * whether Close the day is the user's at all: a manager's always, an
	 * operator's only where the location lets operators close (#355); not
	 * offered, the console shows no entry, while `pending` and `closed`
	 * still tell every operator what the day became.
	 *
	 * @param int                  $user The user.
	 * @param array<string, mixed> $desk The desk they hold.
	 * @param int                  $now  The moment.
	 * @return array{offered: bool, allowed: bool, refusal: string|null, waiting: int, open_desks: int, default_mode: string, pending: array{mode: string, seconds_left: int, by_me: bool, can_undo: bool}|null, closed: bool}
	 */
	public static function view( int $user, array $desk, int $now ): array {
		$id       = (int) $desk['location_id'];
		$location = Locations::find( $id );
		$refused  = self::refusal( $user, $desk, $now );
		$pending  = self::pending( $id );
		$closed   = LocationDay::closed( $id, $now );
		$view     = null;
		if ( $closed && null !== $pending ) {
			$left = max( 0, $pending['at'] + self::UNDO_SECONDS - $now );
			$mine = $pending['by'] === $user;
			$view = array(
				'mode'         => $pending['mode'],
				'seconds_left' => $left,
				'by_me'        => $mine,
				'can_undo'     => $left > 0 && ( $mine || self::isManager( $user ) ),
			);
		}
		return array(
			'offered'      => self::isManager( $user ) || ! empty( $location['close_by_operators'] ),
			'allowed'      => null === $refused,
			'refusal'      => null === $refused ? null : (string) $refused->get_error_code(),
			'waiting'      => Tickets::waitingAtLocation( $id, LocationDay::day( $id, $now ) ),
			'open_desks'   => self::otherOpenDesks( $desk, $now ),
			'default_mode' => CallOrder::leftover( $id ),
			'pending'      => $view,
			'closed'       => $closed && null === $view,
		);
	}

	/**
	 * Whether a user manages locations, and so may always close and undo.
	 *
	 * @param int $user The user.
	 */
	private static function isManager( int $user ): bool {
		return user_can( $user, Roles::MANAGE_LOCATIONS );
	}

	/**
	 * Apply a closed day's mode to the tickets it still holds.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The closed day.
	 * @param string $mode     `discard` or `carry`.
	 * @param int    $now      The moment.
	 */
	private static function apply( int $location, string $day, string $mode, int $now ): void {
		foreach ( Tickets::waitingBefore( $location, LocationDay::shift( $day, 1 ) ) as $ticket ) {
			if ( $ticket['day'] !== $day ) {
				continue;
			}
			if ( Locations::LEFTOVER_CARRY === $mode ) {
				self::carry( $ticket, $now );
			} else {
				self::leaveUnattended( $ticket['id'] );
			}
		}
	}

	/**
	 * Carry one ticket to its location's next open day. A booking's ticket,
	 * one carried before, or one with no open day ahead is not carried: it
	 * becomes unattended. The carried one keeps its number and code unless
	 * the day already gave the code away; then it takes the next number,
	 * and its code follows, so codes never repeat within a day.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int                  $now    The moment.
	 * @phpstan-param Ticket $ticket
	 * @return bool Whether it was carried.
	 */
	private static function carry( array $ticket, int $now ): bool {
		$target = self::carryDay( $ticket, $now );
		if ( null === $target ) {
			self::leaveUnattended( $ticket['id'] );
			return false;
		}
		// The wait starts again when the day it is served on opens.
		$at       = OpeningHours::opensAt( $ticket['location_id'], $target, $ticket['queue_id'] ) ?? LocationDay::start( $ticket['location_id'], $target );
		$location = Locations::find( $ticket['location_id'] );
		$kind     = Sequences::kind( $location ?? array(), $ticket['type'], $ticket['sector'] );
		Sequences::atLeast( $ticket['location_id'], $target, $ticket['number'], $kind );
		$done = Tickets::carry( $ticket['id'], $ticket['day'], $target, $at, $ticket['number'], $ticket['code'] );
		if ( null === $done ) {
			// The day already gave the number away: the next one, and the code
			// follows it, so no two tickets of the day share a code.
			$number = Sequences::next( $ticket['location_id'], $target, $kind );
			$code   = (string) preg_replace( '/\d+$/', sprintf( '%03d', $number ), $ticket['code'] );
			$done   = Tickets::carry( $ticket['id'], $ticket['day'], $target, $at, $number, $code );
		}
		if ( true !== $done ) {
			return false;
		}
		$moved = Tickets::find( $ticket['id'] );
		if ( null !== $moved ) {
			TicketEvents::fire( $moved, TicketEvents::CARRY, TicketService::STATUS_ISSUED );
		}
		return true;
	}

	/**
	 * The day a ticket would be carried to: its queue's next open day, or
	 * null for a booking's ticket, one carried before, or none ahead.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int                  $now    The moment.
	 * @phpstan-param Ticket $ticket
	 */
	public static function carryDay( array $ticket, int $now ): ?string {
		return '' === $ticket['source_ref'] && null === $ticket['carried_from']
			? self::nextDay( $ticket['location_id'], $ticket['day'], $now, $ticket['queue_id'] )
			: null;
	}

	/**
	 * Carry a ticket forwarded to a queue whose day is over (#577): it waits
	 * for that queue's next open day. Not carried, it is left unattended.
	 *
	 * @param int $ticket Ticket id, waiting in its new queue.
	 * @param int $now    The moment.
	 * @return bool Whether it was carried.
	 */
	public static function carryForwarded( int $ticket, int $now ): bool {
		$row = Tickets::find( $ticket );
		return null !== $row && TicketService::STATUS_ISSUED === $row['status'] && self::carry( $row, $now );
	}

	/**
	 * What becomes of a queue's leftovers when the day closes by itself: the
	 * queue's own rule, or the location's (#577).
	 *
	 * @param int $location Location id.
	 * @param int $queue    Queue id.
	 */
	public static function leftover( int $location, int $queue ): string {
		$row = Queues::find( $queue );
		$own = null === $row ? '' : (string) $row['leftover'];
		return Queues::LEFTOVER_LOCATION === $own ? CallOrder::leftover( $location ) : $own;
	}

	/**
	 * Leave a waiting ticket of a closed day unattended, and tell whoever
	 * listens when it moved ({@see TicketEvents}, #487).
	 *
	 * @param int $ticket Ticket id.
	 */
	private static function leaveUnattended( int $ticket ): void {
		if ( Tickets::claim( $ticket, TicketService::STATUS_ISSUED, array( 'status' => TicketService::STATUS_UNATTENDED ) ) ) {
			TicketEvents::fire( $ticket, TicketEvents::UNATTENDED, TicketService::STATUS_ISSUED );
		}
	}

	/**
	 * How many other desks of a desk's location are open today.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @param int                  $now  The moment.
	 */
	private static function otherOpenDesks( array $desk, int $now ): int {
		global $wpdb;
		$location = (int) $desk['location_id'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; whether a desk is open now is never read from a cache.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE location_id = %d AND id <> %d AND is_open = 1 AND opened_at >= %d', Schema::table( Schema::DESKS ), $location, (int) $desk['id'], Shift::dayStart( $now, $location ) ) );
	}
}
