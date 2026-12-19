<?php
/**
 * The desk an operator sits at.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Queue\Tickets;
use WaitCast\Settings;
use WP_Error;

/**
 * An operator chooses a desk on the console at the start of the shift, and it
 * is theirs until the end of that day in the site's timezone (#20): the
 * working day of the desk's location, which ends at its turnover (#348,
 * {@see LocationDay}).
 *
 * The choice is kept on the account as `{desk, day}` in {@see META}, and the
 * desk's own `opened_by` says who holds it: a desk is the operator's while
 * both agree. Choosing opens it, unless another operator opened it today and
 * has not closed it. A pause (#202) closes it with a reason, which
 * {@see Pauses} records: the desk is free for another operator meanwhile,
 * and a resume opens it again only while nobody took it, otherwise the
 * operator chooses a desk. Resuming, choosing a desk and releasing it (End
 * shift) end the pause; releasing also closes the desk and forgets the
 * choice. None of these is allowed while a ticket is being served at the
 * desk, so a ticket never changes hands with it.
 *
 * Every method takes the moment as `$now` (Unix UTC seconds).
 */
final class Shift {

	/**
	 * The user meta holding the choice.
	 */
	public const META = 'waitcast_console_desk';

	/**
	 * The desk an operator chose today and still holds, open or paused.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|null The desk.
	 */
	public static function desk( int $user, int $now ): ?array {
		$choice = get_user_meta( $user, self::META, true );
		if ( ! is_array( $choice ) || ! isset( $choice['desk'], $choice['day'] ) ) {
			return null;
		}
		$desk = Desks::find( (int) $choice['desk'] );
		if ( null === $desk || LocationDay::day( (int) $desk['location_id'], $now ) !== $choice['day'] ) {
			return null;
		}
		return $user === $desk['opened_by'] ? $desk : null;
	}

