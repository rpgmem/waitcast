<?php
/**
 * WaitCast → Overview.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Content\PrivateMedia;
use WaitCast\Content\Schedule;
use WaitCast\Content\TickerFeeds;
use WaitCast\Follow\Survey;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Plugin;
use WaitCast\Queue\Codes;
use WaitCast\Queue\TicketFigures;
use WaitCast\Queue\Tickets;
use WaitCast\Rest\OverviewController;
use WaitCast\Settings;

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
 * The Today and Needs a look cards refresh themselves every
 * {@see REFRESH_SECONDS} through `Rest\OverviewController`, which prints the
 * same partials (#213).
 *
 * @phpstan-type QueueNow array{name: string, waiting: int, priority: int, longest: int|null, over: int, near: int}
 * @phpstan-type DeskNow array{label: string, state: string, operator: string, reason: string, since: int|null, serving: string, serving_since: int|null}
 * @phpstan-type LocationView array{id: int, name: string, issuing: bool, next: int|null, waiting: int, priority: int, desks: int, paused: int, finished: int, absent: int, wait_mean: int|null, devices: int, survey: array{count: int, mean: float|null, low: int}, queues: list<QueueNow>, desk_list: list<DeskNow>}
 * @phpstan-type Attention array{text: string, url: string}
 */
final class OverviewPage {

	public const CAPABILITY = Roles::VIEW_REPORTS;

	/**
	 * How often the live cards refresh while the tab is visible.
	 */
	public const REFRESH_SECONDS = 30;

	/**
	 * A desk's state in the "now" detail.
	 */
	public const DESK_OPEN   = 'open';
	public const DESK_PAUSED = 'paused';
	public const DESK_CLOSED = 'closed';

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
		$partials = self::partials( time() );
		$links    = self::links();
		$live     = array(
			'url'     => rest_url( OverviewController::NAMESPACE . OverviewController::ROUTE ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'seconds' => self::REFRESH_SECONDS,
		);
		require Plugin::dir() . 'templates/admin/overview.php';
	}

	/**
	 * The script that refreshes the live cards.
	 */
	public static function enqueue(): void {
		AdminRest::registerScript();
		wp_enqueue_script( 'waitcast-admin-overview', Plugin::asset( 'js/admin-overview.js' ), array( AdminRest::SCRIPT ), Plugin::assetVersion( 'js/admin-overview.js' ), true );
	}

	/**
	 * The live cards as the screen prints them, for a refresh.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return array{setup: string, today: string, attention: string}
	 */
	public static function partials( int $now ): array {
		$locations = self::locations( $now );
		PrivateMedia::refresh( $now );
		return array(
			'setup'     => self::setupHtml( Documentation::steps() ),
			'today'     => self::today( $locations, $now ),
			'attention' => self::attentionHtml( self::attention( $locations ) ),
		);
	}

	/**
	 * The Getting started card (#288): the steps of
	 * {@see Documentation::steps()}, read now, while any is left; an empty
	 * string once every step is done.
	 *
	 * @param array<string, array{title: string, help: string, done: bool, screen: string}> $steps The steps.
	 */
	public static function setupHtml( array $steps ): string {
		$left = count( array_filter( $steps, static fn( array $step ): bool => ! $step['done'] ) );
		ob_start();
		require Plugin::dir() . 'templates/admin/overview/setup.php';
		return (string) ob_get_clean();
	}

	/**
	 * The Today card's content.
	 *
	 * @param array<int, array<string, mixed>> $locations From {@see self::locations()}.
	 * @param int                              $now       Unix UTC timestamp.
	 * @phpstan-param list<LocationView> $locations
	 */
	public static function today( array $locations, int $now ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- both are read by the partial it requires.
		ob_start();
		require Plugin::dir() . 'templates/admin/overview/today.php';
		return (string) ob_get_clean();
	}

	/**
	 * The Needs a look card's content.
	 *
	 * @param array<int, array<string, string>> $attention From {@see self::attention()}.
	 * @phpstan-param list<Attention> $attention
	 */
	public static function attentionHtml( array $attention ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- read by the partial it requires.
		ob_start();
		require Plugin::dir() . 'templates/admin/overview/attention.php';
		return (string) ob_get_clean();
	}

