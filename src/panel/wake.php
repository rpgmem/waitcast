<?php
/**
 * The new-ticket alert after a panel's queues were idle.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Model\Devices;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketEvents;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Tickets;
use WaitCast\Settings;

/**
 * Raises a panel's new-ticket alert (#545): when a ticket reaches the
 * queues a panel shows after they were idle, the panel lights a card with
 * its own sound and the text set in Devices → Panel defaults, so whoever serves
 * looks up and the person who just took a ticket knows where to look.
 *
 * Idle means nothing else waiting or being served in those queues, and no
 * other ticket of theirs moved for the panel's idle minutes. A ticket
 * arrives by being issued (the issuer or a booking) or forwarded from
 * another queue. It never alerts when an operator created it in the
 * console (it still counts as movement), when it was carried from another
 * day, outside the location's issuing hours or during an emergency. The
 * day's first ticket in those queues alerts only where the panel asks for
 * it. Two tickets close together alert once: the second finds the first
 * waiting.
 *
 * The alert is kept per panel in an option the change signal watches, and
 * the board carries it for FRESH seconds, so a panel that was offline
 * longer never announces an alert that is over.
 *
 * An operator's console shows the same alert (#547) where Settings turns
 * it on and the desk serves the ticket's queue, never to the operator who
 * moved the ticket: {@see self::forConsole()}.
 *
 * @phpstan-import-type Values from Config
 * @phpstan-type Raised array{id: string, at: int, location: int, queue: int, ticket: int, by: int}
 * @phpstan-type WakeView array{id: string, text: string}
 */
final class Wake {

	public const OPTION = 'waitcast_panel_wakes';

	/**
	 * How long, in seconds, the board carries an alert.
	 */
	public const FRESH = 60;

	/**
	 * Listen to every ticket that moves.
	 */
	public static function register(): void {
		add_action( 'waitcast_ticket_changed', array( self::class, 'changed' ), 10, 2 );
	}

	/**
	 * A ticket moved: an issued or a forwarded one may raise an alert.
	 *
	 * @param array<string, mixed> $ticket The ticket, without its personal columns.
	 * @param string               $action What happened.
	 */
	public static function changed( array $ticket, string $action ): void {
		if ( TicketEvents::ISSUE === $action || TicketEvents::FORWARD === $action ) {
			self::arrived( $ticket, TicketEvents::FORWARD === $action, time() );
		}
	}

	/**
	 * Raise the alert on every panel whose idle queues a ticket reached.
	 *
	 * @param array<string, mixed> $ticket    The ticket.
	 * @param bool                 $forwarded Whether it was forwarded from another queue.
	 * @param int                  $now       Unix UTC timestamp.
	 * @return list<int> The panels alerted.
	 */
	public static function arrived( array $ticket, bool $forwarded, int $now ): array {
		if ( ( ! $forwarded && TicketService::SOURCE_CONSOLE === ( $ticket['source'] ?? '' ) ) || null !== ( $ticket['carried_from'] ?? null ) ) {
			return array();
		}
		$location = (int) ( $ticket['location_id'] ?? 0 );
		$queue    = (int) ( $ticket['queue_id'] ?? 0 );
		$id       = (int) ( $ticket['id'] ?? 0 );
		$day      = (string) ( $ticket['day'] ?? '' );
		if ( $location <= 0 || ! OpeningHours::issuing( $location, $now, $queue ) ) {
			return array();
		}
		// The queue a forwarded ticket left: a panel that shows it was serving it.
		$left    = $forwarded ? Services::find( (int) ( $ticket['forwarded_from'] ?? 0 ) ) : null;
		$alerted = array();
		foreach ( Devices::where(
			array(
				'kind'        => Devices::KIND_PANEL,
				'location_id' => $location,
			)
		) as $device ) {
			if ( null !== $device['revoked_at'] ) {
				continue;
			}
			$config = Config::of( $device );
			$queues = Board::queues( $config, $location );
			if ( ! $config['wake'] || Config::LAYOUT_CONTENT_ONLY === $config['layout'] || ! in_array( $queue, $queues, true ) ) {
				continue;
			}
			if ( null !== $left && in_array( (int) $left['queue_id'], $queues, true ) ) {
				continue;
			}
			if ( null !== Emergency::current( $location, $now, (int) $device['id'] ) || ! self::idle( $config, $queues, $day, $id, $now ) ) {
				continue;
			}
			$alerted[] = (int) $device['id'];
		}
		if ( $alerted ) {
			$all = self::stored();
			foreach ( $alerted as $panel ) {
				$all[ $panel ] = array(
					'id'       => bin2hex( random_bytes( 8 ) ),
					'at'       => $now,
					'location' => $location,
					'queue'    => $queue,
					'ticket'   => $id,
					// Who moved the ticket: an operator's forward, or 0 for an issuer.
					'by'       => get_current_user_id(),
				);
			}
			update_option( self::OPTION, array_filter( $all, static fn( array $raised ): bool => $raised['at'] > $now - self::FRESH ), false );
		}
		return $alerted;
	}

