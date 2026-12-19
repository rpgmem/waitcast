<?php
/**
 * What a paired issuer shows and issues.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Bookings\Sources;
use WaitCast\Follow\Page as FollowPage;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Panel\Signal;
use WaitCast\Privacy\Names;
use WaitCast\Queue\Codes;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Sectors;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_Error;

/**
 * The issuer's two questions: what it may issue now, and issue one.
 *
 * A device issues only for its own location, at most {@see Settings::issueRate()}
 * tickets a minute, and only under a full name: two words or more of letters,
 * apostrophes and hyphens. The name rule belongs to the issuer's form, not to
 * {@see TicketService}, which the console and bookings call with other names.
 * A booking's code (#56) gives its own name, read from the source that
 * claims it, and counts against the same rate.
 *
 * @phpstan-import-type Device from Devices
 * @phpstan-import-type Wait from Estimate
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-import-type Booking from Sources as ScannedBooking
 * @phpstan-import-type Input from Capture as AccessInput
 */
final class Issuer {

	/**
	 * A full name: two words or more, each starting with a letter.
	 */
	public const NAME_PATTERN = "/^\\p{L}[\\p{L}'’-]*(?: \\p{L}[\\p{L}'’-]*)+$/u";

	/**
	 * Prefix of the transient that counts a device's tickets in the current
	 * minute; the device id follows.
	 */
	public const RATE_PREFIX = 'waitcast_issue_';

	/**
	 * Seconds between two asks of the issuer's route however still its
	 * signal (#520): what no write marks, such as a booking source or the
	 * theme's logo, reaches the screen within this.
	 */
	public const SIGNAL_HEARTBEAT = 300;

