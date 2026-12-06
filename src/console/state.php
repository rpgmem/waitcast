<?php
/**
 * What the console shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;

/**
 * The console's whole state for one operator, answered by every console route
 * so the screen redraws from one answer.
 *
 * The ticket being served carries its abbreviated name, never the full one
 * (the operator role only calls tickets), and whether it is priority, which
 * the screen draws as the issuer's icon beside the code.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type DeskView array{id: int, label: string, location_id: int, location: string, open: bool, taken: bool}
 * @phpstan-type TicketView array{id: int, code: string, priority: bool, name: string, service: string, forwarded: bool, called_at: int|null, recalled_at: int|null}
 * @phpstan-type View array{day: string, desk: DeskView|null, desks: list<DeskView>, serving: TicketView|null, waiting: array{total: int, priority: int}|null, services: list<array{id: int, name: string}>}
 */
final class State {

	/**
	 * The console's state for an operator.
	 *
	 * @param int $user The operator.
	 * @param int $now  The moment.
	 * @return View
	 */
	public static function forUser( int $user, int $now ): array {
		$day       = (string) wp_date( 'Y-m-d', $now );
		$since     = Shift::dayStart( $now );
		$locations = array();
		foreach ( Locations::where( array( 'active' => true ), 'name' ) as $location ) {
			$locations[ (int) $location['id'] ] = (string) $location['name'];
		}

		$desks = array();
		foreach ( Desks::where( array(), 'position' ) as $desk ) {
			if ( isset( $locations[ (int) $desk['location_id'] ] ) ) {
				$desks[] = self::desk( $desk, $locations, $user, $since );
			}
		}

		$mine = Shift::desk( $user, $now );
		if ( null === $mine || ! isset( $locations[ (int) $mine['location_id'] ] ) ) {
			return array(
				'day'      => $day,
				'desk'     => null,
				'desks'    => $desks,
				'serving'  => null,
				'waiting'  => null,
				'services' => array(),
			);
		}

		$serving  = Tickets::servingAt( (int) $mine['id'] );
		$services = array();
		$where    = array(
			'location_id' => (int) $mine['location_id'],
			'active'      => true,
		);
		foreach ( Services::where( $where, 'position' ) as $service ) {
			$services[] = array(
				'id'   => (int) $service['id'],
				'name' => (string) $service['name'],
			);
		}
		return array(
			'day'      => $day,
			'desk'     => self::desk( $mine, $locations, $user, $since ),
			'desks'    => $desks,
			'serving'  => null === $serving ? null : self::ticket( $serving ),
			'waiting'  => Tickets::waitingFor( Desks::servedQueues( $mine ), $day, Desks::filter( $mine ) ),
			'services' => $services,
		);
	}

	/**
	 * A desk as the console lists it; `taken` when another operator opened it
	 * today and has not closed it.
	 *
	 * @param array<string, mixed> $desk      The desk.
	 * @param array<int, string>   $locations Active location names by id.
	 * @param int                  $user      The operator.
	 * @param int                  $since     The start of the day.
	 * @return DeskView
	 */
	private static function desk( array $desk, array $locations, int $user, int $since ): array {
		return array(
			'id'          => (int) $desk['id'],
			'label'       => (string) $desk['label'],
			'location_id' => (int) $desk['location_id'],
			'location'    => $locations[ (int) $desk['location_id'] ] ?? '',
			'open'        => (bool) $desk['is_open'],
			'taken'       => $desk['is_open'] && $user !== $desk['opened_by'] && (int) $desk['opened_at'] >= $since,
		);
	}

	/**
	 * The ticket being served, as the operator sees it.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 * @return TicketView
	 */
	public static function ticket( array $ticket ): array {
		$service = Services::find( $ticket['service_id'] );
		$name    = '' === $ticket['name_encrypted'] ? null : Encryption::decrypt( $ticket['name_encrypted'] );
		return array(
			'id'          => $ticket['id'],
			'code'        => $ticket['code'],
			'priority'    => TicketService::TYPE_PRIORITY === $ticket['type'],
			'name'        => null === $name ? '' : Names::abbreviate( $name ),
			'service'     => null === $service ? '' : (string) $service['name'],
			'forwarded'   => null !== $ticket['forwarded_from'],
			'called_at'   => $ticket['called_at'],
			'recalled_at' => $ticket['recalled_at'],
		);
	}
}
