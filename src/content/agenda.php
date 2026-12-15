<?php
/**
 * The coming events an agenda item shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Panel\Signal;

/**
 * An agenda (#477) lists the coming events of Free Form Certificate's
 * public audience calendars on a panel. The events are read through that
 * plugin's contract (rpgmem/ffcertificate#3276): `ffc_audience_api` answers
 * the version, `ffc_audience_catalogue` the calendars, their spaces and the
 * audiences, `ffc_audience_events` the events of a date range. Nothing here
 * names one of its classes, so either plugin runs without the other, and
 * the contract answers only what a public calendar already shows: never a
 * person, never a private calendar or a cancelled booking.
 *
 * A panel's poll must not read another plugin's tables every time, so an
 * item's events are kept for an hour ({@see self::TTL}), keyed by the day,
 * the item's filters and the moment a booking last changed: a booking
 * created, changed, overridden or cancelled ({@see self::HOOKS}) moves that
 * moment and marks the content signal of every location with an agenda, so
 * panels read it at once. A change the hooks do not see waits at most the
 * hour, and when the answer read again differs from the one before, the
 * location's content signal is marked too, so its other panels follow.
 *
 * The entry carries every text the panel prints, formatted here in the
 * site's language and timezone; the panel decides from its own clock only
 * which event is on now and which has finished.
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Entry from Schedule
 * @phpstan-import-type Window from Schedule
 * @phpstan-type AgendaEvent array{id: int, title: string, day: string, all_day: bool, spans: array<string, array{0: string, 1: string}>, last: string, time: string, until: string, strip: string, strip_now: string, several: bool, space: string, audiences: list<array{name: string, color: string}>, more: string}
 */
final class Agenda {

	/**
	 * The contract version this plugin speaks.
	 */
	public const API = 1;

	/**
	 * Seconds an item's events are kept before they are read again.
	 */
	public const TTL = HOUR_IN_SECONDS;

	/**
	 * The most events one read asks for, so the panel still has enough to
	 * show after hiding the ones already over.
	 */
	public const READ_LIMIT = 50;

	/**
	 * The option holding the moment a booking last changed.
	 */
	public const CHANGED = 'waitcast_agenda_changed';

	/**
	 * The prefix of the transients holding an item's events.
	 */
	public const CACHE = 'waitcast_agenda_';

	/**
	 * The prefix of the transients holding the version of an item's last
	 * answer, which tells a changed answer from the first one.
	 */
	public const SEEN = 'waitcast_agenda_seen_';

	/**
	 * Free Form Certificate's actions on a booking.
	 */
	public const HOOKS = array(
		'ffc_audience_booking_created',
		'ffc_audience_booking_changed',
		'ffc_audience_booking_overridden',
		'ffc_audience_booking_cancelled',
	);