	/**
	 * What the issuer shows: its location, whether it issues now and, when
	 * not, when it next does, each active service with the wait for each
	 * type, and whether a booking's code can be read.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param int                  $now    The moment, Unix UTC seconds.
	 * @return array{location: array{id: int, name: string}|null, issuing: bool, next_opening: int|null, services: list<array{id: int, name: string, queue: int, waits: array{general: array{ahead: int|null, minutes: int|null}, priority: array{ahead: int|null, minutes: int|null}, tiers: array<string, array{ahead: int|null, minutes: int|null}>}|null}>, tiers?: list<array{id: string, name: string, color: string, groups: list<string>, text: string}>, bookings: bool, purpose: string, access: array{fields: array<string, string>, notice: string}|null, mode: string, display: array{ahead: bool, estimate: bool}, camera: string, camera_switch: bool, closed_title: string, signal: array{url: string, heartbeat: int}|null, changes_at: int|null, sectors: list<array{id: int, name: string, place: string, services: int, open: bool, opens: string}>|null, terms: array<string, string>|null, printing: array{print: bool, connection: string, width: int, codepage: string, header: list<string>, setup_until: int|null}}
	 */
	public static function state( array $device, int $now ): array {
		$location = Locations::find( $device['location_id'] );
		if ( null === $location || ! $location['active'] ) {
			return array(
				'location'      => null,
				'issuing'       => false,
				'next_opening'  => null,
				'services'      => array(),
				'bookings'      => false,
				'purpose'       => Purpose::of( $device ),
				'access'        => self::access( $device ),
				'mode'          => Mode::of( $device ),
				'display'       => self::display( $device ),
				'camera'        => Display::camera( $device ),
				'camera_switch' => Display::cameraSwitch( $device ),
				'closed_title'  => Display::closedTitle( $device ),
				'signal'        => null,
				'changes_at'    => null,
				'sectors'       => null,
				'terms'         => null,
				'printing'      => Printing::state( $device, null, $now ),
			);
		}
		$id       = (int) $location['id'];
		$issuing  = OpeningHours::issuing( $id, $now );
		$next     = $issuing ? null : OpeningHours::nextOpening( $id, $now );
		$display  = self::display( $device );
		$tiers    = PriorityTiers::ids();
		$services = array();
		$changes  = $issuing ? OpeningHours::issuingUntil( $id, $now ) : $next;
		$open     = array();
		$counts   = array();
		foreach ( Services::where(
			array(
				'location_id' => $id,
				'active'      => true,
			),
			'position'
		) as $row ) {
			// A queue with hours of its own may be closed while the location
			// issues (#577): its services leave the screen until it opens,
			// which is a moment the screen must ask again at.
			$queue = (int) $row['queue_id'];
			// Every active service counts for its sector (#585), open or not.
			$counts[ $queue ] = ( $counts[ $queue ] ?? 0 ) + 1;
			if ( $issuing && ! isset( $open[ $queue ] ) ) {
				$open[ $queue ] = OpeningHours::issuing( $id, $now, $queue );
				$turn           = $open[ $queue ] ? OpeningHours::issuingUntil( $id, $now, $queue ) : OpeningHours::nextOpening( $id, $now, $queue );
				$changes        = null === $turn ? $changes : min( $changes ?? $turn, $turn );
			}
			if ( $issuing && ! $open[ $queue ] ) {
				continue;
			}
			$service    = self::service( $row );
			$services[] = array(
				'id'    => $service['id'],
				'name'  => (string) $row['name'],
				'queue' => $queue,
				// Left out with the issuer's estimate off (#332): the server
				// never sends what the screen may not show.
				'waits' => $display['estimate'] ? self::waits( $service, $tiers, $display['ahead'], $now ) : null,
			);
		}
		return array(
			'location'      => array(
				'id'   => $id,
				'name' => (string) $location['name'],
			),
			'issuing'       => $issuing,
			'next_opening'  => $next,
			'services'      => $services,
			// The priority levels, one card each, in calling order (#503).
			'tiers'         => PriorityTiers::shown(),
			// Whether a booking's code can be read here (#60): a source is
			// registered and the issuer shows the card (#332). Which service
			// it gives is decided when it is read.
			'bookings'      => array() !== Sources::all() && Display::of( $device )[ Display::BOOKING_CARD ],
			// What this issuer is for (#376): the queue, access or both.
			'purpose'       => Purpose::of( $device ),
			// What it asks for when it records access (#377), null otherwise.
			'access'        => self::access( $device ),
			// What this issuer offers (#305): tickets, bookings or both.
			'mode'          => Mode::of( $device ),
			// What it shows of the wait (#332).
			'display'       => $display,
			// Which camera reads a booking's code (#332).
			'camera'        => Display::camera( $device ),
			'camera_switch' => Display::cameraSwitch( $device ),
			// The closed screen's own heading, '' for the default (#342).
			'closed_title'  => Display::closedTitle( $device ),
			// The location's change signal (#520): the screen reads that file
			// and asks this route when it moves, at the heartbeat, or at
			// `changes_at`, the clock's next turn, which no write marks.
			'signal'        => self::signal( $id ),
			'changes_at'    => $changes,
			// The sector step (#585): null where the issuer lists the
			// services in one step.
			'sectors'       => $issuing ? self::sectors( $location, $counts, $open, $now ) : null,
			// What the location calls its queues, for the sector step (#583).
			'terms'         => QueueTerm::issuer( QueueTerm::of( $location ) ),
			// Whether it prints its tickets and how (#599), the paper's
			// header, and when a printer setup code ends, while one waits.
			'printing'      => Printing::state( $device, $location, $now ),
		);
	}

	/**
	 * The sectors the issuer asks for first (#585), or null: a location
	 * coded per sector groups its services by queue once more than one
	 * queue has an active service. A closed queue stays, greyed, with when
	 * it opens again, so the person knows it exists and is not open now.
	 *
	 * @param array<string, mixed> $location The location row.
	 * @param array<int, int>      $counts   Active services per queue.
	 * @param array<int, bool>     $open     Whether each queue issues now.
	 * @param int                  $now      The moment, Unix UTC seconds.
	 * @return list<array{id: int, name: string, place: string, services: int, open: bool, opens: string}>|null
	 */
	private static function sectors( array $location, array $counts, array $open, int $now ): ?array {
		if ( ! Locations::bySector( $location ) || count( $counts ) < 2 ) {
			return null;
		}
		$id      = (int) $location['id'];
		$sectors = array();
		foreach ( Queues::where( array( 'location_id' => $id ), 'position' ) as $queue ) {
			$qid = (int) $queue['id'];
			if ( ! isset( $counts[ $qid ] ) ) {
				continue;
			}
			$opens     = $open[ $qid ] ? null : OpeningHours::nextOpening( $id, $now, $qid );
			$sectors[] = array(
				'id'       => $qid,
				'name'     => (string) $queue['name'],
				'place'    => (string) $queue['place'],
				'services' => $counts[ $qid ],
				'open'     => $open[ $qid ],
				'opens'    => null === $opens ? '' : OpeningHours::inWords( $opens, $now ),
			);
		}
		return $sectors;
	}

