<?php
/**
 * What a person following a ticket is told.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Follow;

use DateTimeImmutable;
use WaitCast\Issuer\Display;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\TicketAlerts;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Sectors;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Color;

/**
 * The answer `GET waitcast/v1/follow` gives the holder of a ticket's token
 * (#38): the ticket's code, service and state, the people ahead and the
 * estimate while it waits, the desk once called, and the ticket being called
 * in each queue of the location, which the panel shows to anyone anyway.
 * Never a name, and never anything about another ticket but its code and
 * desk. Once the service is finished, `survey` says whether to ask for a
 * score ({@see Survey}). `returned` says a waiting ticket went back to the
 * queue after it was marked absent (#346). `carried` says the ticket was
 * carried from the day it was issued on to a later one (#349); `day` is that
 * later day, as the site writes a date, while it has not begun, with the
 * people ahead then and no estimate. `reclassified` says a waiting ticket
 * was given another kind at a desk (#514): `general`, or the name of its
 * priority level; '' otherwise. `color` and `ink` are the service's card
 * colour and the text colour that reads on it, '' for both when the service
 * has none (#518), as the issuer paints the ticket; `level`, `level_color`
 * and `level_mark` name a priority ticket's level as the console marks it.
 *
 * Where more than one queue of the location serves (#591), `sector` and
 * `place` name the ticket's queue and where it is, the code shows its
 * sector as the panel calls it, and `from` names the queue a forwarded
 * ticket left; '' for each elsewhere. While a carried ticket waits for its
 * day, `reason` says why it moved (`closed`, or `forwarded` when it was
 * forwarded after its new queue's day was over), `tomorrow` whether that
 * day is the next one, `opens` the time its queue opens then, `resume`
 * that moment, and `resume_in` the seconds left until it, from which the
 * page asks again on its own clock (#707), since a phone's clock may be off
 * the site's; '', false and 0 otherwise.
 *
 * The token is the credential: 256 random bits, stored only as its SHA-256,
 * valid on the ticket's day alone. A token that matches nothing and one of
 * another day look the same to the caller.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Calling array{queue: string, code: string, counter: string}
 * @phpstan-type FollowView array{code: string, service: string, type: string, status: string, ahead: int|null, minutes: int|null, counter: string, key: string, location: string, calling: list<Calling>, survey: string, display: array{ahead: bool, estimate: bool}, returned: bool, carried: bool, day: string, reclassified: string, color: string, ink: string, level: string, level_color: string, level_mark: string, sector: string, place: string, from: string, reason: string, tomorrow: bool, opens: string, resume: int, resume_in: int}
 * @phpstan-type Where array{sector: string, place: string, from: string}
 */
final class View {

	/**
	 * The shape of a token: the URL-safe base64 of 32 bytes, unpadded.
	 */
	public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

	/**
	 * What the page shows for each ticket status: waiting, called (being
	 * served), done, or closed (absent or unattended, which the page tells
	 * apart from done because the person may need to issue again).
	 */
	public const STATE_WAITING = 'waiting';
	public const STATE_CALLED  = 'called';
	public const STATE_DONE    = 'done';
	public const STATE_CLOSED  = 'closed';

