<?php
/**
 * The desk an operator sits at.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use DateTimeImmutable;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Queue\Tickets;
use WP_Error;

/**
 * An operator chooses a desk on the console at the start of the shift, and it
 * is theirs until the end of that day in the site's timezone (#20).
 *
 * The choice is kept on the account as `{desk, day}` in {@see META}, and the
 * desk's own `opened_by` says who holds it: a desk is the operator's while
 * both agree. Choosing opens it, unless another operator opened it today and
 * has not closed it; a pause closes it and leaves it theirs, and a resume
 * opens it again for them only, so a desk another operator took during the
 * pause is no longer theirs. Releasing it (End shift) closes it and forgets
 * the choice. None of these is allowed while a ticket is being served at the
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
		if ( ! is_array( $choice ) || ! isset( $choice['desk'], $choice['day'] ) || wp_date( 'Y-m-d', $now ) !== $choice['day'] ) {
			return null;
		}
		$desk = Desks::find( (int) $choice['desk'] );
		return null !== $desk && $user === $desk['opened_by'] ? $desk : null;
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
		if ( ! Desks::take( $desk, $user, $now, self::dayStart( $now ) ) ) {
			return new WP_Error( 'waitcast_desk_taken', __( 'Another operator is at this desk today. Choose another one.', 'waitcast' ), array( 'status' => 409 ) );
		}
		update_user_meta(
			$user,
			self::META,
			array(
				'desk' => $desk,
				'day'  => (string) wp_date( 'Y-m-d', $now ),
			)
		);
		return Desks::find( $desk ) ?? $row;
	}

	/**
	 * Close the operator's desk for a break; it stays theirs.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|WP_Error The desk.
	 */
	public static function pause( int $user, int $now ): array|WP_Error {
		$current = self::held( $user, $now );
		if ( $current instanceof WP_Error ) {
			return $current;
		}
		$busy = self::busy( $current );
		if ( null !== $busy ) {
			return $busy;
		}
		Desks::release( (int) $current['id'], $user );
		return Desks::find( (int) $current['id'] ) ?? $current;
	}

	/**
	 * Open the operator's desk again after a break.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return array<string, mixed>|WP_Error The desk.
	 */
	public static function resume( int $user, int $now ): array|WP_Error {
		$current = self::held( $user, $now );
		if ( $current instanceof WP_Error ) {
			return $current;
		}
		if ( ! Desks::take( (int) $current['id'], $user, $now, self::dayStart( $now ) ) ) {
			return self::noDesk();
		}
		return Desks::find( (int) $current['id'] ) ?? $current;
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
		delete_user_meta( $user, self::META );
		return true;
	}

	/**
	 * The first second of the moment's day in the site's timezone.
	 *
	 * @param int $now The moment.
	 */
	public static function dayStart( int $now ): int {
		return ( new DateTimeImmutable( (string) wp_date( 'Y-m-d', $now ) . ' 00:00:00', wp_timezone() ) )->getTimestamp();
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
