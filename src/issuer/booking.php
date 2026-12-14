<?php
/**
 * Booking at the issuer.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Bookings\Booker;
use WaitCast\Bookings\Sources;
use WaitCast\Model\Devices;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_Error;

/**
 * What an issuer that books may offer and do (#305).
 *
 * The calendars are the ones linked to the active services of the issuer's
 * location whose source books them; the days start tomorrow, because a
 * booking for the next few minutes is a ticket with extra steps; the person
 * gives a full name, an e-mail and a CPF or RF and agrees to the calendar's
 * terms. All of it is checked here before the source is asked, and the
 * source applies every rule of its calendar. WaitCast keeps none of it: the
 * document goes to the source and nowhere else, never into an answer, an
 * option, a transient or a log.
 *
 * @phpstan-import-type Device from Devices
 * @phpstan-import-type Slot from Booker
 */
final class Booking {

	/**
	 * How many days, from tomorrow, the issuer offers.
	 */
	public const DAYS_AHEAD = 60;

	/**
	 * A linked calendar's source no longer lists it (#436).
	 */
	public const UNBOOKABLE_GONE = 'gone';

	/**
	 * A linked calendar's source reads booking codes but does not book
	 * (#436).
	 */
	public const UNBOOKABLE_READS_ONLY = 'reads_only';

	/**
	 * A linked calendar's source refuses its terms, so an issuer cannot book
	 * it now (#436).
	 */
	public const UNBOOKABLE_REFUSED = 'refused';

	/**
	 * Prefix of the transient that counts a device's booking attempts in the
	 * current hour; the device id follows.
	 */
	public const RATE_PREFIX = 'waitcast_book_';

	/**
	 * A CPF (11 digits) or an RF (7 digits), once everything but digits is
	 * taken out.
	 */
	public const DOCUMENT_PATTERN = '/^(?:\d{7}|\d{11})$/';

