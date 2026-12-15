<?php
/**
 * Booking sources.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Bookings;

use Throwable;
use WP_Error;

/**
 * The plugins that hold bookings a ticket can be born from (#56).
 *
 * Free Form Certificate is the first; WaitCast names none and requires none.
 * A producer registers on an action, and needs no `function_exists()`:
 * without WaitCast the action never fires.
 *
 *     add_action( 'waitcast_register_booking_sources', static function ( $sources, int $api ): void {
 *         if ( 1 !== $api ) {
 *             return;
 *         }
 *         $sources->add( 'ffc', array(
 *             'label'     => 'Free Form Certificate',
 *             'calendars' => array( My\Bookings::class, 'calendars' ),
 *             'resolve'   => array( My\Bookings::class, 'resolve' ),
 *             'attended'  => array( My\Bookings::class, 'attended' ),
 *         ) );
 *     }, 10, 2 );
 *
 * - `calendars()` returns calendar id => name, offered beside each service.
 * - `resolve( string $scanned, int $now )` returns null when the scanned
 *   text is not the source's, a WP_Error whose message the issuer shows
 *   when it is but cannot be used, or the booking:
 *   `array{ref: string, name: string, calendar: string, day: string, user?: int}`,
 *   `day` being `Y-m-d` in the site's timezone and `user`, optional, the
 *   booked person's account, which gives the ticket its push notices.
 * - `attended( string $ref )` is told when the ticket born from the
 *   booking is finished.
 * - `absent( string $ref )`, optional, is told once the booking's day is
 *   closed with its tickets absent or unattended and none finished (#488).
 *
 * A source may also let the issuer book (#305): `terms`, `days`, `slots` and
 * `book`, all four or none, read by {@see Booker}. A source with some of
 * them, or one that cannot be called, books nothing and still gives tickets.
 *
 * The contract is documented in docs/bookings.md.
 *
 * @phpstan-type Booking_Calls array{terms: callable, days: callable, slots: callable, book: callable}
 * @phpstan-type Source array{id: string, label: string, calendars: callable, resolve: callable, attended: callable, absent: callable|null, booking: Booking_Calls|null}
 * @phpstan-type Booking array{source: string, ref: string, name: string, calendar: string, day: string, user: int|null}
 */
final class Sources {

	/**
	 * The contract's version, passed as the action's second argument. Raised
	 * only when a change would break a producer written for the previous one.
	 */
	public const API_VERSION = 1;

	/**
	 * The action producers register on.
	 */
	public const ACTION = 'waitcast_register_booking_sources';

	/**
	 * A source's id: what a service's link and a ticket's reference start
	 * with.
	 */
	public const ID_PATTERN = '/^[a-z0-9_]{1,20}$/';

	/**
	 * A calendar id or a booking reference, as stored.
	 */
	public const REF_PATTERN = '/^[A-Za-z0-9_-]{1,40}$/';

	/**
	 * The callables a source registers to let the issuer book (#305).
	 */
	public const BOOKING_CALLS = array( 'terms', 'days', 'slots', 'book' );

	/**
	 * The registered sources, once the action has run.
	 *
	 * @var array<string, Source>|null
	 */
	private static ?array $sources = null;

	/**
	 * The registry handed to the action; only the action builds one.
	 *
	 * @var array<string, Source>
	 */
	private array $added = array();

	/**
	 * Only {@see self::all()} builds the registry it hands the action.
	 */
	private function __construct() {}