	/**
	 * Whether a panel's queues were idle before a ticket arrived: nothing
	 * else waiting or being served, and no other ticket moved for its idle
	 * minutes; with no other ticket today, only where the panel alerts the
	 * day's first ticket.
	 *
	 * @param array<string, mixed> $config The panel's configuration.
	 * @param int[]                $queues The queues it shows.
	 * @param string               $day    The day, `Y-m-d`.
	 * @param int                  $ticket The ticket that arrived.
	 * @param int                  $now    Unix UTC timestamp.
	 * @phpstan-param Values $config
	 * @phpstan-param list<int> $queues
	 */
	private static function idle( array $config, array $queues, string $day, int $ticket, int $now ): bool {
		if ( Tickets::activeExcept( $queues, $day, $ticket ) > 0 ) {
			return false;
		}
		$last = Tickets::lastMovedExcept( $queues, $day, $ticket );
		if ( null === $last ) {
			return $config['wake_first'];
		}
		// `changed_at` is in milliseconds.
		return $now * 1000 - $last >= $config['wake_idle'] * MINUTE_IN_SECONDS * 1000;
	}

	/**
	 * The alert a panel's board carries now, with the text to show and say.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return WakeView|null
	 */
	public static function current( int $panel, int $now ): ?array {
		$raised = self::stored()[ $panel ] ?? null;
		if ( null === $raised || $raised['at'] <= $now - self::FRESH ) {
			return null;
		}
		return array(
			'id'   => $raised['id'],
			'text' => Voice::wakeText(),
		);
	}

	/**
	 * The alert an operator's console shows now (#547): the newest one a
	 * panel of the desk's location raised for a queue the desk serves, while
	 * Settings turns it on. The operator who forwarded the ticket is not
	 * told; a ticket made in the console raises none at all. Every panel the
	 * ticket alerted shares one console alert, named by the ticket.
	 *
	 * @param int   $location The desk's location.
	 * @param int[] $queues   The queues the desk serves.
	 * @param int   $user     The operator.
	 * @param int   $now      Unix UTC timestamp.
	 * @phpstan-param list<int> $queues
	 * @return WakeView|null
	 */
	public static function forConsole( int $location, array $queues, int $user, int $now ): ?array {
		if ( ! Settings::consoleWake() ) {
			return null;
		}
		$found = null;
		foreach ( self::stored() as $raised ) {
			if ( $raised['location'] !== $location || $raised['by'] === $user || $raised['at'] <= $now - self::FRESH || ! in_array( $raised['queue'], $queues, true ) ) {
				continue;
			}
			if ( null === $found || $raised['at'] > $found['at'] ) {
				$found = $raised;
			}
		}
		return null === $found ? null : array(
			'id'   => $found['ticket'] . '-' . $found['at'],
			'text' => Voice::wakeText(),
		);
	}

	/**
	 * The option, read leniently: an entry out of shape is left out, and one
	 * saved before #547 names no location, so no console reads it.
	 *
	 * @return array<int, Raised>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$all = array();
		foreach ( is_array( $raw ) ? $raw : array() as $panel => $raised ) {
			if ( is_int( $panel ) && is_array( $raised ) && is_string( $raised['id'] ?? null ) && is_int( $raised['at'] ?? null ) ) {
				$all[ $panel ] = array(
					'id'       => $raised['id'],
					'at'       => $raised['at'],
					'location' => (int) ( $raised['location'] ?? 0 ),
					'queue'    => (int) ( $raised['queue'] ?? 0 ),
					'ticket'   => (int) ( $raised['ticket'] ?? 0 ),
					'by'       => (int) ( $raised['by'] ?? 0 ),
				);
			}
		}
		return $all;
	}
}
