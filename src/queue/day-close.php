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
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WP_Error;

/**
 * Close the day (#349, #579): a manager ends a location's working day before
 * its hours do, or one queue's, and an operator at a desk may end a queue's
 * once its hours are over; each says what becomes of the tickets still
 * waiting.
 *
 * - **Who.** A holder of `waitcast_manage_locations` closes the location's
 *   day or any queue's, at any time, from the console or the admin. An
 *   operator closes only a queue their desk serves, only where the
 *   location's `close_by_operators` is on, only once that queue's closing
 *   time today has passed, and, with `close_desk_rule` `last`, only from the
 *   last open desk serving it. A day whose hours never stop (a location
 *   with none) is closed by nobody: it ends at the turnover. Nobody closes
 *   a queue while one of its tickets is being served, nor the location
 *   while any is.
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
 *   moves each to its queue's next open day ({@see self::nextDay()}),
 *   keeping its code, its follow token and its queue: `carried_from` holds
 *   the day it was issued on, and it goes before the day's own tickets of
 *   its type, never before a priority ticket ({@see Tickets}, #361). A
 *   ticket is carried once, and a booking's never: those become
 *   unattended. The next day's numbering continues after the highest
 *   number carried into it, so no code repeats in a day
 *   ({@see Sequences::atLeast()}).
 * - **What it stops.** From the close, {@see LocationDay::closed()} (or
 *   {@see LocationDay::queueClosed()} for a queue) holds for that working
 *   day only, and {@see OpeningHours::issuing()}, {@see TicketService}
 *   (issue, call, return, forward) and {@see Shift::closedUntil()} refuse;
 *   a desk calls only its queues still open ({@see Desks::openQueues()}).
 *   Once settled, the desks left with no open queue are released
 *   ({@see Shift::releaseClosed()}).
 * - **A day nobody closed.** The daily job applies the location's default,
 *   its Normal queue block's `leftover` ({@see CallOrder::leftover()}, #365),
 *   to its leftovers ({@see self::carryLeftovers()}), or the
 *   mode chosen when the day was closed.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Offer array{queue: int, name: string, allowed: bool, refusal: string|null, why: string, waiting: int, open_desks: int, default_mode: string}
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
	 * Why a user may not close a day from their desk now, or null when they
	 * may: the location's with `$queue` 0, else that queue's (#579).
	 *
	 * @param int                       $user  The user.
	 * @param array<string, mixed>|null $desk  The desk they hold today.
	 * @param int                       $now   The moment.
	 * @param int                       $queue The queue, or 0 for the location.
	 */
	public static function refusal( int $user, ?array $desk, int $now, int $queue = 0 ): ?WP_Error {
		return null === $desk ? self::noDesk() : self::refusalAt( $user, (int) $desk['location_id'], $queue, $now, $desk );
	}

	/**
	 * Why a user may not close a location's day, or one of its queues', now;
	 * null when they may. The rules are the class's; `$desk` is the
	 * operator's, which a queue's close from the console needs, and null
	 * from the admin, where only a manager closes.
	 *
	 * @param int                       $user     The user.
	 * @param int                       $location Location id.
	 * @param int                       $queue    The queue, or 0 for the location.
	 * @param int                       $now      The moment.
	 * @param array<string, mixed>|null $desk     The desk the user holds today.
	 */
	public static function refusalAt( int $user, int $location, int $queue, int $now, ?array $desk = null ): ?WP_Error {
		$row    = Locations::find( $location );
		$target = $queue > 0 ? Queues::find( $queue ) : null;
		if ( null === $row || ( $queue > 0 && ( null === $target || (int) $target['location_id'] !== $location ) ) ) {
			return new WP_Error( 'waitcast_close_unknown', __( 'This location or queue does not exist.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$manager = self::isManager( $user );
		if ( 0 === $queue && ! $manager ) {
			return new WP_Error( 'waitcast_close_manager', __( 'Only a manager closes the location\'s day.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( ! $manager && empty( $row['close_by_operators'] ) ) {
			return new WP_Error( 'waitcast_close_off', __( 'Only a manager may close a queue\'s day at this location.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( ! $manager && ( null === $desk || ! in_array( $queue, Desks::servedQueues( $desk ), true ) ) ) {
			return new WP_Error( 'waitcast_close_not_served', __( 'Your desk does not serve this queue.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$day = LocationDay::day( $location, $now );
		if ( LocationDay::closed( $location, $now ) || ( $queue > 0 && LocationDay::queueClosedDay( $queue ) === $day ) ) {
			return new WP_Error( 'waitcast_close_done', __( 'The day is already closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( OpeningHours::endless( $location, $queue ) ) {
			return new WP_Error( 'waitcast_close_endless', __( 'This day has no closing time: it ends at the turnover.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ( $queue > 0 ? Tickets::servingInQueue( $queue, $day ) : Tickets::servingAtLocation( $location, $day ) ) > 0 ) {
			return new WP_Error( 'waitcast_close_serving', __( 'A ticket is being served. Finish it first.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $manager || null === $desk ) {
			return null;
		}
		$closes = OpeningHours::closesAt( $location, $now, $queue );
		if ( null !== $closes && $now < $closes ) {
			return new WP_Error(
				'waitcast_close_early',
				/* translators: %s: the time the queue closes today. */
				sprintf( __( 'This queue closes at %s. Its day can be closed after that.', 'waitcast' ), (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $closes ) ),
				array( 'status' => 409 )
			);
		}
		if ( Locations::CLOSE_ANY !== $row['close_desk_rule'] && self::otherOpenDesks( $desk, $now, $queue ) > 0 ) {
			return new WP_Error( 'waitcast_close_desks_open', __( 'Other desks of this queue are still open. Its day is closed from the last open desk.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Close a day from the user's desk: its location's with `$queue` 0, a
	 * manager's alone, else that queue's (#579).
	 *
	 * @param int    $user  The user.
	 * @param string $mode  `discard` or `carry`; empty for the default.
	 * @param int    $now   The moment.
	 * @param int    $queue The queue, or 0 for the location.
	 * @return true|WP_Error
	 */
	public static function close( int $user, string $mode, int $now, int $queue = 0 ): true|WP_Error {
		$desk = Shift::desk( $user, $now );
		return null === $desk ? self::noDesk() : self::closeAt( $user, (int) $desk['location_id'], $queue, $mode, $now, $desk );
	}

	/**
	 * Close a location's day, or one of its queues', for the user: from the
	 * console with their desk, or from the admin without one. Empty, the
	 * mode is the queue's leftover rule, or the location's.
	 *
	 * @param int                       $user     The user.
	 * @param int                       $location Location id.
	 * @param int                       $queue    The queue, or 0 for the location.
	 * @param string                    $mode     `discard`, `carry` or empty.
	 * @param int                       $now      The moment.
	 * @param array<string, mixed>|null $desk     The desk the user holds today.
	 * @return true|WP_Error
	 */
	public static function closeAt( int $user, int $location, int $queue, string $mode, int $now, ?array $desk = null ): true|WP_Error {
		$refused = self::refusalAt( $user, $location, $queue, $now, $desk );
		if ( null !== $refused ) {
			return $refused;
		}
		$mode = '' === $mode ? self::defaultMode( $location, $queue ) : $mode;
		if ( ! in_array( $mode, Locations::LEFTOVER_MODES, true ) ) {
			return new WP_Error( 'waitcast_close_mode', __( 'Choose what happens to the tickets still waiting.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$day   = LocationDay::day( $location, $now );
		$begun = $queue > 0 ? Queues::beginClose( $queue, $day, $mode, $user, $now ) : Locations::beginClose( $location, $day, $mode, $user, $now );
		if ( ! $begun ) {
			return new WP_Error( 'waitcast_close_done', __( 'The day is already closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		wp_schedule_single_event( $now + self::UNDO_SECONDS + 1, self::HOOK, array( $location ) );
		return true;
	}

	/**
	 * Undo a close from the user's desk while its window lasts: only its
	 * closer or a manager.
	 *
	 * @param int $user  The user.
	 * @param int $now   The moment.
	 * @param int $queue The queue, or 0 for the location.
	 * @return true|WP_Error
	 */
	public static function undo( int $user, int $now, int $queue = 0 ): true|WP_Error {
		$desk = Shift::desk( $user, $now );
		return null === $desk ? self::noDesk() : self::undoAt( $user, (int) $desk['location_id'], $queue, $now );
	}

	/**
	 * Undo a location's close, or a queue's, while its window lasts.
	 *
	 * @param int $user     The user.
	 * @param int $location Location id.
	 * @param int $queue    The queue, or 0 for the location.
	 * @param int $now      The moment.
	 * @return true|WP_Error
	 */
	public static function undoAt( int $user, int $location, int $queue, int $now ): true|WP_Error {
		$pending = self::pending( $location, $queue );
		if ( null === $pending ) {
			return new WP_Error( 'waitcast_close_none', __( 'There is no close to undo.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $now >= $pending['at'] + self::UNDO_SECONDS ) {
			return new WP_Error( 'waitcast_close_late', __( 'It is too late to undo: the day is closed.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $pending['by'] !== $user && ! self::isManager( $user ) ) {
			return new WP_Error( 'waitcast_close_not_yours', __( 'Only whoever closed the day, or a manager, may undo it.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$undone = $queue > 0 ? Queues::undoClose( $queue, $pending['at'] ) : Locations::undoClose( $location, $pending['at'] );
		if ( ! $undone ) {
			return new WP_Error( 'waitcast_close_none', __( 'There is no close to undo.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( ! self::anyPending( $location ) ) {
			wp_clear_scheduled_hook( self::HOOK, array( $location ) );
		}
		return true;
	}

	/**
	 * A location's close, or one of its queues', still in its Undo window or
	 * not yet settled.
	 *
	 * @param int $location Location id.
	 * @param int $queue    The queue, or 0 for the location.
	 * @return array{at: int, mode: string, by: int}|null
	 */
	public static function pending( int $location, int $queue = 0 ): ?array {
		$row = $queue > 0 ? Queues::find( $queue ) : Locations::find( $location );
		if ( null === $row || ( $queue > 0 && (int) $row['location_id'] !== $location ) ) {
			return null;
		}
		return self::pendingIn( $row );
	}

	/**
	 * The pending close a location's or a queue's row records.
	 *
	 * @param array<string, mixed> $row The row.
	 * @return array{at: int, mode: string, by: int}|null
	 */
	private static function pendingIn( array $row ): ?array {
		if ( null === ( $row['closing_at'] ?? null ) || '' === (string) $row['closing_at'] ) {
			return null;
		}
		return array(
			'at'   => (int) $row['closing_at'],
			'mode' => (string) ( $row['closing_mode'] ?? '' ),
			'by'   => (int) ( $row['closing_by'] ?? 0 ),
		);
	}

	/**
	 * Whether any close of a location, its own or a queue's, is pending.
	 *
	 * @param int $location Location id.
	 */
	private static function anyPending( int $location ): bool {
		if ( null !== self::pending( $location ) ) {
			return true;
		}
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $queue ) {
			if ( null !== self::pendingIn( $queue ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Settle every close whose window has passed, and any ticket a closed
	 * day still holds, the location's and its queues' (#579); or only one
	 * location's.
	 *
	 * @param int      $now      The moment.
	 * @param int|null $location One location, or null for all.
	 */
	public static function settleDue( int $now, ?int $location = null ): void {
		$rows = null === $location ? Locations::where() : array_filter( array( Locations::find( $location ) ) );
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			self::settleRow( $id, 0, $row, $now );
			foreach ( Queues::where( array( 'location_id' => $id ) ) as $queue ) {
				self::settleRow( $id, (int) $queue['id'], $queue, $now );
			}
		}
	}

	/**
	 * Settle one location's close or one queue's, when its window passed.
	 *
	 * @param int                  $location Location id.
	 * @param int                  $queue    The queue, or 0 for the location.
	 * @param array<string, mixed> $row      Its row.
	 * @param int                  $now      The moment.
	 */
	private static function settleRow( int $location, int $queue, array $row, int $now ): void {
		$day = (string) ( $row['closed_day'] ?? '' );
		if ( '' === $day ) {
			return;
		}
		$pending = self::pendingIn( $row );
		if ( null !== $pending ) {
			if ( $now < $pending['at'] + self::UNDO_SECONDS ) {
				return;
			}
			$settled = $queue > 0 ? Queues::settleClose( $queue, $pending['at'] ) : Locations::settleClose( $location, $pending['at'] );
			if ( ! $settled ) {
				return;
			}
		} elseif ( LocationDay::day( $location, $now ) !== $day ) {
			// A day gone by is the daily job's, which uses the same mode.
			return;
		}
		self::apply( $location, $day, (string) ( $row['closing_mode'] ?? '' ), $now, $queue );
	}

	/**
	 * Carry the leftovers of past days at the locations that carry them: the
	 * daily job's first step, before it marks what is left unattended. A day
	 * closed early keeps the mode chosen then, the location's close before a
	 * queue's (#579); any other day takes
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
				$queue  = Queues::find( $ticket['queue_id'] );
				$chosen = match ( true ) {
					$closed === $ticket['day'] && '' !== $mode => $mode,
					null !== $queue && (string) ( $queue['closed_day'] ?? '' ) === $ticket['day'] && '' !== (string) $queue['closing_mode'] => (string) $queue['closing_mode'],
					default => self::leftover( $id, $ticket['queue_id'] ),
				};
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
	 * What the console shows about closing days at a desk (#349, #579).
	 *
	 * - `location`: closing the location's day, a manager's alone; null for
	 *   anyone else, and while the location's hours never stop.
	 * - `queues`: the queues whose day the user may be offered to close, a
	 *   manager's every queue of the location and an operator's the desk's,
	 *   only where the location lets operators close (#355); none whose
	 *   hours never stop, nor one already closed. Each says whether it may
	 *   close now and, when not, why in words.
	 * - `pending`: the closes still in their Undo window, the location's and
	 *   those queues'.
	 * - `closed`: whether the location's day is closed and settled;
	 *   `closed_queues` the desk's queues whose day is closed, pending or
	 *   not, and `open_queues` the desk's that still call.
	 *
	 * @param int                  $user The user.
	 * @param array<string, mixed> $desk The desk they hold.
	 * @param int                  $now  The moment.
	 * @return array{location: Offer|null, queues: list<Offer>, pending: list<array{queue: int, name: string, mode: string, seconds_left: int, by_me: bool, can_undo: bool}>, closed: bool, closed_queues: list<string>, open_queues: list<string>}
	 */
	public static function view( int $user, array $desk, int $now ): array {
		$id       = (int) $desk['location_id'];
		$location = Locations::find( $id ) ?? array();
		$manager  = self::isManager( $user );
		$day      = LocationDay::day( $id, $now );
		$served   = Desks::servedQueues( $desk );
		$names    = array();
		$offers   = array();
		$pending  = array();
		foreach ( Queues::where( array( 'location_id' => $id ), 'position' ) as $queue ) {
			$qid           = (int) $queue['id'];
			$names[ $qid ] = (string) $queue['name'];
			if ( ! $manager && ! in_array( $qid, $served, true ) ) {
				continue;
			}
			$waiting = self::pendingIn( $queue );
			if ( null !== $waiting ) {
				$pending[] = self::pendingView( $user, $qid, $names[ $qid ], $waiting, $now );
			}
			if ( ( $manager || ! empty( $location['close_by_operators'] ) ) && LocationDay::queueClosedDay( $qid ) !== $day && ! OpeningHours::endless( $id, $qid ) ) {
				$offers[] = self::offer( $user, $desk, $id, $qid, $names[ $qid ], $now );
			}
		}
		$own = self::pending( $id );
		if ( null !== $own ) {
			array_unshift( $pending, self::pendingView( $user, 0, (string) ( $location['name'] ?? '' ), $own, $now ) );
		}
		$shut  = LocationDay::closed( $id, $now );
		$state = array(
			'closed' => array(),
			'open'   => array(),
		);
		foreach ( $served as $qid ) {
			$key                   = LocationDay::queueClosedOn( $id, $qid, $day ) ? 'closed' : 'open';
			$state[ $key ][ $qid ] = $names[ $qid ] ?? '';
		}
		return array(
			'location'      => $manager && ! $shut && ! OpeningHours::endless( $id ) ? self::offer( $user, $desk, $id, 0, (string) ( $location['name'] ?? '' ), $now ) : null,
			'queues'        => $offers,
			'pending'       => $pending,
			'closed'        => $shut && null === $own,
			'closed_queues' => array_values( $state['closed'] ),
			'open_queues'   => array_values( $state['open'] ),
		);
	}

	/**
	 * What closing one day would be for the console: whether it may now,
	 * why not in words, what still waits, the other open desks and the
	 * mode it starts on.
	 *
	 * @param int                  $user     The user.
	 * @param array<string, mixed> $desk     Their desk.
	 * @param int                  $location Location id.
	 * @param int                  $queue    The queue, or 0 for the location.
	 * @param string               $name     Its name.
	 * @param int                  $now      The moment.
	 * @phpstan-return Offer
	 */
	private static function offer( int $user, array $desk, int $location, int $queue, string $name, int $now ): array {
		$refused = self::refusalAt( $user, $location, $queue, $now, $desk );
		$day     = LocationDay::day( $location, $now );
		return array(
			'queue'        => $queue,
			'name'         => $name,
			'allowed'      => null === $refused,
			'refusal'      => null === $refused ? null : (string) $refused->get_error_code(),
			'why'          => null === $refused ? '' : $refused->get_error_message(),
			'waiting'      => $queue > 0 ? Tickets::waitingFor( array( $queue ), $day, array() )['total'] : Tickets::waitingAtLocation( $location, $day ),
			'open_desks'   => self::otherOpenDesks( $desk, $now, $queue ),
			'default_mode' => self::defaultMode( $location, $queue ),
		);
	}

	/**
	 * A pending close as the console shows it.
	 *
	 * @param int                                   $user    The user.
	 * @param int                                   $queue   The queue, or 0 for the location.
	 * @param string                                $name    Its name.
	 * @param array{at: int, mode: string, by: int} $pending The close.
	 * @param int                                   $now     The moment.
	 * @return array{queue: int, name: string, mode: string, seconds_left: int, by_me: bool, can_undo: bool}
	 */
	private static function pendingView( int $user, int $queue, string $name, array $pending, int $now ): array {
		$left = max( 0, $pending['at'] + self::UNDO_SECONDS - $now );
		$mine = $pending['by'] === $user;
		return array(
			'queue'        => $queue,
			'name'         => $name,
			'mode'         => $pending['mode'],
			'seconds_left' => $left,
			'by_me'        => $mine,
			'can_undo'     => $left > 0 && ( $mine || self::isManager( $user ) ),
		);
	}

	/**
	 * The mode a close starts on: the queue's leftover rule, or the
	 * location's (#365, #577).
	 *
	 * @param int $location Location id.
	 * @param int $queue    The queue, or 0 for the location.
	 */
	public static function defaultMode( int $location, int $queue = 0 ): string {
		return $queue > 0 ? self::leftover( $location, $queue ) : CallOrder::leftover( $location );
	}

	/**
	 * The error of a user with no desk today.
	 */
	private static function noDesk(): WP_Error {
		return new WP_Error( 'waitcast_close_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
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
	 * @param int    $queue    Only this queue's tickets, or 0 for all.
	 */
	private static function apply( int $location, string $day, string $mode, int $now, int $queue = 0 ): void {
		foreach ( Tickets::waitingBefore( $location, LocationDay::shift( $day, 1 ) ) as $ticket ) {
			if ( $ticket['day'] !== $day || ( $queue > 0 && $ticket['queue_id'] !== $queue ) ) {
				continue;
			}
			if ( Locations::LEFTOVER_CARRY === $mode ) {
				self::carry( $ticket, $now );
			} else {
				self::leaveUnattended( $ticket['id'] );
			}
		}
		self::releaseDesks( $location, $day, $now );
	}

	/**
	 * Release the desks of a location an early close left with nothing to
	 * serve on its day (#579): every queue they serve is closed. A desk
	 * serving a ticket keeps it until it is finished.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The closed day.
	 * @param int    $now      The moment.
	 */
	private static function releaseDesks( int $location, string $day, int $now ): void {
		if ( LocationDay::day( $location, $now ) !== $day ) {
			return;
		}
		foreach ( Desks::where( array( 'location_id' => $location ) ) as $desk ) {
			if ( array() === Desks::openQueues( $desk, $day ) && null === Tickets::servingAt( (int) $desk['id'] ) ) {
				Shift::releaseClosed( $desk, $now );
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
	 * How many other desks of a desk's location are open today; given a
	 * queue, only those serving it (#579).
	 *
	 * @param array<string, mixed> $desk  The desk.
	 * @param int                  $now   The moment.
	 * @param int                  $queue The queue, or 0 for any.
	 */
	private static function otherOpenDesks( array $desk, int $now, int $queue = 0 ): int {
		$location = (int) $desk['location_id'];
		$start    = Shift::dayStart( $now, $location );
		$count    = 0;
		foreach ( Desks::where( array( 'location_id' => $location ) ) as $other ) {
			if ( $other['id'] !== $desk['id'] && $other['is_open'] && (int) $other['opened_at'] >= $start
				&& ( 0 === $queue || in_array( $queue, Desks::servedQueues( $other ), true ) ) ) {
				++$count;
			}
		}
		return $count;
	}
}
