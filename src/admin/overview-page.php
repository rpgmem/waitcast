<?php
/**
 * WaitCast → Overview.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Plugin;
use WaitCast\Queue\Tickets;

/**
 * Today at a glance, per location, and what needs a look (#84): the first
 * entry of the WaitCast menu, so the menu opens on it.
 *
 * Every figure is read from the site when the screen is printed; nothing is
 * stored. The figures are the day's so far, counted the way the console and
 * the reports count them, and they hold no personal data. The screen needs
 * {@see Roles::VIEW_REPORTS}; a line that points at another screen links to
 * it only when the user can open that screen.
 *
 * @phpstan-type LocationView array{id: int, name: string, issuing: bool, next: int|null, waiting: int, priority: int, desks: int, finished: int, absent: int, wait_mean: int|null, devices: int}
 * @phpstan-type Attention array{text: string, url: string}
 */
final class OverviewPage {

	public const CAPABILITY = Roles::VIEW_REPORTS;

	/**
	 * The screen's address.
	 */
	public static function url(): string {
		return Menu::url( Menu::OVERVIEW );
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view reports.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$now       = time();
		$locations = self::locations( $now );
		$attention = self::attention( $locations );
		$steps     = count( array_filter( array_column( Documentation::steps(), 'done' ), static fn( bool $done ): bool => ! $done ) );
		$links     = self::links();
		require Plugin::dir() . 'templates/admin/overview.php';
	}

	/**
	 * Every active location as the screen shows it today, by name.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<LocationView>
	 */
	public static function locations( int $now ): array {
		$day   = (string) wp_date( 'Y-m-d', $now );
		$since = Shift::dayStart( $now );
		$names = DevicesPage::locationNames();
		$rows  = array();
		foreach ( Locations::where( array( 'active' => true ), 'name' ) as $location ) {
			$id      = (int) $location['id'];
			$issuing = OpeningHours::issuing( $id, $now );
			$queues  = array_map( static fn( array $queue ): int => (int) $queue['id'], Queues::where( array( 'location_id' => $id ) ) );
			$waiting = Tickets::waitingFor( array_values( $queues ), $day, array() );
			$figures = Tickets::dayFigures( $id, $day );
			// A desk left open on an earlier day is free to take, so it does not count.
			$desks   = array_filter(
				Desks::where(
					array(
						'location_id' => $id,
						'is_open'     => true,
					)
				),
				static fn( array $desk ): bool => (int) $desk['opened_at'] >= $since
			);
			$devices = DevicesPage::devices( $id, $names, $now, true );
			$rows[]  = array(
				'id'        => $id,
				'name'      => (string) $location['name'],
				'issuing'   => $issuing,
				'next'      => $issuing ? null : OpeningHours::nextOpening( $id, $now ),
				'waiting'   => $waiting['total'],
				'priority'  => $waiting['priority'],
				'desks'     => count( $desks ),
				'finished'  => $figures['finished'],
				'absent'    => $figures['absent'],
				'wait_mean' => $figures['wait_count'] > 0 ? intdiv( $figures['wait_seconds'], $figures['wait_count'] ) : null,
				'devices'   => count( $devices ),
			);
		}
		return $rows;
	}

	/**
	 * What needs a look now: a location where people wait and no desk is
	 * open, and the devices that report a warning. A line links to its
	 * screen only when the user can open it.
	 *
	 * @param array<int, array<string, mixed>> $locations From {@see self::locations()}.
	 * @phpstan-param list<LocationView> $locations
	 * @return list<Attention>
	 */
	public static function attention( array $locations ): array {
		$lines   = array();
		$devices = current_user_can( DevicesPage::CAPABILITY );
		foreach ( $locations as $location ) {
			if ( $location['waiting'] > 0 && 0 === $location['desks'] ) {
				$lines[] = array(
					'text' => sprintf(
						/* translators: 1: a location's name, 2: how many tickets wait. */
						_n( '%1$s: %2$d ticket waits and no desk is open.', '%1$s: %2$d tickets wait and no desk is open.', $location['waiting'], 'waitcast' ),
						$location['name'],
						$location['waiting']
					),
					'url'  => '',
				);
			}
			if ( $location['devices'] > 0 ) {
				$lines[] = array(
					'text' => sprintf(
						/* translators: 1: a location's name, 2: how many devices. */
						_n( '%1$s: %2$d device needs a look.', '%1$s: %2$d devices need a look.', $location['devices'], 'waitcast' ),
						$location['name'],
						$location['devices']
					),
					'url'  => $devices ? DevicesPage::url(
						array(
							'location'  => $location['id'],
							'attention' => 1,
						)
					) : '',
				);
			}
		}
		return $lines;
	}

	/**
	 * The shortcuts to the other screens the user can open, in menu order.
	 *
	 * @return list<array{title: string, icon: string, url: string}>
	 */
	public static function links(): array {
		$screens = array(
			array( Menu::CONTENT, __( 'Content', 'waitcast' ), 'logo' ),
			array( Menu::LOCATIONS, __( 'Locations', 'waitcast' ), 'map-pin' ),
			array( Menu::DEVICES, __( 'Devices', 'waitcast' ), 'monitor' ),
			array( Menu::REPORTS, __( 'Reports', 'waitcast' ), 'chart' ),
		);
		$links   = array();
		foreach ( $screens as $screen ) {
			$url = Documentation::link( $screen[0] );
			if ( '' !== $url ) {
				$links[] = array(
					'title' => $screen[1],
					'icon'  => $screen[2],
					'url'   => $url,
				);
			}
		}
		return $links;
	}
}
