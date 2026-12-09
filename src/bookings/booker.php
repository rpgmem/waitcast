<?php
/**
 * Booking through a source.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Bookings;

use Throwable;
use WP_Error;

/**
 * Asks a source to book (#305): the calendar's terms, its days with free
 * places, a day's slots and the booking itself.
 *
 * Every rule of the calendar is the source's; this class only checks the
 * shape of what it answers, so a source that throws or answers out of shape
 * reads as "could not be done now", never as a broken issuer. A calendar is
 * named by its key, `<source>:<calendar>`, the value a service's link stores.
 *
 * @phpstan-import-type Source from Sources
 * @phpstan-type Terms array{consent: string, approval: bool}
 * @phpstan-type Slot array{id: string, start: string, end: string, free: int, label: string}
 * @phpstan-type Person array{name: string, email: string, document: string, consent: bool}
 * @phpstan-type Booked array{ref: string, status: string, code: string}
 */
final class Booker {

	/**
	 * What a booking may be once made: taken, waiting for approval, or on the
	 * calendar's waiting list.
	 */
	public const STATUSES = array( 'confirmed', 'pending', 'waitlist' );

	/**
	 * A slot's id, as the source names it and the issuer sends it back.
	 */
	public const SLOT_PATTERN = '/^[A-Za-z0-9_:.-]{1,40}$/';

	/**
	 * A time of day, `H:i`.
	 */
	public const TIME_PATTERN = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

	/**
	 * The longest consent text kept, in characters.
	 */
	public const CONSENT_MAX = 2000;

	/**
	 * The longest receipt code kept, in characters.
	 */
	public const CODE_MAX = 500;

	/**
	 * The source and the calendar a key names, when that source books.
	 *
	 * @param string $key `<source>:<calendar>`.
	 * @return array{source: Source, calendar: string}|null
	 */
	public static function split( string $key ): ?array {
		$parts = explode( ':', $key, 2 );
		if ( 2 !== count( $parts ) || 1 !== preg_match( Sources::REF_PATTERN, $parts[1] ) ) {
			return null;
		}
		$source = Sources::get( $parts[0] );
		if ( null === $source || null === $source['booking'] ) {
			return null;
		}
		return array(
			'source'   => $source,
			'calendar' => $parts[1],
		);
	}

	/**
	 * A calendar's terms: the consent text the person agrees to and whether
	 * a booking waits for approval. Null when the issuer cannot book it.
	 *
	 * @param string $key `<source>:<calendar>`.
	 * @return Terms|null
	 */
	public static function terms( string $key ): ?array {
		$found = self::ask( $key, 'terms', array() );
		if ( ! is_array( $found ) || ! is_string( $found['consent'] ?? null ) ) {
			return null;
		}
		$consent = trim( wp_strip_all_tags( $found['consent'] ) );
		if ( '' === $consent ) {
			return null;
		}
		return array(
			'consent'  => mb_substr( $consent, 0, self::CONSENT_MAX ),
			'approval' => true === ( $found['approval'] ?? false ),
		);
	}

	/**
	 * The days from `$from` to `$to` with free places, `Y-m-d` => places.
	 * A day outside the range, malformed or with none is left out.
	 *
	 * @param string $key  `<source>:<calendar>`.
	 * @param string $from First day, `Y-m-d`.
	 * @param string $to   Last day, `Y-m-d`.
	 * @return array<string, int>
	 */
	public static function days( string $key, string $from, string $to ): array {
		$found = self::ask( $key, 'days', array( $from, $to ) );
		$days  = array();
		foreach ( is_array( $found ) ? $found : array() as $day => $free ) {
			$day = (string) $day;
			if ( self::isDay( $day ) && $day >= $from && $day <= $to && is_int( $free ) && $free > 0 ) {
				$days[ $day ] = $free;
			}
		}
		ksort( $days );
		return $days;
	}

	/**
	 * A day's free slots, in time order. A malformed one is left out.
	 *
	 * @param string $key `<source>:<calendar>`.
	 * @param string $day `Y-m-d`.
	 * @return list<Slot>
	 */
	public static function slots( string $key, string $day ): array {
		$found = self::ask( $key, 'slots', array( $day ) );
		$slots = array();
		foreach ( is_array( $found ) ? $found : array() as $slot ) {
			$slot = is_array( $slot ) ? self::slot( $slot ) : null;
			if ( null !== $slot ) {
				$slots[] = $slot;
			}
		}
		usort(
			$slots,
			static function ( array $a, array $b ): int {
				return strcmp( $a['start'] . $a['id'], $b['start'] . $b['id'] );
			}
		);
		return $slots;
	}