	/**
	 * Register a source. A malformed one, or a second source under an id
	 * already taken, is ignored.
	 *
	 * @param string               $id     The source's id.
	 * @param array<string, mixed> $source Its label and callables.
	 * @return bool Whether it was registered.
	 */
	public function add( string $id, array $source ): bool {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) || isset( $this->added[ $id ] ) ) {
			return false;
		}
		$label = is_string( $source['label'] ?? null ) ? trim( $source['label'] ) : '';
		foreach ( array( 'calendars', 'resolve', 'attended' ) as $key ) {
			if ( ! is_callable( $source[ $key ] ?? null ) ) {
				return false;
			}
		}
		if ( '' === $label ) {
			return false;
		}
		$this->added[ $id ] = array(
			'id'        => $id,
			'label'     => $label,
			'calendars' => $source['calendars'],
			'resolve'   => $source['resolve'],
			'attended'  => $source['attended'],
			'absent'    => is_callable( $source['absent'] ?? null ) ? $source['absent'] : null,
			'booking'   => self::bookingCalls( $source ),
		);
		return true;
	}

	/**
	 * The four booking callables, when every one of them can be called.
	 *
	 * @param array<string, mixed> $source What the producer registered.
	 * @return Booking_Calls|null
	 */
	private static function bookingCalls( array $source ): ?array {
		$terms = $source['terms'] ?? null;
		$days  = $source['days'] ?? null;
		$slots = $source['slots'] ?? null;
		$book  = $source['book'] ?? null;
		if ( ! is_callable( $terms ) || ! is_callable( $days ) || ! is_callable( $slots ) || ! is_callable( $book ) ) {
			return null;
		}
		return array(
			'terms' => $terms,
			'days'  => $days,
			'slots' => $slots,
			'book'  => $book,
		);
	}

	/**
	 * One registered source, or null.
	 *
	 * @param string $id The source's id.
	 * @return Source|null
	 */
	public static function get( string $id ): ?array {
		return self::all()[ $id ] ?? null;
	}

	/**
	 * Every registered source, the action run on the first call.
	 *
	 * @return array<string, Source>
	 */
	public static function all(): array {
		if ( null === self::$sources ) {
			$registry = new self();
			do_action( 'waitcast_register_booking_sources', $registry, self::API_VERSION );
			self::$sources = $registry->added;
		}
		return self::$sources;
	}

	/**
	 * Whether some registered source can book (#306), which is what makes an
	 * issuer's booking modes worth offering.
	 */
	public static function books(): bool {
		foreach ( self::all() as $source ) {
			if ( null !== $source['booking'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forget the registered sources, so the action runs again. For tests.
	 */
	public static function reset(): void {
		self::$sources = null;
	}

	/**
	 * Every source's calendars, `<source>:<calendar>` => "Source: name". A
	 * source that fails or answers nothing usable adds none.
	 *
	 * @return array<string, string>
	 */
	public static function calendars(): array {
		$calendars = array();
		foreach ( self::all() as $id => $source ) {
			foreach ( self::listed( $source ) as $calendar => $name ) {
				/* translators: 1: a booking source, such as a plugin's name, 2: one of its calendars. */
				$calendars[ $id . ':' . $calendar ] = sprintf( __( '%1$s: %2$s', 'waitcast' ), $source['label'], $name );
			}
		}
		return $calendars;
	}

	/**
	 * One source's calendars, id => name as plain text. A source that fails
	 * or answers nothing usable lists none.
	 *
	 * @param array<string, mixed> $source The registered source.
	 * @phpstan-param Source $source
	 * @return array<string, string>
	 */
	public static function listed( array $source ): array {
		try {
			$listed = call_user_func( $source['calendars'] );
		} catch ( Throwable $e ) {
			return array();
		}
		$calendars = array();
		foreach ( is_array( $listed ) ? $listed : array() as $calendar => $name ) {
			$calendar = (string) $calendar;
			if ( 1 === preg_match( self::REF_PATTERN, $calendar ) && is_string( $name ) && '' !== trim( $name ) ) {
				$calendars[ $calendar ] = trim( wp_strip_all_tags( $name ) );
			}
		}
		return $calendars;
	}

	/**
	 * The booking a scanned text names, asking each source in turn until one
	 * claims it.
	 *
	 * @param string $scanned The text read from the code.
	 * @param int    $now     The moment, Unix UTC seconds.
	 * @return Booking|WP_Error
	 */
	public static function resolve( string $scanned, int $now ): array|WP_Error {
		$scanned = trim( $scanned );
		if ( '' !== $scanned ) {
			foreach ( self::all() as $id => $source ) {
				try {
					$found = call_user_func( $source['resolve'], $scanned, $now );
				} catch ( Throwable $e ) {
					return new WP_Error( 'waitcast_booking_failed', __( 'This booking could not be read now. Take a ticket without it.', 'waitcast' ), array( 'status' => 400 ) );
				}
				if ( null === $found ) {
					continue;
				}
				if ( $found instanceof WP_Error ) {
					return new WP_Error( 'waitcast_booking_refused', $found->get_error_message(), array( 'status' => 400 ) );
				}
				$booking = self::booking( $id, $found );
				if ( null === $booking ) {
					return new WP_Error( 'waitcast_booking_failed', __( 'This booking could not be read now. Take a ticket without it.', 'waitcast' ), array( 'status' => 400 ) );
				}
				return $booking;
			}
		}
		return new WP_Error( 'waitcast_booking_unknown', __( 'This code is not a booking. Take a ticket without it.', 'waitcast' ), array( 'status' => 400 ) );
	}

	/**
	 * A source's answer checked, or null when it is not a booking.
	 *
	 * @param string $source Its id.
	 * @param mixed  $found  What it answered.
	 * @return Booking|null
	 */
	private static function booking( string $source, mixed $found ): ?array {
		if ( ! is_array( $found ) ) {
			return null;
		}
		$ref      = is_scalar( $found['ref'] ?? null ) ? (string) $found['ref'] : '';
		$calendar = is_scalar( $found['calendar'] ?? null ) ? (string) $found['calendar'] : '';
		$name     = is_string( $found['name'] ?? null ) ? trim( sanitize_text_field( $found['name'] ) ) : '';
		$day      = is_string( $found['day'] ?? null ) ? $found['day'] : '';
		$user     = self::account( $found['user'] ?? null );
		$date     = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day );
		if ( 1 !== preg_match( self::REF_PATTERN, $ref ) || 1 !== preg_match( self::REF_PATTERN, $calendar ) || '' === $name || false === $date || $date->format( 'Y-m-d' ) !== $day ) {
			return null;
		}
		return array(
			'source'   => $source,
			'ref'      => $ref,
			'name'     => $name,
			'calendar' => $calendar,
			'day'      => $day,
			'user'     => $user,
		);
	}

	/**
	 * The account a booking belongs to (#111): an existing user's id, as an
	 * integer or a string of digits; anything else means no account, never
	 * a refusal, because the account only adds the push notices.
	 *
	 * @param mixed $user What the source answered.
	 */
	private static function account( mixed $user ): ?int {
		if ( is_string( $user ) && ctype_digit( $user ) ) {
			$user = (int) $user;
		}
		return is_int( $user ) && $user > 0 && false !== get_userdata( $user ) ? $user : null;
	}

	/**
	 * Tell a ticket's source that the person was served. A ticket not born
	 * from a booking, an unknown source and a failing one are left alone:
	 * the ticket is finished either way.
	 *
	 * @param string $source_ref The ticket's `source_ref`, `<source>:<ref>`.
	 */
	public static function attended( string $source_ref ): void {
		self::tell( $source_ref, 'attended' );
	}

	/**
	 * Tell a ticket's source that the booked person never came (#488): the
	 * day closed with the booking's tickets absent or unattended and none
	 * finished. A source that registered no `absent` is not asked, and an
	 * unknown or failing one is left alone.
	 *
	 * @param string $source_ref The ticket's `source_ref`, `<source>:<ref>`.
	 */
	public static function absent( string $source_ref ): void {
		self::tell( $source_ref, 'absent' );
	}

	/**
	 * Hand a booking's reference to one of its source's callables.
	 *
	 * @param string $source_ref The ticket's `source_ref`, `<source>:<ref>`.
	 * @param string $call       `attended` or `absent`.
	 */
	private static function tell( string $source_ref, string $call ): void {
		$parts = explode( ':', $source_ref, 2 );
		if ( 2 !== count( $parts ) || 1 !== preg_match( self::REF_PATTERN, $parts[1] ) ) {
			return;
		}
		$source = self::get( $parts[0] );
		if ( null === $source ) {
			return;
		}
		$callable = 'absent' === $call ? $source['absent'] : $source['attended'];
		if ( null === $callable ) {
			return;
		}
		try {
			call_user_func( $callable, $parts[1] );
		} catch ( Throwable $e ) {
			return;
		}
	}
}
