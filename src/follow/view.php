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
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;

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
 * The token is the credential: 256 random bits, stored only as its SHA-256,
 * valid on the ticket's day alone. A token that matches nothing and one of
 * another day look the same to the caller.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Calling array{queue: string, code: string, counter: string}
 * @phpstan-type FollowView array{code: string, service: string, type: string, status: string, ahead: int|null, minutes: int|null, counter: string, key: string, location: string, calling: list<Calling>, survey: string, display: array{ahead: bool, estimate: bool}, returned: bool, carried: bool, day: string, reclassified: string, color: string, ink: string, level: string, level_color: string, level_mark: string}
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
		return array(
			// Its sector shows only once it was forwarded to another (#569).
			'code'         => Codes::shown( $ticket, false ),
			'service'      => null === $service ? '' : (string) $service['name'],
			'type'         => $ticket['type'],
			'status'       => $state,
			'ahead'        => $wait['ahead'],
			'minutes'      => $wait['minutes'],
			'counter'      => null === $desk ? '' : (string) $desk['label'],
			// Changes on every call and call again, so the page alerts once per call.
			'key'          => self::STATE_CALLED === $state ? $ticket['id'] . '-' . max( (int) $ticket['called_at'], (int) $ticket['recalled_at'] ) : '',
			'location'     => (string) ( Locations::find( $ticket['location_id'] )['name'] ?? '' ),
			'calling'      => self::calling( $ticket['location_id'], $ticket['day'] ),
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
			'ink'          => '' === $color ? '' : Config::ink( $color ),
			'level'        => null === $level ? '' : $level['name'],
			'level_color'  => null === $level ? '' : $level['color'],
			'level_mark'   => null === $level ? '' : PriorityTiers::mark( $level ),
		);
	}

	/**
	 * A service's card colour, '' when it has none or one that is not
	 * `#rrggbb`.
	 *
	 * @param array<string, mixed>|null $service The service's row.
	 */
	private static function color( ?array $service ): string {
		$color = strtolower( (string) ( $service['card_color'] ?? '' ) );
		return 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ? $color : '';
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
	 * service's colour (#518).
	 *
	 * A desk opening or closing moves the estimate without touching a ticket;
	 * the next call or issue refreshes it, as it does on the issuer.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 */
	public static function etag( array $ticket ): string {
		$parts = array(
			$ticket['id'],
			$ticket['day'],
			Tickets::boardVersion( $ticket['location_id'], $ticket['day'] ),
			(string) ( Locations::find( $ticket['location_id'] )['name'] ?? '' ),
			Survey::state( $ticket ),
			(string) wp_json_encode( Display::forTicket( $ticket['device_id'] ) ),
			self::color( Services::find( $ticket['service_id'] ) ),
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
	 * @return list<Calling>
	 */
	private static function calling( int $location, string $day ): array {
		$calls = array();
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $queue ) {
			$last = Tickets::latestCalls( array( (int) $queue['id'] ), $day, 1 )[0] ?? null;
			if ( null === $last ) {
				continue;
			}
			$desk    = null === $last['desk_id'] ? null : Desks::find( $last['desk_id'] );
			$calls[] = array(
				'queue'   => (string) $queue['name'],
				'code'    => Codes::shown( $last, false ),
				'counter' => null === $desk ? '' : (string) $desk['label'],
			);
		}
		return $calls;
	}
}