	/**
	 * Book a slot. The source's refusal keeps its message, which the issuer
	 * shows; anything else it answers out of shape is "could not be done".
	 *
	 * @param string               $key    `<source>:<calendar>`.
	 * @param string               $day    `Y-m-d`.
	 * @param string               $slot   The slot's id.
	 * @param array<string, mixed> $person The person, already checked.
	 * @phpstan-param Person $person
	 * @return Booked|WP_Error
	 */
	public static function book( string $key, string $day, string $slot, array $person ): array|WP_Error {
		$found = self::ask( $key, 'book', array( $day, $slot, $person ) );
		if ( $found instanceof WP_Error ) {
			if ( 'waitcast_book_failed' === $found->get_error_code() ) {
				return $found;
			}
			return new WP_Error( 'waitcast_book_refused', $found->get_error_message(), array( 'status' => 400 ) );
		}
		$ref    = is_array( $found ) && is_scalar( $found['ref'] ?? null ) ? (string) $found['ref'] : '';
		$status = is_array( $found ) && is_string( $found['status'] ?? null ) ? $found['status'] : '';
		$code   = is_array( $found ) && is_string( $found['code'] ?? null ) ? trim( $found['code'] ) : '';
		if ( 1 !== preg_match( Sources::REF_PATTERN, $ref ) || ! in_array( $status, self::STATUSES, true ) || '' === $code || strlen( $code ) > self::CODE_MAX || 1 === preg_match( '/[\x00-\x1F\x7F]/', $code ) ) {
			return self::failed();
		}
		return array(
			'ref'    => $ref,
			'status' => $status,
			'code'   => $code,
		);
	}

	/**
	 * The refusal for a source that failed or answered out of shape.
	 */
	public static function failed(): WP_Error {
		return new WP_Error( 'waitcast_book_failed', __( 'The booking could not be made now. Try again later.', 'waitcast' ), array( 'status' => 503 ) );
	}

	/**
	 * Whether a text is a real date, `Y-m-d`.
	 *
	 * @param string $day The text.
	 */
	public static function isDay( string $day ): bool {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day );
		return false !== $date && $date->format( 'Y-m-d' ) === $day;
	}

	/**
	 * One slot checked, or null.
	 *
	 * @param array<mixed> $slot What the source answered.
	 * @return Slot|null
	 */
	private static function slot( array $slot ): ?array {
		$id    = is_scalar( $slot['id'] ?? null ) ? (string) $slot['id'] : '';
		$start = is_string( $slot['start'] ?? null ) ? $slot['start'] : '';
		$end   = is_string( $slot['end'] ?? null ) ? $slot['end'] : '';
		$free  = $slot['free'] ?? null;
		$label = is_string( $slot['label'] ?? null ) ? trim( sanitize_text_field( $slot['label'] ) ) : '';
		if ( 1 !== preg_match( self::SLOT_PATTERN, $id ) || 1 !== preg_match( self::TIME_PATTERN, $start ) || 1 !== preg_match( self::TIME_PATTERN, $end ) || $end <= $start || ! is_int( $free ) || $free < 1 ) {
			return null;
		}
		return array(
			'id'    => $id,
			'start' => $start,
			'end'   => $end,
			'free'  => $free,
			'label' => $label,
		);
	}

	/**
	 * Call one of a source's booking callables with the calendar first.
	 *
	 * @param string            $key  `<source>:<calendar>`.
	 * @param string            $call One of {@see Sources::BOOKING_CALLS}.
	 * @param array<int, mixed> $args The arguments after the calendar.
	 * @return mixed What it answered; a WP_Error when it threw or the key books nothing.
	 */
	private static function ask( string $key, string $call, array $args ): mixed {
		$split = self::split( $key );
		if ( null === $split || null === $split['source']['booking'] ) {
			return self::failed();
		}
		try {
			return call_user_func_array( $split['source']['booking'][ $call ], array_merge( array( $split['calendar'] ), $args ) );
		} catch ( Throwable $e ) {
			return self::failed();
		}
	}
}
