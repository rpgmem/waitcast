<?php
/**
 * What a panel shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Tickets;

/**
 * A panel's whole answer (#26): its configuration, the call, the previous
 * one, the next ones and how many more wait, among the queues it shows.
 *
 * The call is the ticket called or called again last; `key` changes with
 * every call, so the panel knows to announce it again. A name shows only
 * where the panel's configuration allows it, and abbreviated. A content-only
 * panel carries no tickets at all. The next tickets are the order of
 * arrival, forwarded ones first, as the console lists them: the order of
 * call also weighs priority and which desk asks. `waiting` counts every
 * ticket still waiting, general and priority apart, and a call names its
 * kind, as the panel prints them (#81). `message` is the announcement the
 * panel shows now (#88), with the seconds it has left, on every layout;
 * `emergency` is the location's emergency notice (#215), in the same shape,
 * which the panel shows over the whole screen.
 * While no desk serves a ticket of its queues there is no call: the last
 * one is the previous, and the panel asks people to wait or to take a
 * ticket (#144). `issuing` says whether the location issues tickets now,
 * by the issuer's own rule, and `opens` when it next does, as the panel
 * prints it, so an empty queue reads "Service closed" outside the hours
 * instead of asking for a ticket the issuer refuses (#184); `phase` tells
 * the content player whether it is before, during or after them (#189),
 * and `waiting` is counted for a content-only panel too, for its rules.
 * `figures` are
 * the location's tickets served today and their mean wait in minutes,
 * which a figures item draws (#186); never a name.
 *
 * @phpstan-import-type Values from Config
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-import-type MessageView from Messages
 * @phpstan-import-type NoticeView from Emergency
 * @phpstan-import-type View from Weather as WeatherView
 * @phpstan-type CallView array{key: string, code: string, counter: string, kind: string, service: string, name: string|null}
 * @phpstan-type View array{day: string, location: string, config: array<string, mixed>, current: CallView|null, previous: CallView|null, next: list<array{code: string, service: string}>, more: int, waiting: array{total: int, general: int, priority: int}, message: MessageView|null, emergency: NoticeView|null, weather: WeatherView|null, issuing: bool, opens: string, phase: string, figures: array{served: int, wait: int|null}}
 */
final class Board {

	/**
	 * The panel's answer.
	 *
	 * @param array<string, mixed> $device The panel.
	 * @param string               $day    The day, `Y-m-d`.
	 * @return View
	 */
	public static function view( array $device, string $day ): array {
		$config          = Config::of( $device );
		$location        = Locations::find( (int) $device['location_id'] );
		$view            = array(
			'day'       => $day,
			'location'  => null === $location ? '' : (string) $location['name'],
			'config'    => array_merge(
				$config,
				array(
					'accent_ink'     => Config::ink( $config['accent'] ),
					'background_ink' => Config::ink( $config['background'] ),
					'show_name'      => Config::showsName( $config ),
				)
			),
			'current'   => null,
			'previous'  => null,
			'next'      => array(),
			'more'      => 0,
			'waiting'   => array(
				'total'    => 0,
				'general'  => 0,
				'priority' => 0,
			),
			'message'   => Messages::current( (int) $device['id'], time() ),
			'emergency' => Emergency::current( (int) $device['location_id'], time() ),
			'weather'   => Weather::forLocation( (int) $device['location_id'], time() ),
		);
		$hours           = self::hours( (int) $device['location_id'], time() );
		$view['issuing'] = $hours['issuing'];
		$view['opens']   = $hours['opens'];
		$view['phase']   = $hours['phase'];
		$view['figures'] = self::figures( (int) $device['location_id'], $day );
		$queues          = self::queues( $config, (int) $device['location_id'] );
		$waiting         = Tickets::waitingFor( $queues, $day, array() );
		$view['waiting'] = array(
			'total'    => $waiting['total'],
			'general'  => $waiting['total'] - $waiting['priority'],
			'priority' => $waiting['priority'],
		);
		if ( Config::LAYOUT_CONTENT_ONLY === $config['layout'] ) {
			// No tickets on screen, but the count still decides what plays (#189).
			return $view;
		}

		$names = Config::showsName( $config );
		$calls = Tickets::latestCalls( $queues, $day, 2 );
		if ( isset( $calls[0] ) && 0 === Tickets::serving( $queues, $day ) ) {
			// Nobody is being served: the last call is over, so it moves to
			// Previous and the call's place says what to do (#144).
			array_unshift( $calls, null );
		}
		if ( isset( $calls[0] ) ) {
			$view['current'] = self::call( $calls[0], $names );
		}
		if ( isset( $calls[1] ) ) {
			$view['previous'] = self::call( $calls[1], $names );
		}
		if ( $config['next_count'] > 0 ) {
			foreach ( Tickets::waitingList( $queues, $day, array(), $config['next_count'] ) as $ticket ) {
				$view['next'][] = array(
					'code'    => $ticket['code'],
					'service' => self::service( $ticket['service_id'] ),
				);
			}
		}
		$view['more'] = max( 0, $waiting['total'] - count( $view['next'] ) );
		return $view;
	}

