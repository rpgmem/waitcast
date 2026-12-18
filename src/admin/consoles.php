<?php
/**
 * WaitCast → Devices → the consoles in use today.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Model\Desks;
use WaitCast\Queue\Codes;
use WaitCast\Queue\Tickets;

/**
 * The consoles in use today on the devices screen (#336). A console is not a
 * device: it has no token and no health report, only the desk an operator
 * holds. So a row is a desk held or left for a pause today, with who holds
 * it, what it is doing and when its console was last heard from
 * ({@see Desks::seen()}), never a ticket's name.
 *
 * A manager may free a desk its operator left held without ending the shift
 * ({@see self::release()}); a desk serving a ticket is refused, because the
 * ticket would be left at a desk nobody holds.
 *
 * @phpstan-type ConsoleView array{id: int, location: string, desk: string, operator: string, state: string, since: int|null, reason: string, serving: string, online: bool, seen_at: int|null}
 */
final class Consoles {

	/**
	 * A desk's state in the list.
	 */
	public const SERVING = 'serving';
	public const FREE    = 'free';
	public const PAUSED  = 'paused';

	/**
	 * The desks in use today, by location name and desk position.
	 *
	 * @param int                $filter    The location shown, 0 for every one.
	 * @param array<int, string> $locations Location id => name, in name order.
	 * @param int                $now       The moment, Unix UTC seconds.
	 * @return list<ConsoleView>
	 */
	public static function rows( int $filter, array $locations, int $now ): array {
		$rows = array();
		foreach ( $locations as $location => $name ) {
			if ( $filter > 0 && $filter !== $location ) {
				continue;
			}
			$pauses = array();
			foreach ( Pauses::openAt( $location, Shift::dayStart( $now, $location ) ) as $pause ) {
				$pauses[ $pause['desk_id'] ] = $pause;
			}
			foreach ( Desks::where( array( 'location_id' => $location ), 'position' ) as $desk ) {
				$row = self::row( $desk, $pauses[ (int) $desk['id'] ] ?? null, $name, $now );
				if ( null !== $row ) {
					$rows[] = $row;
				}
			}
		}
		return $rows;
	}

	/**
	 * One desk's row, or null when nobody uses it today.
	 *
	 * @param array<string, mixed>                $desk     The desk's row.
	 * @param array<string, int|string|null>|null $pause    The pause open at the desk today.
	 * @param string                              $location The location's name.
	 * @param int                                 $now      The moment.
	 * @return ConsoleView|null
	 */
	private static function row( array $desk, ?array $pause, string $location, int $now ): ?array {
		$held = LocationStructure::heldToday( $desk, $now );
		if ( ! $held && null === $pause ) {
			return null;
		}
		$id      = (int) $desk['id'];
		$user    = $held ? (int) $desk['opened_by'] : (int) ( $pause['user_id'] ?? 0 );
		$account = get_userdata( $user );
		// The stamp is the holder's: a paused operator still holds the desk's
		// stamp while nobody else took it.
		$seen    = null !== $desk['seen_at'] && $user === (int) $desk['opened_by'] ? (int) $desk['seen_at'] : null;
		$serving = $held ? Tickets::servingAt( $id ) : null;
		$state   = self::PAUSED;
		if ( $held ) {
			$state = null !== $serving ? self::SERVING : self::FREE;
		}
		return array(
			'id'       => $id,
			'location' => $location,
			'desk'     => (string) $desk['label'],
			'operator' => false !== $account ? $account->display_name : '',
			'state'    => $state,
			'since'    => $held ? (int) $desk['opened_at'] : (int) ( $pause['started_at'] ?? 0 ),
			'reason'   => $held ? '' : (string) ( $pause['reason_label'] ?? '' ),
			'serving'  => null !== $serving ? Codes::full( $serving ) : '',
			'online'   => null !== $seen && $seen >= $now - Desks::ONLINE_WITHIN,
			'seen_at'  => $seen,
		);
	}

	/**
	 * Free a desk its operator left held. The devices screen checked the
	 * capability and the nonce.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors The screen's errors, field => reason.
	 * @return string|null Where to go, or null to show the error.
	 */
	public static function release( array $post, array &$errors ): ?string {
		$id   = LocationsPage::int( $post['desk'] ?? 0 );
		$desk = Desks::find( $id );
		if ( null === $desk || ! LocationStructure::heldToday( $desk, time() ) ) {
			$errors['form'] = __( 'Nobody holds this desk now.', 'waitcast' );
			return null;
		}
		if ( null !== Tickets::servingAt( $id ) ) {
			$errors['form'] = __( 'A ticket is being served at this desk. The operator finishes it, or marks it absent, before the desk can be released.', 'waitcast' );
			return null;
		}
		if ( ! Desks::free( $id, (int) $desk['opened_by'] ) ) {
			$errors['form'] = __( 'The desk changed hands meanwhile. Look at the list again.', 'waitcast' );
			return null;
		}
		$args     = array( 'done' => 'desk_released' );
		$location = LocationsPage::int( $post['filter'] ?? 0 );
		if ( $location > 0 ) {
			$args['location'] = $location;
		}
		return DevicesPage::url( $args );
	}
}