	/**
	 * The ticket a token names today, or null.
	 *
	 * @param string $token The token as sent.
	 * @param int    $now   The moment, Unix UTC seconds.
	 * @return Ticket|null
	 */
	public static function ticket( string $token, int $now ): ?array {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			return null;
		}
		// The ticket answers only while its day is its location's working
		// day (#348), or, carried to a later day (#349), from the day it was
		// issued on until it is served.
		$ticket = Tickets::findByTokenHash( hash( 'sha256', $token ) );
		if ( null === $ticket ) {
			return null;
		}
		// A close past its Undo window moves the ticket before it is read.
		DayClose::settleDue( $now, $ticket['location_id'] );
		$ticket = Tickets::find( $ticket['id'] );
		if ( null === $ticket ) {
			return null;
		}
		$day = LocationDay::day( $ticket['location_id'], $now );
		if ( $day === $ticket['day'] || self::before( $ticket, $day ) ) {
			return $ticket;
		}
		return null;
	}

	/**
	 * Whether a carried ticket waits for a later day than its location's
	 * current one (#349).
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param string               $day    The location's working day.
	 * @phpstan-param Ticket $ticket
	 */
	private static function before( array $ticket, string $day ): bool {
		return null !== $ticket['carried_from'] && $ticket['carried_from'] <= $day && $day < $ticket['day'];
	}

	/**
	 * The answer for a ticket.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int                  $now    The moment, Unix UTC seconds.
	 * @phpstan-param Ticket $ticket
	 * @return FollowView
	 */
	public static function of( array $ticket, int $now ): array {
		$service = Services::find( $ticket['service_id'] );
		$state   = self::state( $ticket['status'] );
		$wait    = array(
			'ahead'   => null,
			'minutes' => null,
		);
		$early   = self::before( $ticket, LocationDay::day( $ticket['location_id'], $now ) );
		if ( self::STATE_WAITING === $state && $early ) {
			// Waiting for its day: who is ahead then, and no estimate yet.
			$wait['ahead'] = Estimate::ahead(
				array(
					'id'          => $ticket['service_id'],
					'location_id' => $ticket['location_id'],
					'queue_id'    => $ticket['queue_id'],
				),
				$ticket['day'],
				$ticket['type'],
				$ticket['id']
			);
		} elseif ( self::STATE_WAITING === $state ) {
			$wait = Estimate::wait(
				array(
					'id'          => $ticket['service_id'],
					'location_id' => $ticket['location_id'],
					'queue_id'    => $ticket['queue_id'],
				),
				$ticket['type'],
				$now,
				$ticket['id']
			);
		}
		// What the issuing device lets the follow page show (#332); a
		// figure turned off is never sent.
		$shown = Display::forTicket( $ticket['device_id'] );
		$wait  = Display::filter( $wait, $shown[ Display::FOLLOW_AHEAD ], $shown[ Display::FOLLOW_ESTIMATE ] );
		$desk  = self::STATE_CALLED === $state && null !== $ticket['desk_id'] ? Desks::find( $ticket['desk_id'] ) : null;
		$color = self::color( $service );
		$level = TicketService::TYPE_PRIORITY === $ticket['type'] ? PriorityTiers::resolve( $ticket['tier'] ) : null;
		$where = self::where( $ticket, self::STATE_WAITING === $state );
		$at    = $early ? self::resume( $ticket ) : 0;
		return array(
			// The sector shows where several queues serve (#591), and on a
			// ticket forwarded from another (#569).
			'code'         => Codes::shown( $ticket, '' !== $where['sector'] ),
			'service'      => null === $service ? '' : (string) $service['name'],
			'type'         => $ticket['type'],
			'status'       => $state,
			'ahead'        => $wait['ahead'],
			'minutes'      => $wait['minutes'],
			'counter'      => null === $desk ? '' : (string) $desk['label'],
			// Changes on every call and call again, so the page alerts once per call.
			'key'          => self::STATE_CALLED === $state ? $ticket['id'] . '-' . max( (int) $ticket['called_at'], (int) $ticket['recalled_at'] ) : '',
			'location'     => (string) ( Locations::find( $ticket['location_id'] )['name'] ?? '' ),
			'calling'      => self::calling( $ticket['location_id'], $ticket['day'], '' !== $where['sector'] ),
			'survey'       => Survey::state( $ticket ),
			// So the page tells a figure turned off from one not known yet.
			'display'      => array(
				'ahead'    => $shown[ Display::FOLLOW_AHEAD ],
				'estimate' => $shown[ Display::FOLLOW_ESTIMATE ],
			),
			'returned'     => self::STATE_WAITING === $state && null !== $ticket['returned_at'],
			'carried'      => null !== $ticket['carried_from'],
			'day'          => $early ? self::date( $ticket['day'] ) : '',
			'reclassified' => self::STATE_WAITING === $state && $ticket['reclassified']
				? ( TicketService::TYPE_PRIORITY === $ticket['type'] ? PriorityTiers::resolve( $ticket['tier'] )['name'] : TicketService::TYPE_GENERAL )
				: '',
			'color'        => $color,
			'ink'          => '' === $color ? '' : Color::ink( $color ),
			'level'        => null === $level ? '' : $level['name'],
			'level_color'  => null === $level ? '' : $level['color'],
			'level_mark'   => null === $level ? '' : PriorityTiers::mark( $level ),
			'sector'       => $where['sector'],
			'place'        => $where['place'],
			'from'         => $where['from'],
			// Carried and forwarded while it waits for its day: forwarded
			// after the new queue's day was over (#577).
			'reason'       => $early ? ( $ticket['forwarded'] ? 'forwarded' : 'closed' ) : '',
			'tomorrow'     => $early && LocationDay::shift( LocationDay::day( $ticket['location_id'], $now ), 1 ) === $ticket['day'],
			'opens'        => 0 === $at ? '' : (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $at ),
			'resume'       => $at,
			'resume_in'    => 0 === $at ? 0 : max( 0, $at - $now ),
			// The push alert (#746): whether it is on, and at how many ahead.
			'alert'        => self::STATE_WAITING === $state && TicketAlerts::on( $ticket['id'] ),
			'alert_ahead'  => TicketAlerts::ahead( $ticket['location_id'] ),
		);
	}

	/**
	 * The ticket's sector, where it is and the sector it was forwarded from,
	 * where more than one queue of its location serves; '' for each
	 * elsewhere (#591). `from` only while it waits, and only when it left
	 * another queue.
	 *
	 * @param array<string, mixed> $ticket  The ticket.
	 * @param bool                 $waiting Whether it waits.
	 * @phpstan-param Ticket $ticket
	 * @return Where
	 */
	private static function where( array $ticket, bool $waiting ): array {
		if ( ! Sectors::several( $ticket['location_id'] ) ) {
			return array(
				'sector' => '',
				'place'  => '',
				'from'   => '',
			);
		}
		$queue = Sectors::of( $ticket['queue_id'] );
		$left  = $waiting && null !== $ticket['forwarded_from'] ? Services::find( $ticket['forwarded_from'] ) : null;
		$from  = null === $left || (int) $left['queue_id'] === $ticket['queue_id'] ? '' : Sectors::of( (int) $left['queue_id'] )['name'];
		return array(
			'sector' => $queue['name'],
			'place'  => $queue['place'],
			'from'   => $from,
		);
	}

	/**
	 * When a carried ticket's day begins for it: its queue's opening that
	 * day, or the start of the location's day when it keeps no hours.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 */
	private static function resume( array $ticket ): int {
		return OpeningHours::opensAt( $ticket['location_id'], $ticket['day'], $ticket['queue_id'] ) ?? LocationDay::start( $ticket['location_id'], $ticket['day'] );
	}

	/**
	 * A service's card colour, '' when it has none or one that is not
	 * `#rrggbb`.
	 *
	 * @param array<string, mixed>|null $service The service's row.
	 */
	private static function color( ?array $service ): string {
		return Color::hex( $service['card_color'] ?? null ) ?? '';
	}

	/**
	 * A working day as the site writes a date.
	 *
	 * @param string $day `Y-m-d`.
	 */
	private static function date( string $day ): string {
		return (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), ( new DateTimeImmutable( $day . ' 12:00:00', wp_timezone() ) )->getTimestamp() );
	}

	/**
	 * The tag of the answer: it changes when any ticket of the location
	 * changes today, as the panel's does, with the location's name, and with
	 * the survey's state, which a manager turning it on or an answer moves,
	 * and with what the issuing device lets the page show (#332), and with the
	 * service's colour (#518), with the sector and where it is (#591), and
	 * with whether a carried ticket still waits for its day.
	 *
	 * A desk opening or closing moves the estimate without touching a ticket;
	 * the next call or issue refreshes it, as it does on the issuer.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int|null             $now    The moment, Unix UTC seconds.
	 * @phpstan-param Ticket $ticket
	 */
	public static function etag( array $ticket, ?int $now = null ): string {
		$now   = $now ?? time();
		$early = self::before( $ticket, LocationDay::day( $ticket['location_id'], $now ) );
		$parts = array(
			$ticket['id'],
			$ticket['day'],
			Tickets::boardVersion( $ticket['location_id'], $ticket['day'] ),
			(string) ( Locations::find( $ticket['location_id'] )['name'] ?? '' ),
			Survey::state( $ticket ),
			(string) wp_json_encode( Display::forTicket( $ticket['device_id'] ) ),
			self::color( Services::find( $ticket['service_id'] ) ),
			// The sector, its place and the one left (#591), and whether a
			// carried ticket still waits for its day, with when it resumes.
			(string) wp_json_encode( self::where( $ticket, TicketService::STATUS_ISSUED === $ticket['status'] ) ),
			$early ? self::resume( $ticket ) : 0,
			// The push alert, turned on or off from another tab (#746).
			TicketAlerts::on( $ticket['id'] ) ? 1 : 0,
			TicketAlerts::ahead( $ticket['location_id'] ),
		);
		return '"' . md5( implode( '|', $parts ) ) . '"';
	}

	/**
	 * The page's state for a ticket status.
	 *
	 * @param string $status The ticket's status.
	 */
	public static function state( string $status ): string {
		return match ( $status ) {
			TicketService::STATUS_ISSUED   => self::STATE_WAITING,
			TicketService::STATUS_CALLED   => self::STATE_CALLED,
			TicketService::STATUS_FINISHED => self::STATE_DONE,
			default                        => self::STATE_CLOSED,
		};
	}

	/**
	 * The latest call of each queue of a location today.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @param bool   $sectors  Whether the codes show their sector (#591).
	 * @return list<Calling>
	 */
	private static function calling( int $location, string $day, bool $sectors ): array {
		$calls = array();
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $queue ) {
			$last = Tickets::latestCalls( array( (int) $queue['id'] ), $day, 1 )[0] ?? null;
			if ( null === $last ) {
				continue;
			}
			$desk    = null === $last['desk_id'] ? null : Desks::find( $last['desk_id'] );
			$calls[] = array(
				'queue'   => (string) $queue['name'],
				'code'    => Codes::shown( $last, $sectors ),
				'counter' => null === $desk ? '' : (string) $desk['label'],
			);
		}
		return $calls;
	}
}
