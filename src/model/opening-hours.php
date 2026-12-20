<?php
/**
 * A location's opening hours.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * One row per location and weekday it opens; a weekday with no row is closed.
 *
 * The three times are wall-clock values in the site's timezone. A ticket is
 * issued from `opens` until `last_issue`, which leaves the time up to `closes`
 * for the queue to empty.
 *
 * A queue may keep hours of its own (#577): its rows carry its `queue_id`
 * and count while the queue's `own_hours` is on; every other queue follows
 * the location's rows, whose `queue_id` is 0. Closed days and holidays stay
 * the location's. Each question takes the queue it is about; asked with
 * none, it answers for the location as a whole, the union of its queues'
 * hours (#568 decision 10): open while any queue is, next opening the
 * earliest of theirs.
 *
 * @phpstan-type Scope array{always: bool, rows: list<array<string, mixed>>, shut: string|null}
 */
final class OpeningHours extends TableRepository {

	protected const TABLE = Schema::HOURS;

	/**
	 * How many days ahead the next opening is looked for.
	 */
	public const LOOKAHEAD_DAYS = 14;

	/**
	 * How long before the opening and after the closing count as "before" and
	 * "after" (#189, #338).
	 */
	public const WINDOW = HOUR_IN_SECONDS;

	public const PHASE_OPEN   = 'open';
	public const PHASE_BEFORE = 'before';
	public const PHASE_AFTER  = 'after';
	public const PHASE_CLOSED = 'closed';

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'queue_id'    => array(
			'type'    => 'int',
			'default' => 0,
		),
		'weekday'     => array(
			'type'  => 'int',
			'range' => array( 0, 6 ),
		),
		'opens'       => array( 'type' => 'time' ),
		'closes'      => array( 'type' => 'time' ),
		'last_issue'  => array( 'type' => 'time' ),
	);

	/**
	 * The rows of a location's own hours, or of a queue's (#577), stored
	 * whether or not the queue follows them now.
	 *
	 * @param int $location Location id.
	 * @param int $queue    Queue id, 0 for the location's own.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( int $location, int $queue = 0 ): array {
		return array_values(
			self::where(
				array(
					'location_id' => $location,
					'queue_id'    => $queue,
				)
			)
		);
	}

	/**
	 * Whether a location, or one of its queues, issues tickets at a moment.
	 *
	 * A closure or a holiday that day closes it, and so does a working day an
	 * operator or a manager closed (#349, {@see LocationDay::closed()}). A
	 * location with no hours configured is always open, so a new one works
	 * before anyone sets them; once any day has hours, a weekday without a
	 * row is closed. A queue with its own hours and no day open never
	 * issues. Inside an open day, a ticket is issued from `opens` up to, not
	 * including, `last_issue`.
	 *
	 * @param int            $location Location id.
	 * @param int            $now      The moment, Unix UTC seconds.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 */
	public static function issuing( int $location, int $now, int|array|null $queue = null ): bool {
		if ( LocationDay::closed( $location, $now ) || self::closed( $location, (string) wp_date( 'Y-m-d', $now ) ) ) {
			return false;
		}
		$weekday = (int) wp_date( 'w', $now );
		$time    = (string) wp_date( 'H:i:s', $now );
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			if ( self::shutAt( $location, $scope, $now ) ) {
				continue;
			}
			if ( $scope['always'] ) {
				return true;
			}
			$row = self::weekdayRow( $scope, $weekday );
			if ( null !== $row && $row['opens'] <= $time && $time < $row['last_issue'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * When a location, or one of its queues, stops issuing today, while it
	 * issues (#520): today's `last_issue`, the latest of the queues issuing
	 * now. Null when it does not issue now, and while hours that never stop
	 * (a location with none) are among those issuing.
	 *
	 * @param int            $location Location id.
	 * @param int            $now      The moment, Unix UTC seconds.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 * @return int|null Unix UTC seconds, or null.
	 */
	public static function issuingUntil( int $location, int $now, int|array|null $queue = null ): ?int {
		if ( ! self::issuing( $location, $now, $queue ) ) {
			return null;
		}
		$until = null;
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			if ( self::shutAt( $location, $scope, $now ) ) {
				continue;
			}
			if ( $scope['always'] ) {
				return null;
			}
			$day = self::today( $location, $scope, $now );
			if ( null !== $day && $day['opens'] <= $now && $now < $day['last_issue'] ) {
				$until = max( $until ?? 0, $day['last_issue'] );
			}
		}
		return $until;
	}

	/**
	 * When a location, or one of its queues, next starts issuing after a
	 * moment, within two weeks: the earliest of its queues'.
	 *
	 * Skips its closed days, the holidays, the days without hours and an
	 * opening inside a working day that was closed (#349); today counts while
	 * `opens` is still ahead. Hours that never stop (a location with none)
	 * have no next opening.
	 *
	 * @param int            $location Location id.
	 * @param int            $now      The moment, Unix UTC seconds.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 * @return int|null Unix UTC seconds, or null when nothing opens in that time.
	 */
	public static function nextOpening( int $location, int $now, int|array|null $queue = null ): ?int {
		$next = null;
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			$at = self::scopeNext( $location, $scope, $now );
			if ( null !== $at ) {
				$next = min( $next ?? $at, $at );
			}
		}
		return $next;
	}

	/**
	 * A next opening in words, in the site's timezone: "at 07:00" today,
	 * "tomorrow at 07:00", otherwise the weekday.
	 *
	 * @param int $at  The opening, Unix UTC seconds.
	 * @param int $now The moment, Unix UTC seconds.
	 */
	public static function inWords( int $at, int $now ): string {
		$time = (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $at );
		$day  = (string) wp_date( 'Y-m-d', $at );
		if ( wp_date( 'Y-m-d', $now ) === $day ) {
			/* translators: %s: the time a location opens again today. */
			return sprintf( __( 'at %s', 'waitcast' ), $time );
		}
		// The next calendar date, never a day of seconds later (#682): on the day
		// the clocks change a day lasts 23 or 25 hours.
		if ( LocationDay::shift( (string) wp_date( 'Y-m-d', $now ), 1 ) === $day ) {
			/* translators: %s: the time a location opens again tomorrow. */
			return sprintf( __( 'tomorrow at %s', 'waitcast' ), $time );
		}
		/* translators: 1: a weekday's name, 2: the time a location opens again that day. */
		return sprintf( __( '%1$s at %2$s', 'waitcast' ), (string) wp_date( 'l', $at ), $time );
	}

	/**
	 * Where a location, or one of its queues, stands at a moment (#189):
	 * `open` while it issues tickets, `before` within WINDOW of its next
	 * opening, `after` from today's last issue until WINDOW past today's
	 * closing (#338: from the last issue alone, a 16:30 last issue and a
	 * 17:00 close ended it at 17:30), and `closed` otherwise. Before wins when
	 * the two windows meet, since the next opening is what people arriving
	 * want; a closed day has neither, and a location with no hours is open.
	 * For the location as a whole each phase holds while it holds for any of
	 * its queues, in that order.
	 *
	 * @param int            $location Location id.
	 * @param int            $now      The moment, Unix UTC seconds.
	 * @param int|null       $next     Its next opening, when the caller has it.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 */
	public static function phase( int $location, int $now, ?int $next = null, int|array|null $queue = null ): string {
		if ( self::issuing( $location, $now, $queue ) ) {
			return self::PHASE_OPEN;
		}
		$next ??= self::nextOpening( $location, $now, $queue );
		if ( null !== $next && $next - $now <= self::WINDOW ) {
			return self::PHASE_BEFORE;
		}
		// A working day closed early (#349, #579) has no after phase: it is closed.
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			if ( self::shutAt( $location, $scope, $now ) ) {
				continue;
			}
			$day = self::today( $location, $scope, $now );
			if ( null !== $day && $day['last_issue'] <= $now && $now < $day['closes'] + self::WINDOW ) {
				return self::PHASE_AFTER;
			}
		}
		return self::PHASE_CLOSED;
	}

	/**
	 * Whether a location, or some of its queues, is attended at a moment
	 * (#615): from a margin before an opening to the same margin after the
	 * closing of that working day, so a device that went down overnight is
	 * reported in time for someone to bring it back. A closed day, a holiday
	 * and a day closed by hand (the location's or every queue's) have no
	 * window; hours that never stop (a location with none) are attended on
	 * every day that is not closed. The opening of the next date and the
	 * closing of the previous one count across midnight.
	 *
	 * @param int            $location Location id.
	 * @param int            $now      The moment, Unix UTC seconds.
	 * @param int|int[]|null $queue    A queue of it, some of them, or null for any of them.
	 * @param int            $margin   Seconds before opening and after closing.
	 */
	public static function attended( int $location, int $now, int|array|null $queue, int $margin ): bool {
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			if ( self::shutAt( $location, $scope, $now ) ) {
				continue;
			}
			if ( $scope['always'] ) {
				if ( ! self::closed( $location, (string) wp_date( 'Y-m-d', $now ) ) ) {
					return true;
				}
				continue;
			}
			foreach ( array( $now - $margin, $now, $now + $margin ) as $at ) {
				$day = self::today( $location, $scope, $at );
				if ( null !== $day && $day['opens'] - $margin <= $now && $now < $day['closes'] + $margin ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a queue's day is over at a moment (#577): its location's day
	 * was closed, the date is a closed day, its hours give no time that
	 * weekday, or today's closing has passed. Hours that never stop (a
	 * location with none) are never over. What a forward to the queue asks.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @param int $queue    The queue.
	 */
	public static function dayOver( int $location, int $now, int $queue ): bool {
		$scope = self::scope( $location, $queue );
		if ( self::shutAt( $location, $scope, $now ) || self::closed( $location, (string) wp_date( 'Y-m-d', $now ) ) ) {
			return true;
		}
		if ( $scope['always'] ) {
			return false;
		}
		$day = self::today( $location, $scope, $now );
		return null === $day || $now >= $day['closes'];
	}

	/**
	 * Whether a location's day, or a queue's, only ends at the turnover
	 * (#579): it follows hours that never stop (a location with none), so
	 * nobody closes it early. For the location, any of its queues doing so.
	 *
	 * @param int $location Location id.
	 * @param int $queue    The queue, or 0 for the location.
	 */
	public static function endless( int $location, int $queue = 0 ): bool {
		foreach ( self::scopes( $location, $queue > 0 ? $queue : null ) as $scope ) {
			if ( $scope['always'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * When a queue closes on the working day of a moment (#579), by its
	 * hours, or null on a day they give no time.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @param int $queue    The queue.
	 * @return int|null Unix UTC seconds.
	 */
	public static function closesAt( int $location, int $now, int $queue ): ?int {
		$day = self::today( $location, self::scope( $location, $queue ), $now );
		return null === $day ? null : $day['closes'];
	}

	/**
	 * Today's opening, last issue and closing of some hours at a moment, or
	 * null on a day they do not open.
	 *
	 * @param int   $location Location id.
	 * @param array $scope    The hours ({@see self::scope()}).
	 * @param int   $now      The moment, Unix UTC seconds.
	 * @phpstan-param Scope $scope
	 * @return array{opens: int, last_issue: int, closes: int}|null
	 */
	private static function today( int $location, array $scope, int $now ): ?array {
		$day = (string) wp_date( 'Y-m-d', $now );
		if ( self::closed( $location, $day ) ) {
			return null;
		}
		$row = self::weekdayRow( $scope, (int) wp_date( 'w', $now ) );
		if ( null === $row ) {
			return null;
		}
		$start = new DateTimeImmutable( $day, wp_timezone() );
		$at    = static function ( string $time ) use ( $start ): int {
			$parts = array_map( 'intval', explode( ':', $time ) );
			return $start->setTime( $parts[0], $parts[1] ?? 0, $parts[2] ?? 0 )->getTimestamp();
		};
		return array(
			'opens'      => $at( (string) $row['opens'] ),
			'last_issue' => $at( (string) $row['last_issue'] ),
			'closes'     => $at( (string) $row['closes'] ),
		);
	}

	/**
	 * Whether a location, or one of its queues, opens on a calendar date
	 * (#349): not one of the location's closed days nor a holiday, and a
	 * weekday with hours; with no hours configured at all, every such date
	 * opens.
	 *
	 * @param int            $location Location id.
	 * @param string         $day      The date, `Y-m-d`.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 */
	public static function opensOn( int $location, string $day, int|array|null $queue = null ): bool {
		if ( self::closed( $location, $day ) ) {
			return false;
		}
		$weekday = (int) ( new DateTimeImmutable( $day, wp_timezone() ) )->format( 'w' );
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			if ( $scope['always'] || null !== self::weekdayRow( $scope, $weekday ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The moment a location, or one of its queues, opens on a calendar date
	 * by its hours (#349): the earliest of its queues', or null when that
	 * weekday has none. Closed days are not asked here.
	 *
	 * @param int            $location Location id.
	 * @param string         $day      The date, `Y-m-d`.
	 * @param int|int[]|null $queue A queue of it, some of them, or null for any of them.
	 * @return int|null Unix UTC seconds.
	 */
	public static function opensAt( int $location, string $day, int|array|null $queue = null ): ?int {
		$date    = new DateTimeImmutable( $day, wp_timezone() );
		$weekday = (int) $date->format( 'w' );
		$opens   = null;
		foreach ( self::scopes( $location, $queue ) as $scope ) {
			$row = self::weekdayRow( $scope, $weekday );
			if ( null !== $row ) {
				$time  = array_map( 'intval', explode( ':', (string) $row['opens'] ) );
				$at    = $date->setTime( $time[0], $time[1] ?? 0, $time[2] ?? 0 )->getTimestamp();
				$opens = min( $opens ?? $at, $at );
			}
		}
		return $opens;
	}

	/**
	 * Whether a location is closed on a day: its own closure, or a holiday of
	 * either kind (#200).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 */
	public static function closed( int $location, string $day ): bool {
		return Holidays::closes( $day ) || array() !== Closures::where(
			array(
				'location_id' => $location,
				'day'         => $day,
			)
		);
	}

	/**
	 * The hours a queue follows (#577): its own rows while its `own_hours`
	 * is on, else its location's. `always` marks a location with no hours,
	 * which is always open; a queue's own hours never are.
	 *
	 * @param int            $location Location id.
	 * @param int            $queue    Queue id, 0 for the location's own.
	 * @param list<int>|null $queues   The queues that follow these hours, for
	 *                                 whether all of them closed (#579);
	 *                                 null for the queue alone.
	 * @phpstan-return Scope
	 */
	private static function scope( int $location, int $queue, ?array $queues = null ): array {
		$queues ??= $queue > 0 ? array( $queue ) : array();
		$row      = $queue > 0 ? Queues::find( $queue ) : null;
		if ( null !== $row && $row['own_hours'] && (int) $row['location_id'] === $location ) {
			return array(
				'always' => false,
				'rows'   => self::rows( $location, $queue ),
				'shut'   => self::shut( $location, $queues ),
			);
		}
		$rows = self::rows( $location );
		return array(
			'always' => array() === $rows,
			'rows'   => $rows,
			'shut'   => self::shut( $location, $queues ),
		);
	}

	/**
	 * The working day some hours were closed on early (#349, #579): the
	 * location's, or the one every queue following them was closed on;
	 * null while any of those queues is open. Hours no queue follows (a
	 * location with none) close only with the location.
	 *
	 * @param int   $location Location id.
	 * @param int[] $queues   The queues that follow the hours.
	 */
	private static function shut( int $location, array $queues ): ?string {
		$day = LocationDay::closedDay( $location );
		if ( null !== $day || array() === $queues ) {
			return $day;
		}
		$days = array();
		foreach ( $queues as $queue ) {
			$closed = LocationDay::queueClosedDay( $queue );
			if ( null === $closed ) {
				return null;
			}
			$days[ $closed ] = true;
		}
		return 1 === count( $days ) ? (string) array_key_first( $days ) : null;
	}

	/**
	 * Whether some hours were closed early for the working day of a moment.
	 *
	 * @param int   $location Location id.
	 * @param array $scope    The hours.
	 * @param int   $now      The moment, Unix UTC seconds.
	 * @phpstan-param Scope $scope
	 */
	private static function shutAt( int $location, array $scope, int $now ): bool {
		return null !== $scope['shut'] && LocationDay::day( $location, $now ) === $scope['shut'];
	}

	/**
	 * The hours a question is about: one queue's, or each distinct set the
	 * location's queues follow, the location's own once; a location with no
	 * queue answers by its own.
	 *
	 * @param int            $location Location id.
	 * @param int|int[]|null $queue A queue, some queues, or null for every queue.
	 * @phpstan-return list<Scope>
	 */
	private static function scopes( int $location, int|array|null $queue ): array {
		if ( is_int( $queue ) ) {
			return array( self::scope( $location, $queue ) );
		}
		$keys = array();
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $row ) {
			if ( is_array( $queue ) && array() !== $queue && ! in_array( (int) $row['id'], $queue, true ) ) {
				continue;
			}
			$keys[ $row['own_hours'] ? (int) $row['id'] : 0 ][] = (int) $row['id'];
		}
		$scopes = array();
		foreach ( $keys as $key => $ids ) {
			$scopes[] = self::scope( $location, $key, $ids );
		}
		return array() === $scopes ? array( self::scope( $location, 0 ) ) : $scopes;
	}

	/**
	 * Some hours' row for a weekday, or null when they do not open that day.
	 *
	 * @param array $scope   The hours.
	 * @param int   $weekday `date( 'w' )`.
	 * @phpstan-param Scope $scope
	 * @return array<string, mixed>|null
	 */
	private static function weekdayRow( array $scope, int $weekday ): ?array {
		foreach ( $scope['rows'] as $row ) {
			if ( (int) $row['weekday'] === $weekday ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * When some hours next start issuing after a moment, within two weeks,
	 * or null ({@see self::nextOpening()}).
	 *
	 * @param int   $location Location id.
	 * @param array $scope    The hours.
	 * @param int   $now      The moment, Unix UTC seconds.
	 * @phpstan-param Scope $scope
	 */
	private static function scopeNext( int $location, array $scope, int $now ): ?int {
		$hours = array();
		foreach ( $scope['rows'] as $row ) {
			$hours[ (int) $row['weekday'] ] = (string) $row['opens'];
		}
		if ( ! $hours ) {
			return null;
		}
		$today  = new DateTimeImmutable( (string) wp_date( 'Y-m-d', $now ), wp_timezone() );
		$closed = array_flip(
			array_merge(
				array_map( 'strval', array_column( Closures::where( array( 'location_id' => $location ) ), 'day' ) ),
				array_column( Holidays::from( $today->format( 'Y-m-d' ) ), 'day' )
			)
		);
		$shut   = $scope['shut'];
		for ( $offset = 0; $offset < self::LOOKAHEAD_DAYS; $offset++ ) {
			$date    = $today->add( new DateInterval( 'P' . $offset . 'D' ) );
			$weekday = (int) $date->format( 'w' );
			if ( ! isset( $hours[ $weekday ] ) || isset( $closed[ $date->format( 'Y-m-d' ) ] ) ) {
				continue;
			}
			$time  = array_map( 'intval', explode( ':', $hours[ $weekday ] ) );
			$opens = $date->setTime( $time[0], $time[1] ?? 0, $time[2] ?? 0 )->getTimestamp();
			if ( $opens > $now && ( null === $shut || LocationDay::day( $location, $opens ) !== $shut ) ) {
				return $opens;
			}
		}
		return null;
	}

	/**
	 * The last issue falls inside the day's hours: opens < last issue <= closes.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( ! ( $row['opens'] < $row['last_issue'] && $row['last_issue'] <= $row['closes'] ) ) {
			return self::invalid( 'last_issue' );
		}
		return null;
	}
}
