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
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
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
 * panel shows now (#88), with the seconds it has left, on every layout.
 * While no desk serves a ticket of its queues there is no call: the last
 * one is the previous, and the panel asks people to wait or to take a
 * ticket (#144).
 *
 * @phpstan-import-type Values from Config
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-import-type MessageView from Messages
 * @phpstan-type CallView array{key: string, code: string, counter: string, kind: string, service: string, name: string|null}
 * @phpstan-type View array{day: string, location: string, config: array<string, mixed>, current: CallView|null, previous: CallView|null, next: list<array{code: string, service: string}>, more: int, waiting: array{total: int, general: int, priority: int}, message: MessageView|null}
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
		$config   = Config::of( $device );
		$location = Locations::find( (int) $device['location_id'] );
		$view     = array(
			'day'      => $day,
			'location' => null === $location ? '' : (string) $location['name'],
			'config'   => array_merge(
				$config,
				array(
					'accent_ink'     => Config::ink( $config['accent'] ),
					'background_ink' => Config::ink( $config['background'] ),
					'show_name'      => Config::showsName( $config ),
				)
			),
			'current'  => null,
			'previous' => null,
			'next'     => array(),
			'more'     => 0,
			'waiting'  => array(
				'total'    => 0,
				'general'  => 0,
				'priority' => 0,
			),
			'message'  => Messages::current( (int) $device['id'], time() ),
		);
		if ( Config::LAYOUT_CONTENT_ONLY === $config['layout'] ) {
			return $view;
		}

		$queues = self::queues( $config, (int) $device['location_id'] );
		$names  = Config::showsName( $config );
		$calls  = Tickets::latestCalls( $queues, $day, 2 );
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
		$waiting         = Tickets::waitingFor( $queues, $day, array() );
		$view['more']    = max( 0, $waiting['total'] - count( $view['next'] ) );
		$view['waiting'] = array(
			'total'    => $waiting['total'],
			'general'  => $waiting['total'] - $waiting['priority'],
			'priority' => $waiting['priority'],
		);
		return $view;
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