	/**
	 * Hook Free Form Certificate's booking actions. They never fire without
	 * that plugin, so nothing here checks for it.
	 */
	public static function register(): void {
		foreach ( self::HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'changed' ), 10, 0 );
		}
	}

	/**
	 * Whether the contract answers in a version this plugin speaks.
	 */
	public static function available(): bool {
		$version = apply_filters( 'ffc_audience_api', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which answers its contract's version.
		$version = is_int( $version ) || ( is_string( $version ) && ctype_digit( $version ) ) ? (int) $version : 0;
		return self::API <= $version;
	}

	/**
	 * The calendars with their spaces, and the audiences, as the contract
	 * answers them; empty lists without it.
	 *
	 * @return array{schedules: list<array{id: int, name: string, spaces: list<array{id: int, name: string}>}>, audiences: list<array{id: int, name: string, parent_id: int}>}
	 */
	public static function catalogue(): array {
		$empty = array(
			'schedules' => array(),
			'audiences' => array(),
		);
		if ( ! self::available() ) {
			return $empty;
		}
		$answer = apply_filters( 'ffc_audience_catalogue', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which answers its calendars.
		if ( ! is_array( $answer ) ) {
			return $empty;
		}
		$schedules = array();
		foreach ( self::rows( $answer['schedules'] ?? null ) as $schedule ) {
			$spaces = array();
			foreach ( self::rows( $schedule['spaces'] ?? null ) as $space ) {
				$spaces[] = array(
					'id'   => self::int( $space['id'] ?? 0 ),
					'name' => self::text( $space['name'] ?? '' ),
				);
			}
			$schedules[] = array(
				'id'     => self::int( $schedule['id'] ?? 0 ),
				'name'   => self::text( $schedule['name'] ?? '' ),
				'spaces' => $spaces,
			);
		}
		$audiences = array();
		foreach ( self::rows( $answer['audiences'] ?? null ) as $audience ) {
			$audiences[] = array(
				'id'        => self::int( $audience['id'] ?? 0 ),
				'name'      => self::text( $audience['name'] ?? '' ),
				'parent_id' => self::int( $audience['parent_id'] ?? 0 ),
			);
		}
		return array(
			'schedules' => $schedules,
			'audiences' => $audiences,
		);
	}

	/**
	 * A booking changed: every agenda reads its events again, and the panels
	 * of every location with one are told.
	 */
	public static function changed(): void {
		update_option( self::CHANGED, microtime( true ), false );
		$marked = array();
		foreach ( ContentItems::where( array( 'kind' => ContentItems::KIND_AGENDA ) ) as $item ) {
			$location = (int) $item['location_id'];
			if ( ! isset( $marked[ $location ] ) ) {
				Signal::mark( $location, Signal::CONTENT );
				$marked[ $location ] = true;
			}
		}
	}

	/**
	 * An agenda as the panel draws it, or null while the contract does not
	 * answer or no event is found.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param string               $day    The day, `Y-m-d`, in the site's timezone.
	 * @param array<string, mixed> $window The item's time window.
	 * @phpstan-param Item $item
	 * @phpstan-param Window $window
	 * @return array<string, mixed>|null
	 * @phpstan-return Entry|null
	 */
	public static function entry( array $item, string $day, array $window ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$agenda = self::read( $item, $day );
		if ( array() === $agenda['events'] ) {
			return null;
		}
		return array(
			'id'      => $item['id'],
			'kind'    => $item['kind'],
			'url'     => '',
			'title'   => $item['caption_title'],
			'bytes'   => 0,
			'version' => $agenda['version'],
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
			'agenda'  => array(
				'subtitle' => $agenda['subtitle'],
				'count'    => $item['agenda_count'],
				'days'     => $agenda['days'],
				'events'   => $agenda['events'],
			),
		) + $window;
	}

	/**
	 * An item's events for a day, from the cache when it holds them.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d`.
	 * @phpstan-param Item $item
	 * @return array{version: string, subtitle: string, days: array<string, string>, events: list<AgendaEvent>}
	 */
	private static function read( array $item, string $day ): array {
		$changed = get_option( self::CHANGED, 0 );
		$filters = implode( '|', array( $item['agenda_schedules'], $item['agenda_spaces'], $item['agenda_audiences'], $item['agenda_days'], $item['agenda_show'] ) );
		$key     = self::CACHE . $item['id'] . '_' . substr( md5( $day . '|' . $filters . '|' . ( is_scalar( $changed ) ? (string) $changed : '' ) . '|' . determine_locale() ), 0, 12 );
		$kept    = get_transient( $key );
		if ( is_array( $kept ) && isset( $kept['version'], $kept['subtitle'], $kept['days'], $kept['events'] ) ) {
			/**
			 * What this method stored.
			 *
			 * @var array{version: string, subtitle: string, days: array<string, string>, events: list<AgendaEvent>} $kept
			 */
			return $kept;
		}

		$agenda = self::build( $item, $day );
		set_transient( $key, $agenda, self::TTL );

		// A new answer for the same item tells the location's other panels.
		$seen = get_transient( self::SEEN . $item['id'] );
		if ( is_string( $seen ) && $seen !== $agenda['version'] ) {
			Signal::mark( (int) $item['location_id'], Signal::CONTENT );
		}
		set_transient( self::SEEN . $item['id'], $agenda['version'], DAY_IN_SECONDS );
		return $agenda;
	}

	/**
	 * An item's events for a day, read from the contract and formatted.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d`.
	 * @phpstan-param Item $item
	 * @return array{version: string, subtitle: string, days: array<string, string>, events: list<AgendaEvent>}
	 */
	private static function build( array $item, string $day ): array {
		$last  = self::shift( $day, $item['agenda_days'] - 1 );
		$query = array(
			'start_date'   => $day,
			'end_date'     => $last,
			'schedule_ids' => ContentItems::agendaIds( $item, 'agenda_schedules' ),
			'space_ids'    => ContentItems::agendaIds( $item, 'agenda_spaces' ),
			'audience_ids' => ContentItems::agendaIds( $item, 'agenda_audiences' ),
			'limit'        => self::READ_LIMIT,
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which answers the events of a range.
		$answer = apply_filters( 'ffc_audience_events', null, $query );

		$space     = 0 !== ( $item['agenda_show'] & ContentItems::AGENDA_SPACE );
		$audiences = 0 !== ( $item['agenda_show'] & ContentItems::AGENDA_AUDIENCE );

		$events = array();
		$days   = array();
		foreach ( self::rows( $answer ) as $row ) {
			$event = self::event( $row, $day, $last, $space, $audiences );
			if ( null === $event ) {
				continue;
			}
			$events[]              = $event;
			$days[ $event['day'] ] = self::heading( $event['day'], $day );
		}
		$subtitle = $space ? self::subtitle( $item ) : '';
		return array(
			'version'  => substr( md5( (string) wp_json_encode( array( $item['caption_title'], $subtitle, $days, $events ) ) ), 0, 12 ),
			'subtitle' => $subtitle,
			'days'     => $days,
			'events'   => $events,
		);
	}

	/**
	 * One event as the panel draws it, or null when it books no day of the
	 * range or cannot be read.
	 *
	 * @param array<mixed, mixed> $row       The event the contract answered.
	 * @param string              $today     The first day of the range.
	 * @param string              $last      The last day of the range.
	 * @param bool                $space     Whether the space shows.
	 * @param bool                $audiences Whether the audiences show.
	 * @return AgendaEvent|null
	 */
	private static function event( array $row, string $today, string $last, bool $space, bool $audiences ): ?array {
		$title  = self::text( $row['title'] ?? '' );
		$booked = array_values( array_filter( is_array( $row['days'] ?? null ) ? $row['days'] : array(), array( self::class, 'isDay' ) ) );
		sort( $booked );
		$inside = array_values( array_filter( $booked, static fn( string $d ): bool => $d >= $today && $d <= $last ) );
		if ( '' === $title || array() === $inside ) {
			return null;
		}
		$all_day = true === ( $row['all_day'] ?? false );
		$spans   = array();
		$times   = is_array( $row['times'] ?? null ) ? $row['times'] : array();
		foreach ( $booked as $d ) {
			$hours       = is_array( $times[ $d ] ?? null ) ? $times[ $d ] : array();
			$spans[ $d ] = array( self::time( $hours['start'] ?? '' ), self::time( $hours['end'] ?? '' ) );
		}
		$first = $inside[0];
		$final = (string) end( $booked );
		if ( ! $all_day && ( '' === $spans[ $first ][0] || '' === $spans[ $first ][1] ) ) {
			return null;
		}
		// The days it books that matter to the panel: the range's and its last.
		$spans = array_intersect_key( $spans, array_flip( array_merge( $inside, array( $final ) ) ) );

		$several = $final !== $first;
		$time    = $all_day ? __( 'All day', 'waitcast' ) : $spans[ $first ][0];
		/* translators: %s: when an event ends, a time such as 11:30 or a day such as "Thu, 17 Dec". */
		$until = __( 'until %s', 'waitcast' );
		if ( $several ) {
			$until = sprintf( $until, self::date( $final, 'D, j M' ) );
		} else {
			$until = $all_day ? '' : sprintf( $until, $spans[ $first ][1] );
		}
		if ( $all_day ) {
			$strip = __( 'all day', 'waitcast' );
		} else {
			/* translators: 1: when an event starts, 2: when it ends, both times such as 14:00. */
			$strip = sprintf( __( '%1$s to %2$s', 'waitcast' ), $spans[ $first ][0], $spans[ $first ][1] );
		}
		if ( $several ) {
			/* translators: 1: an event's hours such as "14:00 to 16:00", 2: its last day such as "Thu 17/12". */
			$strip = sprintf( __( '%1$s, until %2$s', 'waitcast' ), $strip, self::date( $final, 'D d/m' ) );
		}
		/* translators: 1: the day such as "Today" or "Wed, 16 Dec", 2: the event's hours. */
		$strip = sprintf( __( '%1$s · %2$s', 'waitcast' ), self::short( $first, $today ), $strip );
		// The same line while the event is on: until when, from now.
		/* translators: %s: when an event ends, a time such as 11:30 or a day such as "Thu 17/12". */
		$ends = $several ? sprintf( __( 'until %s', 'waitcast' ), self::date( $final, 'D d/m' ) ) : ( $all_day ? __( 'all day', 'waitcast' ) : sprintf( __( 'until %s', 'waitcast' ), $spans[ $first ][1] ) );
		/* translators: 1: "Now", 2: when the event ends, such as "until 11:30". */
		$strip_now = sprintf( __( '%1$s · %2$s', 'waitcast' ), __( 'Now', 'waitcast' ), $ends );

		$attached = $audiences ? self::rows( $row['audiences'] ?? null ) : array();
		$listed   = array();
		$more     = '';
		if ( count( $attached ) > 1 ) {
			/* translators: %d: how many audiences an event is for. */
			$more = sprintf( _n( '%d audience', '%d audiences', count( $attached ), 'waitcast' ), count( $attached ) );
		} elseif ( 1 === count( $attached ) ) {
			$listed[] = array(
				'name'  => self::text( $attached[0]['name'] ?? '' ),
				'color' => self::color( $attached[0]['color'] ?? '' ),
			);
		}
		$place = is_array( $row['space'] ?? null ) ? self::text( $row['space']['name'] ?? '' ) : '';

		return array(
			'id'        => self::int( $row['id'] ?? 0 ),
			'title'     => $title,
			'day'       => $first,
			'all_day'   => $all_day,
			'spans'     => $spans,
			'last'      => $final,
			'time'      => $time,
			'until'     => $until,
			'strip'     => $strip,
			'strip_now' => $strip_now,
			'several'   => $several,
			'space'     => $space ? $place : '',
			'audiences' => $listed,
			'more'      => $more,
		);
	}

	/**
	 * What the agenda's heading says beside its title: every space, or the
	 * names of the ones it is kept to.
	 *
	 * @param array<string, mixed> $item The item.
	 * @phpstan-param Item $item
	 */
	private static function subtitle( array $item ): string {
		$chosen = ContentItems::agendaIds( $item, 'agenda_spaces' );
		if ( array() === $chosen ) {
			return __( 'All spaces', 'waitcast' );
		}
		$names = array();
		foreach ( self::catalogue()['schedules'] as $schedule ) {
			foreach ( $schedule['spaces'] as $space ) {
				if ( in_array( $space['id'], $chosen, true ) && '' !== $space['name'] ) {
					$names[ $space['name'] ] = true;
				}
			}
		}
		return implode( ', ', array_keys( $names ) );
	}

	/**
	 * A day's heading in the list: today, tomorrow, or its date.
	 *
	 * @param string $day   The day, `Y-m-d`.
	 * @param string $today Today, `Y-m-d`.
	 */
	private static function heading( string $day, string $today ): string {
		$date = self::date( $day, 'D, j M' );
		if ( $day === $today ) {
			/* translators: %s: today's date such as "Mon, 14 Dec". */
			return sprintf( __( 'Today · %s', 'waitcast' ), $date );
		}
		if ( self::shift( $today, 1 ) === $day ) {
			/* translators: %s: tomorrow's date such as "Tue, 15 Dec". */
			return sprintf( __( 'Tomorrow · %s', 'waitcast' ), $date );
		}
		return $date;
	}

	/**
	 * A day in a strip's line: today, tomorrow, or its date.
	 *
	 * @param string $day   The day, `Y-m-d`.
	 * @param string $today Today, `Y-m-d`.
	 */
	private static function short( string $day, string $today ): string {
		if ( $day === $today ) {
			return __( 'Today', 'waitcast' );
		}
		if ( self::shift( $today, 1 ) === $day ) {
			return __( 'Tomorrow', 'waitcast' );
		}
		return self::date( $day, 'D, j M' );
	}

	/**
	 * A wall-clock day in the site's language.
	 *
	 * @param string $day    The day, `Y-m-d`.
	 * @param string $format The format.
	 */
	private static function date( string $day, string $format ): string {
		$at = date_create_immutable( $day . ' 12:00:00', wp_timezone() );
		return false === $at ? $day : (string) wp_date( $format, $at->getTimestamp() );
	}

	/**
	 * A day some days after another, on the calendar.
	 *
	 * @param string $day  The day, `Y-m-d`.
	 * @param int    $days How many days after it.
	 */
	private static function shift( string $day, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $day . ' 00:00:00 UTC +' . max( 0, $days ) . ' days' ) );
	}

	/**
	 * Whether a value is a day, `Y-m-d`.
	 *
	 * @param mixed $value The value.
	 */
	public static function isDay( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
	}

	/**
	 * A time as `HH:MM`, or the empty string.
	 *
	 * @param mixed $value The value.
	 */
	private static function time( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d/', $value ) ? substr( $value, 0, 5 ) : '';
	}

	/**
	 * The arrays of a list; anything else is dropped.
	 *
	 * @param mixed $value The list.
	 * @return list<array<mixed, mixed>>
	 */
	private static function rows( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	/**
	 * Plain text, since a panel is a public screen.
	 *
	 * @param mixed $value The value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
	}

	/**
	 * A positive id, or 0.
	 *
	 * @param mixed $value The value.
	 */
	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * A hex colour, or the empty string.
	 *
	 * @param mixed $value The value.
	 */
	private static function color( mixed $value ): string {
		$color = is_string( $value ) ? sanitize_hex_color( $value ) : null;
		return is_string( $color ) ? $color : '';
	}
}