	/**
	 * A location's figures of a day so far: the tickets served and their
	 * mean wait, issue to call, in whole minutes (at least 1), which is null
	 * until `Estimate::MIN_SAMPLE` tickets were called, so a single early
	 * call is never shown as the day's wait.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array{served: int, wait: int|null}
	 */
	public static function figures( int $location, string $day ): array {
		$day_figures = Tickets::dayFigures( $location, $day );
		$wait        = null;
		if ( $day_figures['wait_count'] >= Estimate::MIN_SAMPLE ) {
			$wait = max( 1, (int) round( $day_figures['wait_seconds'] / $day_figures['wait_count'] / MINUTE_IN_SECONDS ) );
		}
		return array(
			'served' => $day_figures['finished'],
			'wait'   => $wait,
		);
	}

	/**
	 * Whether a location issues tickets at a moment, its phase
	 * ({@see OpeningHours::phase()}) and, when it does not issue, its next
	 * opening as a panel prints it: a time today, "tomorrow at" a
	 * time, or a weekday and a time; empty when none is known.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return array{issuing: bool, opens: string, phase: string}
	 */
	public static function hours( int $location, int $now ): array {
		if ( OpeningHours::issuing( $location, $now ) ) {
			return array(
				'issuing' => true,
				'opens'   => '',
				'phase'   => OpeningHours::PHASE_OPEN,
			);
		}
		$next = OpeningHours::nextOpening( $location, $now );
		return array(
			'issuing' => false,
			'opens'   => null === $next ? '' : self::opening( $next, $now ),
			'phase'   => OpeningHours::phase( $location, $now, $next ),
		);
	}

	/**
	 * A next opening in words, in the site's timezone.
	 *
	 * @param int $at  The opening, Unix UTC seconds.
	 * @param int $now The moment, Unix UTC seconds.
	 */
	private static function opening( int $at, int $now ): string {
		$time = (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $at );
		$day  = (string) wp_date( 'Y-m-d', $at );
		if ( wp_date( 'Y-m-d', $now ) === $day ) {
			/* translators: %s: the time a location opens again today. */
			return sprintf( __( 'at %s', 'waitcast' ), $time );
		}
		if ( wp_date( 'Y-m-d', $now + DAY_IN_SECONDS ) === $day ) {
			/* translators: %s: the time a location opens again tomorrow. */
			return sprintf( __( 'tomorrow at %s', 'waitcast' ), $time );
		}
		/* translators: 1: a weekday's name, 2: the time a location opens again that day. */
		return sprintf( __( '%1$s at %2$s', 'waitcast' ), (string) wp_date( 'l', $at ), $time );
	}

	/**
	 * The queues a panel shows: those it chose that still belong to its
	 * location, or every queue of the location.
	 *
	 * @param array<string, mixed> $config   The configuration.
	 * @param int                  $location Location id.
	 * @phpstan-param Values $config
	 * @return list<int>
	 */
	public static function queues( array $config, int $location ): array {
		$all = array();
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $queue ) {
			$all[] = (int) $queue['id'];
		}
		$chosen = array_values( array_intersect( $config['queues'], $all ) );
		return array() === $chosen ? $all : $chosen;
	}

	/**
	 * A call as the panel shows it.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param bool                 $names  Whether the name may show.
	 * @phpstan-param Ticket $ticket
	 * @return CallView
	 */
	private static function call( array $ticket, bool $names ): array {
		$desk = null === $ticket['desk_id'] ? null : Desks::find( $ticket['desk_id'] );
		$name = null;
		if ( $names && '' !== $ticket['name_encrypted'] ) {
			$plain = Encryption::decrypt( $ticket['name_encrypted'] );
			$name  = null === $plain ? null : Names::abbreviate( $plain );
		}
		return array(
			'key'     => $ticket['id'] . '-' . max( (int) $ticket['called_at'], (int) $ticket['recalled_at'] ),
			'code'    => $ticket['code'],
			'counter' => null === $desk ? '' : (string) $desk['label'],
			'kind'    => self::kind( $ticket['type'] ),
			'service' => self::service( $ticket['service_id'] ),
			'name'    => $name,
		);
	}

	/**
	 * A ticket's kind as a panel prints it.
	 *
	 * @param string $type `general` or `priority`.
	 */
	private static function kind( string $type ): string {
		return TicketService::TYPE_PRIORITY === $type
			? _x( 'Priority', "a ticket's kind on a panel", 'waitcast' )
			: _x( 'General', "a ticket's kind on a panel", 'waitcast' );
	}

	/**
	 * A service's name, or empty.
	 *
	 * @param int $id Service id.
	 */
	private static function service( int $id ): string {
		$service = Services::find( $id );
		return null === $service ? '' : (string) $service['name'];
	}
}