	/**
	 * The location's change signal for the issuer, or null when the file
	 * cannot be served (#520).
	 *
	 * @param int $location Location id.
	 * @return array{url: string, heartbeat: int}|null
	 */
	private static function signal( int $location ): ?array {
		$url = Signal::url( $location );
		return null === $url ? null : array(
			'url'       => $url,
			'heartbeat' => self::SIGNAL_HEARTBEAT,
		);
	}

	/**
	 * A service's waits as the issuer shows them: general, each priority
	 * level by id (#503), and `priority`, the last level's, which a ticket
	 * that names no level joins.
	 *
	 * @param array<string, mixed> $service The service, as the estimate reads it.
	 * @phpstan-param array{id: int, location_id: int, queue_id: int} $service
	 * @param string[]             $tiers   The level ids, in calling order.
	 * @phpstan-param list<string> $tiers
	 * @param bool                 $ahead   Whether the issuer shows how many are ahead.
	 * @param int                  $now     The moment, Unix UTC seconds.
	 * @return array{general: array{ahead: int|null, minutes: int|null}, priority: array{ahead: int|null, minutes: int|null}, tiers: array<string, array{ahead: int|null, minutes: int|null}>}
	 */
	private static function waits( array $service, array $tiers, bool $ahead, int $now ): array {
		$levels = array();
		foreach ( $tiers as $tier ) {
			$levels[ $tier ] = Display::filter( Estimate::wait( $service, TicketService::TYPE_PRIORITY, $now, null, $tier ), $ahead, true );
		}
		$last = end( $levels );
		return array(
			TicketService::TYPE_GENERAL  => Display::filter( Estimate::wait( $service, TicketService::TYPE_GENERAL, $now ), $ahead, true ),
			TicketService::TYPE_PRIORITY => false === $last ? Display::filter( Estimate::wait( $service, TicketService::TYPE_PRIORITY, $now ), $ahead, true ) : $last,
			'tiers'                      => $levels,
		);
	}