	/**
	 * What this issuer books, one choice per active service of its location
	 * whose linked calendar can be booked from an issuer, in the services'
	 * order (#444). A person picks the service, the name on the ticket
	 * screen, never a source's calendar name; two services linked to one
	 * calendar are both offered.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @return list<array{calendar: string, service: int, name: string, consent: string, approval: bool}>|WP_Error
	 */
	public static function calendars( array $device ): array|WP_Error {
		$refused = Purpose::refusesQueue( $device );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! Mode::books( Mode::of( $device ) ) ) {
			return Mode::refused();
		}
		$offered = array();
		foreach ( self::linked( $device['location_id'] ) as $key ) {
			$split = Booker::split( $key );
			$terms = Booker::terms( $key );
			if ( null !== $terms && null !== $split && isset( Sources::listed( $split['source'] )[ $split['calendar'] ] ) ) {
				$offered[ $key ] = $terms;
			}
		}
		$choices = array();
		foreach ( self::services( $device['location_id'] ) as $row ) {
			$key = (string) $row['booking_calendar'];
			if ( ! isset( $offered[ $key ] ) ) {
				continue;
			}
			$choices[] = array(
				'calendar' => $key,
				'service'  => (int) $row['id'],
				'name'     => (string) $row['name'],
				'consent'  => $offered[ $key ]['consent'],
				'approval' => $offered[ $key ]['approval'],
			);
		}
		return $choices;
	}

	/**
	 * Why an issuer would not offer a linked calendar under "Book another
	 * day", or '' when it would (#436). The same checks as calendars(), in
	 * the order they fail, so the admin screens say what the issuer does.
	 *
	 * @param string $key `<source>:<calendar>`.
	 */
	public static function unbookable( string $key ): string {
		$parts  = explode( ':', $key, 2 );
		$source = 2 === count( $parts ) ? Sources::get( $parts[0] ) : null;
		if ( null === $source || ! isset( Sources::listed( $source )[ $parts[1] ] ) ) {
			return self::UNBOOKABLE_GONE;
		}
		if ( null === $source['booking'] ) {
			return self::UNBOOKABLE_READS_ONLY;
		}
		return null === Booker::terms( $key ) ? self::UNBOOKABLE_REFUSED : '';
	}

	/**
	 * Whether a location has a calendar its issuers could show under "Book
	 * another day" (#436), whatever an issuer's mode.
	 *
	 * @param int $location The location.
	 */
	public static function offersCalendar( int $location ): bool {
		foreach ( self::linked( $location ) as $key ) {
			if ( '' === self::unbookable( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A calendar's days with free places, from tomorrow.
	 *
	 * @param array<string, mixed> $device   The issuer's row.
	 * @phpstan-param Device $device
	 * @param string               $calendar `<source>:<calendar>`.
	 * @param int                  $now      The moment, Unix UTC seconds.
	 * @return list<array{day: string, free: int}>|WP_Error
	 */
	public static function days( array $device, string $calendar, int $now ): array|WP_Error {
		$refused = self::check( $device, $calendar );
		if ( null !== $refused ) {
			return $refused;
		}
		$window = self::window( $now );
		$days   = array();
		foreach ( Booker::days( $calendar, $window['from'], $window['to'] ) as $day => $free ) {
			$days[] = array(
				'day'  => $day,
				'free' => $free,
			);
		}
		return $days;
	}

	/**
	 * A day's free slots.
	 *
	 * @param array<string, mixed> $device   The issuer's row.
	 * @phpstan-param Device $device
	 * @param string               $calendar `<source>:<calendar>`.
	 * @param string               $day      `Y-m-d`.
	 * @param int                  $now      The moment, Unix UTC seconds.
	 * @return list<Slot>|WP_Error
	 */
	public static function slots( array $device, string $calendar, string $day, int $now ): array|WP_Error {
		$refused = self::check( $device, $calendar ) ?? self::checkDay( $day, $now );
		if ( null !== $refused ) {
			return $refused;
		}
		return Booker::slots( $calendar, $day );
	}

	/**
	 * Book a slot for the person typed at the issuer. The day's slots are
	 * asked of the source again first, and a slot no longer free is a 409.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param array<string, mixed> $input  `calendar`, `day`, `slot`, `name`, `email`, `document`, `consent`.
	 * @param int                  $now    The moment, Unix UTC seconds.
	 * @return array{status: string, code: string, day: string, start: string, end: string, label: string, calendar: string}|WP_Error
	 */
	public static function book( array $device, array $input, int $now ): array|WP_Error {
		$refused = Purpose::refusesQueue( $device );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! Mode::books( Mode::of( $device ) ) ) {
			return Mode::refused();
		}
		if ( ! self::withinRate( $device['id'], $now ) ) {
			return new WP_Error( 'waitcast_rate_limited', __( 'Too many bookings from this issuer. Try again later.', 'waitcast' ), array( 'status' => 429 ) );
		}
		$calendar = is_string( $input['calendar'] ?? null ) ? $input['calendar'] : '';
		$day      = is_string( $input['day'] ?? null ) ? $input['day'] : '';
		$slot     = is_string( $input['slot'] ?? null ) ? $input['slot'] : '';
		$refused  = self::check( $device, $calendar ) ?? self::checkDay( $day, $now );
		if ( null !== $refused ) {
			return $refused;
		}
		$person = self::person( $input );
		if ( $person instanceof WP_Error ) {
			return $person;
		}
		$chosen = null;
		foreach ( Booker::slots( $calendar, $day ) as $free ) {
			if ( $free['id'] === $slot ) {
				$chosen = $free;
				break;
			}
		}
		if ( null === $chosen ) {
			return new WP_Error( 'waitcast_slot_gone', __( 'This time is no longer free. Choose another.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$booked = Booker::book( $calendar, $day, $slot, $person );
		if ( $booked instanceof WP_Error ) {
			return $booked;
		}
		$split = Booker::split( $calendar );
		return array(
			'status'   => $booked['status'],
			'code'     => $booked['code'],
			'day'      => $day,
			'start'    => $chosen['start'],
			'end'      => $chosen['end'],
			'label'    => $chosen['label'],
			'calendar' => null === $split ? '' : ( Sources::listed( $split['source'] )[ $split['calendar'] ] ?? '' ),
		);
	}

	/**
	 * The first and the last day the issuer offers, `Y-m-d` in the site's
	 * timezone: tomorrow, and {@see self::DAYS_AHEAD} days on.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array{from: string, to: string}
	 */
	public static function window( int $now ): array {
		$today = new \DateTimeImmutable( '@' . $now );
		$today = $today->setTimezone( wp_timezone() )->setTime( 0, 0 );
		return array(
			'from' => $today->modify( '+1 day' )->format( 'Y-m-d' ),
			'to'   => $today->modify( '+' . self::DAYS_AHEAD . ' days' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * The person as typed, checked, or the refusal naming the field. The
	 * document's refusal never repeats what was typed.
	 *
	 * @param array<string, mixed> $input The request's values.
	 * @return array{name: string, email: string, document: string, consent: bool}|WP_Error
	 */
	private static function person( array $input ): array|WP_Error {
		$name     = is_string( $input['name'] ?? null ) ? TicketService::cleanName( $input['name'] ) : '';
		$email    = is_string( $input['email'] ?? null ) ? sanitize_email( $input['email'] ) : '';
		$document = is_string( $input['document'] ?? null ) ? (string) preg_replace( '/\D/', '', $input['document'] ) : '';
		if ( ! Issuer::fullName( $name ) ) {
			return self::field( 'name', __( 'Type your full name, with at least a first and a last name.', 'waitcast' ) );
		}
		if ( '' === $email || ! is_email( $email ) ) {
			return self::field( 'email', __( 'Type a valid e-mail address.', 'waitcast' ) );
		}
		if ( 1 !== preg_match( self::DOCUMENT_PATTERN, $document ) ) {
			return self::field( 'document', __( 'Type your CPF (11 digits) or your RF (7 digits).', 'waitcast' ) );
		}
		if ( true !== ( $input['consent'] ?? null ) ) {
			return self::field( 'consent', __( 'Agree to the terms to book.', 'waitcast' ) );
		}
		return array(
			'name'     => $name,
			'email'    => $email,
			'document' => $document,
			'consent'  => true,
		);
	}

	/**
	 * A refusal naming the field it concerns, so the screen marks it.
	 *
	 * @param string $field   The field.
	 * @param string $message What the issuer shows.
	 */
	private static function field( string $field, string $message ): WP_Error {
		return new WP_Error(
			'waitcast_book_invalid',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * The refusal for an issuer that does not book, or a calendar it does
	 * not offer; null when both are fine.
	 *
	 * @param array<string, mixed> $device   The issuer's row.
	 * @phpstan-param Device $device
	 * @param string               $calendar `<source>:<calendar>`.
	 */
	private static function check( array $device, string $calendar ): ?WP_Error {
		$refused = Purpose::refusesQueue( $device );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! Mode::books( Mode::of( $device ) ) ) {
			return Mode::refused();
		}
		if ( ! in_array( $calendar, self::linked( $device['location_id'] ), true ) || null === Booker::terms( $calendar ) ) {
			return new WP_Error( 'waitcast_calendar_unavailable', __( 'This calendar cannot be booked here.', 'waitcast' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * The refusal for a day outside the issuer's window; null when inside.
	 *
	 * @param string $day `Y-m-d`.
	 * @param int    $now The moment, Unix UTC seconds.
	 */
	private static function checkDay( string $day, int $now ): ?WP_Error {
		$window = self::window( $now );
		if ( ! Booker::isDay( $day ) || $day < $window['from'] || $day > $window['to'] ) {
			return new WP_Error( 'waitcast_day_unavailable', __( 'Choose a day from tomorrow on.', 'waitcast' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * The calendar keys linked to the active services of the issuer's
	 * location whose source books, each once, in the services' order.
	 *
	 * @param int $location The location.
	 * @return list<string>
	 */
	private static function linked( int $location ): array {
		$keys = array();
		foreach ( self::services( $location ) as $row ) {
			$key = (string) $row['booking_calendar'];
			if ( ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * The active services of a location linked to a calendar in the
	 * `<source>:<calendar>` shape, in their order.
	 *
	 * @param int $location The location.
	 * @return list<array<string, mixed>>
	 */
	private static function services( int $location ): array {
		$rows = array();
		foreach ( Services::where(
			array(
				'location_id' => $location,
				'active'      => true,
			),
			'position'
		) as $row ) {
			$key = is_string( $row['booking_calendar'] ?? null ) ? $row['booking_calendar'] : '';
			if ( '' !== $key && null !== Booker::split( $key ) ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Count one booking attempt for a device, and whether it is within the
	 * hour's limit. A refused attempt counts too.
	 *
	 * @param int $device Device id.
	 * @param int $now    The moment, Unix UTC seconds.
	 */
	private static function withinRate( int $device, int $now ): bool {
		$key    = self::RATE_PREFIX . $device;
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= HOUR_IN_SECONDS ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $key, $window, HOUR_IN_SECONDS );
		return $window['count'] <= Settings::bookRate();
	}
}