	/**
	 * Choose a desk for the rest of the day and open it.
	 *
	 * @param int $user The operator.
	 * @param int $desk Desk id.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|WP_Error The desk.
	 */
	public static function choose( int $user, int $desk, int $now ): array|WP_Error {
		$current = self::desk( $user, $now );
		if ( null !== $current && $desk !== $current['id'] ) {
			$busy = self::busy( $current );
			if ( null !== $busy ) {
				return $busy;
			}
			Desks::release( (int) $current['id'], $user );
		}

		$row      = Desks::find( $desk );
		$location = null === $row ? null : Locations::find( (int) $row['location_id'] );
		if ( null === $row || null === $location || ! $location['active'] ) {
			return new WP_Error( 'waitcast_desk_unavailable', __( 'This desk is not available.', 'waitcast' ), array( 'status' => 404 ) );
		}
		if ( ! OperatorLocations::allows( $user, (int) $row['location_id'] ) ) {
			return new WP_Error( 'waitcast_desk_elsewhere', __( 'This desk belongs to a location you do not work at.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( ! OperatorQueues::opens( $user, $row ) ) {
			return new WP_Error( 'waitcast_desk_queues', __( 'This desk serves queues that are not yours.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$reopens = null === $current || $desk !== $current['id'] ? self::closedUntil( (int) $row['location_id'], $now, Desks::servedQueues( $row ) ) : null;
		if ( null !== $reopens ) {
			$text = '' === $reopens
				? __( 'This location is closed now.', 'waitcast' )
				/* translators: %s: when the location opens again, such as "tomorrow at 07:00". */
				: sprintf( __( 'This location is closed now. It reopens %s.', 'waitcast' ), $reopens );
			return new WP_Error( 'waitcast_desk_closed', $text, array( 'status' => 409 ) );
		}
		if ( ! Desks::take( $desk, $user, $now, self::dayStart( $now, (int) $row['location_id'] ) ) ) {
			return new WP_Error( 'waitcast_desk_taken', __( 'Another operator is at this desk today. Choose another one.', 'waitcast' ), array( 'status' => 409 ) );
		}
		Pauses::end( $user, $now );
		update_user_meta(
			$user,
			self::META,
			array(
				'desk' => $desk,
				'day'  => LocationDay::day( (int) $row['location_id'], $now ),
			)
		);
		return Desks::find( $desk ) ?? $row;
	}

	/**
	 * Whether a location's desks are closed to an operator sitting down (#245):
	 * outside its opening hours and the hour around them, with no ticket of it
	 * waiting today. The hour before opening and the after phase (#338) stay
	 * open, and so does a queue still waiting, so nobody waits with no one to
	 * call; a location with no hours is always open. A working day closed
	 * from the console (#349) is closed to everyone but the desks already
	 * held, from the close on. Given the queues a desk serves, it asks their
	 * hours and their waiting tickets alone (#577), so a desk of a closed
	 * queue is closed while another queue of the location is open, and a
	 * desk whose every queue's day was closed early (#579) is closed.
	 *
	 * @param int        $location Location id.
	 * @param int        $now      The moment.
	 * @param int[]|null $queues   The queues a desk serves, or null for the location.
	 * @return string|null Null while open; when closed, when it reopens in
	 *                     words, or an empty string when nothing opens soon.
	 */
	public static function closedUntil( int $location, int $now, ?array $queues = null ): ?string {
		$next = OpeningHours::nextOpening( $location, $now, $queues );
		$day  = LocationDay::day( $location, $now );
		// A working day closed early (#349) is closed whatever still waits,
		// and so is a desk whose every queue's day was (#579).
		$shut = LocationDay::closed( $location, $now );
		if ( ! $shut && null !== $queues && array() !== $queues ) {
			$queues = array_values( array_filter( $queues, static fn ( int $queue ): bool => ! LocationDay::queueClosedOn( $location, $queue, $day ) ) );
			$shut   = array() === $queues;
		}
		if ( ! $shut && (
			OpeningHours::PHASE_CLOSED !== OpeningHours::phase( $location, $now, $next, $queues )
			|| ( null === $queues || array() === $queues ? Tickets::waitingAtLocation( $location, $day ) : Tickets::waitingFor( array_values( $queues ), $day, array() )['total'] ) > 0
		) ) {
			return null;
		}
		return null === $next ? '' : OpeningHours::inWords( $next, $now );
	}

	/**
	 * Pause: close the operator's desk, which another operator may then take,
	 * and record why. Refused for a reason the settings do not list, without a
	 * desk, while a ticket is being served there, or while already paused.
	 *
	 * @param int    $user   The operator.
	 * @param int    $now    The moment.
	 * @param string $reason The reason's id, one of {@see Settings::pauseReasons()}.
	 * @return array<string, mixed>|WP_Error The desk.
	 */
	public static function pause( int $user, int $now, string $reason ): array|WP_Error {
		$label = self::reason( $reason );
		if ( null === $label ) {
			return new WP_Error( 'waitcast_pause_reason', __( 'Choose why you are pausing.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$current = self::held( $user, $now );
		if ( $current instanceof WP_Error ) {
			return $current;
		}
		$busy = self::busy( $current );
		if ( null !== $busy ) {
			return $busy;
		}
		if ( null !== Pauses::open( $user, self::dayStart( $now, (int) $current['location_id'] ) ) ) {
			return new WP_Error( 'waitcast_paused', __( 'You are already on a pause.', 'waitcast' ), array( 'status' => 409 ) );
		}
		Desks::release( (int) $current['id'], $user );
		Pauses::start( $user, (int) $current['location_id'], (int) $current['id'], $reason, $label, $now );
		return Desks::find( (int) $current['id'] ) ?? $current;
	}

	/**
	 * End the operator's pause and open their desk again while nobody took
	 * it; when someone did, the operator has no desk and chooses one.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|true|WP_Error The desk, true when the
	 *                                            operator now chooses one.
	 */
	public static function resume( int $user, int $now ): array|true|WP_Error {
		$ended   = Pauses::end( $user, $now );
		$current = self::desk( $user, $now );
		if ( null === $current ) {
			return $ended ? true : self::noDesk();
		}
		if ( ! Desks::take( (int) $current['id'], $user, $now, self::dayStart( $now, (int) $current['location_id'] ) ) ) {
			return true;
		}
		return Desks::find( (int) $current['id'] ) ?? $current;
	}

	/**
	 * A pause reason's text, or null when the settings do not list it.
	 *
	 * @param string $reason The reason's id.
	 */
	public static function reason( string $reason ): ?string {
		foreach ( Settings::pauseReasons() as $listed ) {
			if ( $listed['id'] === $reason ) {
				return $listed['label'];
			}
		}
		return null;
	}

	/**
	 * End the shift at the desk: close it and forget the choice. Nothing to do
	 * when the operator holds no desk.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return true|WP_Error
	 */
	public static function release( int $user, int $now ): true|WP_Error {
		$current = self::desk( $user, $now );
		if ( null !== $current ) {
			$busy = self::busy( $current );
			if ( null !== $busy ) {
				return $busy;
			}
			Desks::release( (int) $current['id'], $user );
		}
		Pauses::end( $user, $now );
		if ( $user > 0 ) {
			delete_user_meta( $user, self::META );
		}
		return true;
	}

	/**
	 * Release a desk its queues' early close left with nothing to serve
	 * (#579): close it and end its operator's pause, and remember on the
	 * account that the close released it, so the console can say why.
	 * Only while the operator still holds that desk.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @param int                  $now  The moment.
	 * @return bool Whether it was released.
	 */
	public static function releaseClosed( array $desk, int $now ): bool {
		$user = (int) ( $desk['opened_by'] ?? 0 );
		$mine = $user > 0 ? self::desk( $user, $now ) : null;
		if ( null === $mine || $mine['id'] !== $desk['id'] ) {
			return false;
		}
		$location = (int) $desk['location_id'];
		Desks::release( (int) $desk['id'], $user );
		Pauses::end( $user, $now );
		update_user_meta(
			$user,
			self::META,
			array(
				'released' => LocationDay::day( $location, $now ),
				'location' => $location,
			)
		);
		return true;
	}

	/**
	 * Whether an operator's desk was released today by the early close of
	 * its queues' day (#579), and they have not chosen another since.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 */
	public static function releasedByClose( int $user, int $now ): bool {
		$choice = get_user_meta( $user, self::META, true );
		return is_array( $choice ) && isset( $choice['released'], $choice['location'] )
			&& LocationDay::day( (int) $choice['location'], $now ) === $choice['released'];
	}

	/**
	 * The first second of a location's working day at a moment
	 * ({@see LocationDay}, #348); with no location, of the moment's date in
	 * the site's timezone.
	 *
	 * @param int $now      The moment.
	 * @param int $location Location id, 0 for midnight.
	 */
	public static function dayStart( int $now, int $location = 0 ): int {
		return LocationDay::start( $location, LocationDay::day( $location, $now ) );
	}

	/**
	 * The operator's desk, or the error that they have none.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function held( int $user, int $now ): array|WP_Error {
		return self::desk( $user, $now ) ?? self::noDesk();
	}

	/**
	 * The error for a desk with a ticket being served, or null when it has
	 * none.
	 *
	 * @param array<string, mixed> $desk The desk.
	 */
	private static function busy( array $desk ): ?WP_Error {
		if ( null === Tickets::servingAt( (int) $desk['id'] ) ) {
			return null;
		}
		return new WP_Error( 'waitcast_desk_busy', __( 'Finish the current ticket first.', 'waitcast' ), array( 'status' => 409 ) );
	}

	/**
	 * The error for an operator with no desk today.
	 */
	private static function noDesk(): WP_Error {
		return new WP_Error( 'waitcast_no_desk', __( 'Choose your desk first.', 'waitcast' ), array( 'status' => 409 ) );
	}
}