	/**
	 * Issue a ticket from the issuer.
	 *
	 * @param array<string, mixed>       $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param int                        $service Service id.
	 * @param string                     $type    `general` or `priority`.
	 * @param string                     $name    The full name typed.
	 * @param int                        $now     The moment, Unix UTC seconds.
	 * @param array<string, string|bool> $access What else was typed, where the issuer records access (#377).
	 * @phpstan-param AccessInput|array{} $access
	 * @param string                     $tier    A priority ticket's level (#503), '' for the last.
	 * @return array{code: string, sector: string, place: string, type: string, service: string, color: string, ink: string, ahead: int|null, minutes: int|null, follow: string, level: string, level_color: string}|WP_Error
	 */
	public static function issue( array $device, int $service, string $type, string $name, int $now, array $access = array(), string $tier = '' ): array|WP_Error {
		$refused = Purpose::refusesQueue( $device ) ?? PriorityTiers::refuses( $tier );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! Mode::tickets( Mode::of( $device ) ) ) {
			return Mode::refused();
		}
		if ( ! self::withinRate( $device['id'], $now ) ) {
			return new WP_Error( 'waitcast_rate_limited', __( 'Wait a moment before issuing another ticket.', 'waitcast' ), array( 'status' => 429 ) );
		}
		$row = Services::find( $service );
		if ( null === $row || (int) $row['location_id'] !== $device['location_id'] ) {
			return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! self::fullName( $name ) ) {
			return new WP_Error( 'waitcast_name_invalid', __( 'Type your full name, with at least a first and a last name.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$capture = self::prepareAccess( $device, $name, $access );
		if ( $capture instanceof WP_Error ) {
			return $capture;
		}

		return self::answerWithAccess(
			TicketService::issue(
				$service,
				$type,
				$name,
				TicketService::SOURCE_ISSUER,
				array(
					'source_ref' => 'device:' . $device['id'],
					'device_id'  => $device['id'],
					'tier'       => $tier,
				),
				$now
			),
			$capture,
			$row,
			$device,
			$now
		);
	}

	/**
	 * Record an entry at an issuer, with no ticket (#377): the visitor
	 * declares being 18 or over by filling in the name. Counted against the
	 * same rate as a ticket.
	 *
	 * @param array<string, mixed>       $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param array<string, string|bool> $access What was typed.
	 * @phpstan-param AccessInput $access
	 * @param int                        $now    The moment, Unix UTC seconds.
	 * @return array{recorded: true}|WP_Error
	 */
	public static function recordAccess( array $device, array $access, int $now ): array|WP_Error {
		if ( ! Capture::records( $device ) ) {
			return new WP_Error( 'waitcast_access_unavailable', __( 'This issuer does not record access.', 'waitcast' ), array( 'status' => 403 ) );
		}
		if ( ! self::withinRate( $device['id'], $now ) ) {
			return new WP_Error( 'waitcast_rate_limited', __( 'Wait a moment before trying again.', 'waitcast' ), array( 'status' => 429 ) );
		}
		$stored = Capture::record( $device, $access, 0, $now );
		return $stored instanceof WP_Error ? $stored : array( 'recorded' => true );
	}

	/**
	 * Check an issuer's capture before its ticket is issued, so a refused
	 * field issues nothing; null where the issuer does not record access.
	 *
	 * @param array<string, mixed>       $device The issuer's row.
	 * @param string                     $name   The ticket's name, which is the visitor's.
	 * @param array<string, string|bool> $access What else was typed.
	 * @return array<string, string|bool>|WP_Error|null
	 */
	private static function prepareAccess( array $device, string $name, array $access ): array|WP_Error|null {
		if ( ! Capture::records( $device ) ) {
			return null;
		}
		return Capture::prepare( $device, array( 'name' => $name ) + Capture::input( $access ), false );
	}

	/**
	 * {@see answer()}, after recording the entry of a ticket just issued.
	 *
	 * @param array<string, mixed>|WP_Error   $issued  What TicketService::issue() answered.
	 * @phpstan-param array{ticket: Ticket, token: string}|WP_Error $issued
	 * @param array<string, string|bool>|null $capture What {@see prepareAccess()} returned.
	 * @param array<string, mixed>            $row     The service's row.
	 * @param array<string, mixed>            $device  The issuer's row.
	 * @param int                             $now     The moment, Unix UTC seconds.
	 * @return array{code: string, sector: string, place: string, type: string, service: string, color: string, ink: string, ahead: int|null, minutes: int|null, follow: string, level: string, level_color: string}|WP_Error
	 */
	private static function answerWithAccess( array|WP_Error $issued, ?array $capture, array $row, array $device, int $now ): array|WP_Error {
		if ( null !== $capture && ! $issued instanceof WP_Error ) {
			// @phpstan-ignore argument.type (prepareAccess() returns Capture's Prepared shape.)
			$stored = Capture::store( $device, $capture, 0, $now, $issued['ticket']['id'] );
			if ( $stored instanceof WP_Error ) {
				return $stored;
			}
		}
		return self::answer( $issued, $row, $device, $now );
	}

	/**
	 * Read a booking's code at the issuer (#56): who it is for, shortened as
	 * the console shows a name, and the services the person may take, with
	 * the one linked to the booking's calendar when exactly one is. With none
	 * or several linked, the person chooses; the booking is never refused for
	 * that.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param string               $scanned The text read from the code.
	 * @param int                  $now     The moment, Unix UTC seconds.
	 * @return array{name: string, service: int|null, services: list<array{id: int, name: string}>}|WP_Error
	 */
	public static function booking( array $device, string $scanned, int $now ): array|WP_Error {
		$booking = self::readBooking( $device, $scanned, $now );
		if ( $booking instanceof WP_Error ) {
			return $booking;
		}
		$link     = $booking['source'] . ':' . $booking['calendar'];
		$services = array();
		$linked   = array();
		foreach ( Services::where(
			array(
				'location_id' => $device['location_id'],
				'active'      => true,
			),
			'position'
		) as $row ) {
			$services[] = array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			);
			if ( $link === $row['booking_calendar'] ) {
				$linked[] = (int) $row['id'];
			}
		}
		return array(
			'name'     => Names::abbreviate( $booking['name'] ),
			'service'  => 1 === count( $linked ) ? $linked[0] : null,
			'services' => $services,
		);
	}

	/**
	 * Issue the ticket of a booking. The code is read again rather than
	 * trusting what the issuer kept, so the name and the reference are the
	 * source's, never the device's.
	 *
	 * @param array<string, mixed>       $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param string                     $scanned The text read from the code.
	 * @param int                        $service The service chosen or linked.
	 * @param string                     $type    `general` or `priority`.
	 * @param int                        $now     The moment, Unix UTC seconds.
	 * @param array<string, string|bool> $access What else was typed, where the issuer records access (#377).
	 * @return array{code: string, sector: string, place: string, type: string, service: string, color: string, ink: string, ahead: int|null, minutes: int|null, follow: string, level: string, level_color: string}|WP_Error
	 */
	public static function issueBooking( array $device, string $scanned, int $service, string $type, int $now, array $access = array() ): array|WP_Error {
		$booking = self::readBooking( $device, $scanned, $now );
		if ( $booking instanceof WP_Error ) {
			return $booking;
		}
		$row = Services::find( $service );
		if ( null === $row || (int) $row['location_id'] !== $device['location_id'] ) {
			return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$capture = self::prepareAccess( $device, $booking['name'], $access );
		if ( $capture instanceof WP_Error ) {
			return $capture;
		}
		return self::answerWithAccess(
			TicketService::issue(
				$service,
				$type,
				$booking['name'],
				TicketService::SOURCE_BOOKING,
				array(
					'source_ref' => $booking['source'] . ':' . $booking['ref'],
					'user_id'    => $booking['user'],
					'device_id'  => $device['id'],
				),
				$now
			),
			$capture,
			$row,
			$device,
			$now
		);
	}

	/**
	 * A scanned booking that can give a ticket now: counted against the
	 * issuer's rate, claimed by a source, for today and not yet used.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param string               $scanned The text read from the code.
	 * @param int                  $now     The moment, Unix UTC seconds.
	 * @return ScannedBooking|WP_Error
	 */
	private static function readBooking( array $device, string $scanned, int $now ): array|WP_Error {
		$refused = Purpose::refusesQueue( $device );
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! Mode::tickets( Mode::of( $device ) ) || ! Display::of( $device )[ Display::BOOKING_CARD ] ) {
			return Mode::refused();
		}
		if ( ! self::withinRate( $device['id'], $now ) ) {
			return new WP_Error( 'waitcast_rate_limited', __( 'Wait a moment before issuing another ticket.', 'waitcast' ), array( 'status' => 429 ) );
		}
		$booking = Sources::resolve( $scanned, $now );
		if ( $booking instanceof WP_Error ) {
			return $booking;
		}
		// The booking counts for the location's working day (#348), the day
		// its ticket joins.
		$today = LocationDay::day( (int) $device['location_id'], $now );
		if ( $booking['day'] !== $today ) {
			return new WP_Error( 'waitcast_booking_day', __( 'This booking is for another day.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( Tickets::bookedToday( $booking['source'] . ':' . $booking['ref'], $today ) ) {
			return new WP_Error( 'waitcast_booking_used', __( 'This booking already has a ticket today.', 'waitcast' ), array( 'status' => 400 ) );
		}
		return $booking;
	}

	/**
	 * What the issuer shows of a ticket just issued, or the refusal with its
	 * HTTP status.
	 *
	 * @param array<string, mixed>|WP_Error $issued What TicketService::issue() answered.
	 * @phpstan-param array{ticket: Ticket, token: string}|WP_Error $issued
	 * @param array<string, mixed>          $row    The service's row.
	 * @param array<string, mixed>          $device The issuer's row, whose switches decide what is shown (#332).
	 * @param int                           $now    The moment, Unix UTC seconds.
	 * @return array{code: string, sector: string, place: string, type: string, service: string, color: string, ink: string, ahead: int|null, minutes: int|null, follow: string, level: string, level_color: string}|WP_Error
	 */
	private static function answer( array|WP_Error $issued, array $row, array $device, int $now ): array|WP_Error {
		if ( $issued instanceof WP_Error ) {
			$issued->add_data( array( 'status' => 'waitcast_db' === $issued->get_error_code() ? 500 : 400 ) );
			return $issued;
		}
		$ticket = $issued['ticket'];
		$shown  = self::display( $device );
		$wait   = Display::filter( Estimate::wait( self::service( $row ), $ticket['type'], $now, $ticket['id'] ), $shown['ahead'], $shown['estimate'] );
		// The ticket wears its service's card colour (#428), as its call
		// will on the panels, with the text colour that reads on it; '' for
		// both keeps the issuer's accent.
		$color = (string) ( $row['card_color'] ?? '' );
		// A priority ticket names its level (#503), in the level's colour on
		// the badge; the card stays the service's.
		$level = TicketService::TYPE_PRIORITY === $ticket['type'] ? PriorityTiers::resolve( (string) ( $ticket['tier'] ?? '' ) ) : null;
		// Where several queues serve, the ticket says its sector and where
		// it is, and its code as the panel calls it (#591).
		$several = Sectors::several( $ticket['location_id'] );
		$sector  = $several ? Sectors::of( $ticket['queue_id'] ) : array(
			'name'  => '',
			'place' => '',
		);
		return array(
			'code'        => Codes::shown( $ticket, $several ),
			'sector'      => $sector['name'],
			'place'       => $sector['place'],
			'type'        => $ticket['type'],
			'service'     => (string) $row['name'],
			'color'       => $color,
			'ink'         => '' === $color ? '' : Config::ink( $color ),
			'ahead'       => $wait['ahead'],
			'minutes'     => $wait['minutes'],
			'follow'      => FollowPage::url( $issued['token'] ),
			'level'       => null === $level ? '' : $level['name'],
			'level_color' => null === $level ? '' : $level['color'],
		);
	}

	/**
	 * What an issuer shows of the wait on its own screen (#332).
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @return array{ahead: bool, estimate: bool}
	 */
	private static function display( array $device ): array {
		$switches = Display::of( $device );
		return array(
			'ahead'    => $switches[ Display::ISSUER_AHEAD ],
			'estimate' => $switches[ Display::ISSUER_ESTIMATE ],
		);
	}

	/**
	 * What the issuer asks for when it records access, or null.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @return array{fields: array<string, string>, notice: string}|null
	 */
	private static function access( array $device ): ?array {
		return Capture::records( $device ) ? CaptureSettings::forScreen( $device ) : null;
	}

	/**
	 * Whether a name is a full name, once cleaned as a ticket keeps it.
	 *
	 * @param string $name The name as typed.
	 */
	public static function fullName( string $name ): bool {
		return 1 === preg_match( self::NAME_PATTERN, TicketService::cleanName( $name ) );
	}

	/**
	 * Count one attempt for a device, and whether it is within the minute's
	 * limit. Every attempt counts, a refused one too, so a device cannot probe
	 * names faster than it could issue.
	 *
	 * @param int $device Device id.
	 * @param int $now    The moment, Unix UTC seconds.
	 */
	private static function withinRate( int $device, int $now ): bool {
		$key    = self::RATE_PREFIX . $device;
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= MINUTE_IN_SECONDS ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $key, $window, MINUTE_IN_SECONDS );
		return $window['count'] <= Settings::issueRate();
	}

	/**
	 * The columns of a service row the estimate reads.
	 *
	 * @param array<string, mixed> $row The service row.
	 * @return array{id: int, location_id: int, queue_id: int}
	 */
	private static function service( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'location_id' => (int) $row['location_id'],
			'queue_id'    => (int) $row['queue_id'],
		);
	}
}