	/**
	 * Every active location as the screen shows it today, by name.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<LocationView>
	 */
	public static function locations( int $now ): array {
		$names = DevicesPage::locationNames();
		$rows  = array();
		foreach ( Locations::where( array( 'active' => true ), 'name' ) as $location ) {
			$id      = (int) $location['id'];
			$day     = LocationDay::day( $id, $now );
			$since   = Shift::dayStart( $now, $id );
			$issuing = OpeningHours::issuing( $id, $now );
			$queues  = array_map( static fn( array $queue ): int => (int) $queue['id'], Queues::where( array( 'location_id' => $id ) ) );
			$waiting = Tickets::waitingFor( array_values( $queues ), $day, array() );
			$figures = TicketFigures::dayFigures( $id, $day );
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
				'paused'    => count( Pauses::openAt( $id, $since ) ),
				'finished'  => $figures['finished'],
				'absent'    => $figures['absent'],
				'wait_mean' => $figures['wait_count'] > 0 ? intdiv( $figures['wait_seconds'], $figures['wait_count'] ) : null,
				'devices'   => count( $devices ),
				'survey'    => Survey::day( $id, $day ),
				'queues'    => self::queuesNow( $id, $day, $now ),
				'desk_list' => self::desksNow( $id, $now ),
			);
		}
		return $rows;
	}

	/**
	 * Each queue of a location, with who waits, for how long the oldest
	 * ticket has, and how many tickets passed or near their wait target
	 * (#745).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @param int    $now      Unix UTC timestamp.
	 * @return list<QueueNow>
	 */
	public static function queuesNow( int $location, string $day, int $now ): array {
		$queues = Queues::where( array( 'location_id' => $location ), 'position' );
		$ids    = array_values( array_map( static fn( array $queue ): int => (int) $queue['id'], $queues ) );
		$waits  = TicketFigures::queueWaits( $ids, $day );
		$marks  = TicketFigures::targetWaits( $ids, $day, $now, Settings::waitTarget() );
		$rows   = array();
		foreach ( $queues as $queue ) {
			$wait   = $waits[ (int) $queue['id'] ] ?? null;
			$rows[] = array(
				'name'     => (string) $queue['name'],
				'waiting'  => null === $wait ? 0 : $wait['waiting'],
				'priority' => null === $wait ? 0 : $wait['priority'],
				'longest'  => null === $wait ? null : max( 0, $now - $wait['oldest'] ),
				'over'     => $marks[ (int) $queue['id'] ]['over'] ?? 0,
				'near'     => $marks[ (int) $queue['id'] ]['near'] ?? 0,
			);
		}
		return $rows;
	}

	/**
	 * Each desk of a location: open with its operator and the ticket served,
	 * left for a pause, or closed. A ticket shows by its code, never a name.
	 *
	 * @param int $location Location id.
	 * @param int $now      Unix UTC timestamp.
	 * @return list<DeskNow>
	 */
	public static function desksNow( int $location, int $now ): array {
		$rows = array();
		foreach ( LocationStructure::desks( $location, array(), $now ) as $desk ) {
			$serving = '' !== $desk['held_by'] ? Tickets::servingAt( $desk['id'] ) : null;
			$state   = self::DESK_CLOSED;
			if ( '' !== $desk['held_by'] ) {
				$state = self::DESK_OPEN;
			} elseif ( null !== $desk['pause'] ) {
				$state = self::DESK_PAUSED;
			}
			$rows[] = array(
				'label'         => $desk['label'],
				'state'         => $state,
				'operator'      => '' !== $desk['held_by'] ? $desk['held_by'] : ( $desk['pause']['name'] ?? '' ),
				'reason'        => $desk['pause']['label'] ?? '',
				'since'         => $desk['pause']['since'] ?? null,
				'serving'       => null === $serving ? '' : Codes::full( $serving ),
				'serving_since' => null === $serving ? null : $serving['called_at'],
			);
		}
		return $rows;
	}

	/**
	 * What needs a look now: a location where people wait and no desk is
	 * open, a queue whose tickets passed their wait target (#745), the devices that report a warning, a panel with nothing to
	 * show today (#1042), and panels-only files the internet can reach (#255). A line links to its screen only when the
	 * user can open it.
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
			foreach ( $location['queues'] as $queue ) {
				if ( $queue['over'] > 0 ) {
					$lines[] = array(
						'text' => sprintf(
							/* translators: 1: a location's name, 2: a queue's name, 3: how many tickets. */
							_n( '%1$s, %2$s: %3$d ticket waits past its target.', '%1$s, %2$s: %3$d tickets wait past their target.', $queue['over'], 'waitcast' ),
							$location['name'],
							$queue['name'],
							$queue['over']
						),
						'url'  => '#waitcast-now-' . $location['id'],
					);
				}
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
		if ( PrivateMedia::EXPOSED === PrivateMedia::state() && PrivateMedia::canManage() ) {
			$lines[] = array(
				'text' => __( 'Panels-only files can be opened from the internet: this web server ignores their folder\'s deny rule. See the documentation for the rule to add.', 'waitcast' ),
				'url'  => '',
			);
		}
		// A headlines ticker's feed that fails (#648) keeps its last titles
		// on the panels, so nothing on screen says so.
		if ( current_user_can( Roles::MANAGE_CONTENT ) ) {
			foreach ( TickerFeeds::failing() as $feed ) {
				$lines[] = array(
					'text' => sprintf(
						/* translators: 1: a feed's address, 2: a time. */
						__( 'The headlines feed %1$s cannot be read since %2$s; its last headlines stay on the panels.', 'waitcast' ),
						$feed['url'],
						wp_date( (string) get_option( 'time_format' ), $feed['since'] )
					),
					'url'  => Menu::url( Menu::CONTENT ),
				);
			}
			// A panel whose manifest holds nothing to show today (#1042) sits
			// on its idle screen: every item paused, out of its dates or
			// weekdays, kept to other panels, or empty. The day, not the
			// hour: an item whose time window opens later still counts.
			$today = (string) wp_date( 'Y-m-d' );
			foreach ( $locations as $location ) {
				foreach ( self::idlePanels( $location['id'], $today ) as $panel ) {
					$lines[] = array(
						'text' => sprintf(
							/* translators: 1: a location's name, 2: a panel's name. */
							__( '%1$s, %2$s: nothing to show today, so the panel stays on its idle screen.', 'waitcast' ),
							$location['name'],
							$panel
						),
						'url'  => Menu::url( Menu::CONTENT ),
					);
				}
			}
			// A ticker kept to items that were all deleted (#675) never runs.
			foreach ( ContentItems::strandedTickers() as $ticker ) {
				$location = Locations::find( (int) $ticker['location_id'] );
				$lines[]  = array(
					'text' => sprintf(
						/* translators: %s: a location's name. */
						__( '%s: a headlines ticker runs under chosen items and none of them is left, so it never shows. Choose other items or let it run under every item.', 'waitcast' ),
						null === $location ? '' : (string) $location['name']
					),
					'url'  => Menu::url( Menu::CONTENT ),
				);
			}
		}
		return $lines;
	}

	/**
	 * The names of a location's active panels whose manifest for a day
	 * holds no screen entry (#1042).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return list<string>
	 */
	public static function idlePanels( int $location, string $day ): array {
		$names = array();
		foreach ( Devices::where(
			array(
				'location_id' => $location,
				'kind'        => Devices::KIND_PANEL,
			),
			'label'
		) as $device ) {
			if ( null === $device['revoked_at'] && array() === Schedule::manifest( $device, $day )['items'] ) {
				$names[] = (string) $device['label'];
			}
		}
		return $names;
	}

	/**
	 * The shortcuts to the other screens the user can open, in menu order.
	 *
	 * @return list<array{title: string, icon: string, url: string}>
	 */
	public static function links(): array {
		$screens = array(
			Menu::CONTENT,
			Menu::LOCATIONS,
			Menu::DEVICES,
			Menu::REPORTS,
		);
		$links   = array();
		foreach ( $screens as $screen ) {
			$url = Documentation::link( $screen );
			if ( '' !== $url ) {
				$links[] = array(
					'title' => Menu::sections()[ $screen ]['label'],
					'icon'  => Menu::sections()[ $screen ]['icon'],
					'url'   => $url,
				);
			}
		}
		return $links;
	}
}
