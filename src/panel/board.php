<?php
/**
 * What a panel shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Model\SyncGroups;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
use WaitCast\Queue\CallSequence;
use WaitCast\Queue\Codes;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\TicketFigures;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Color;
use WaitCast\Settings;

/**
 * A panel's whole answer (#26): its configuration, the call, the previous
 * one, the next ones and how many more wait, among the queues it shows.
 *
 * The call is the ticket called or called again last; `key` changes with
 * every call, so the panel knows to announce it again. A name shows only
 * where the panel's configuration allows it, and abbreviated. A content-only
 * panel carries no tickets at all. The next tickets are the call order
 * played forward over the panel's queues for any desk
 * ({@see CallSequence::board()}, #508): priority and the rule included,
 * but not which desk asks, which is unknown. `waiting` counts every
 * ticket still waiting, general and priority apart, and a call names its
 * kind, as the panel prints them (#81). `message` is the announcement the
 * panel shows now (#88), with the seconds it has left, on every layout;
 * `emergency` is the location's emergency notice (#215), in the same shape,
 * which the panel shows over the whole screen. `wake` is the new-ticket
 * alert after the panel's queues were idle (#545), for `Wake::FRESH`
 * seconds after it was raised.
 * While no desk serves a ticket of its queues there is no call: the last
 * one is the previous, and the panel asks people to wait or to take a
 * ticket (#144). `calls` lists the calls of the last RECENT_CALLS seconds,
 * oldest first, which the panel announces one after another (#543). `issuing` says whether the location issues tickets now,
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
 * @phpstan-import-type CardView from Diagnostics
 * @phpstan-import-type CommandView from SoundTest
 * @phpstan-import-type NoticeView from Emergency
 * @phpstan-import-type WakeView from Wake
 * @phpstan-import-type View from Weather as WeatherView
 * @phpstan-type CallView array{key: string, code: string, voiced: string, counter: string, kind: string, priority: bool, level: string, level_color: string, level_mark: string, service: string, color: string, ink: string, place: string, sector: string, name: string|null}
 * @phpstan-type NextView array{code: string, service: string, priority: bool, level: string, level_color: string, level_mark: string}
 * @phpstan-type View array{day: string, location: string, config: array<string, mixed>, current: CallView|null, previous: CallView|null, calls: list<CallView>, next: list<NextView>, more: int, waiting: array{total: int, general: int, priority: int, tiers: array<string, int>}, message: MessageView|null, wake: WakeView|null, emergency: NoticeView|null, weather: WeatherView|null, diagnostic: CardView|null, sound_test: CommandView|null, volumes: array{chime: float, content: float, stream: float}, issuing: bool, opens: string, phase: string, figures: array{served: int, wait: int|null}, sync: array{phase: string, waiting: int, dark: bool}|null}
 */
final class Board {

	/**
	 * How far back, in seconds, a call still reaches the panel's `calls`
	 * (#543): long enough for a poll or two missed, short enough that a
	 * panel back from a minute offline does not call out what is over.
	 */
	public const RECENT_CALLS = 60;

	/**
	 * The most calls `calls` carries (#543).
	 */
	public const CALLS_MAX = 5;

	/**
	 * The panel's answer. It carries the site's volumes, 0–1 (#1015), so a
	 * change in the Sound card reaches a panel on its next board instead of
	 * its next load.
	 *
	 * @param array<string, mixed> $device The panel.
	 * @param string               $day    The day, `Y-m-d`.
	 * @return View
	 */
	public static function view( array $device, string $day ): array {
		$config          = Config::of( $device );
		$location        = Locations::find( (int) $device['location_id'] );
		$view            = array(
			'day'        => $day,
			'location'   => null === $location ? '' : (string) $location['name'],
			'config'     => array_merge(
				$config,
				array(
					'accent_ink'     => Color::ink( $config['accent'] ),
					'background_ink' => Color::ink( $config['background'] ),
					'show_name'      => Config::showsName( $config ),
					// The theme's tokens (#777), which the script sets on the
					// panel's root beside the panel's own colours.
					'theme_tokens'   => (object) Themes::tokens( $config['theme'] ),
				)
			),
			'current'    => null,
			'previous'   => null,
			'calls'      => array(),
			'next'       => array(),
			'more'       => 0,
			'waiting'    => array(
				'total'    => 0,
				'general'  => 0,
				'priority' => 0,
			),
			'message'    => Messages::current( (int) $device['id'], time() ),
			'emergency'  => Emergency::current( (int) $device['location_id'], time(), (int) $device['id'] ),
			'wake'       => Wake::current( (int) $device['id'], time() ),
			'weather'    => Weather::forLocation( (int) $device['location_id'], time() ),
			'diagnostic' => Diagnostics::current( (int) $device['id'], time() ),
			'sound_test' => SoundTest::current( (int) $device['id'], time() ),
			'volumes'    => array(
				'chime'   => Settings::chimeVolume() / 100,
				'content' => Settings::contentVolume() / 100,
				'stream'  => Settings::streamVolume() / 100,
			),
			'sync'       => null,
		);
		$queues          = self::queues( $config, (int) $device['location_id'] );
		$hours           = self::hours( (int) $device['location_id'], time(), $queues );
		$view['issuing'] = $hours['issuing'];
		$view['opens']   = $hours['opens'];
		$view['phase']   = $hours['phase'];
		$view['figures'] = self::figures( (int) $device['location_id'], $day );
		$waiting         = Tickets::waitingFor( $queues, $day, array() );
		$view['waiting'] = array(
			'total'    => $waiting['total'],
			'general'  => $waiting['total'] - $waiting['priority'],
			'priority' => $waiting['priority'],
			'tiers'    => $waiting['tiers'],
		);
		$view['sync']    = self::groupStatus( $device, $day );
		if ( Config::LAYOUT_CONTENT_ONLY === $config['layout'] ) {
			// No tickets on screen, but the count still decides what plays (#189).
			return $view;
		}

		$names  = Config::showsName( $config );
		$badge  = $config['priority_badge'];
		$shows  = array(
			'service' => $config['show_service'],
			'place'   => $config['show_place'],
		);
		$latest = Tickets::latestCalls( $queues, $day, self::CALLS_MAX );
		// A ticket shows its sector only where tickets of several sectors
		// meet (#569), or when it came from another one (Codes::shown()).
		$sectors       = count( $queues ) > 1;
		$view['calls'] = self::recent( $latest, time(), $names, $badge, $sectors, $shows );
		$calls         = array_slice( $latest, 0, 2 );
		if ( isset( $calls[0] ) && 0 === Tickets::serving( $queues, $day ) ) {
			// Nobody is being served: the last call is over, so it moves to
			// Previous and the call's place says what to do (#144).
			array_unshift( $calls, null );
		}
		if ( isset( $calls[0] ) ) {
			$view['current'] = self::call( $calls[0], $names, $badge, $sectors, $shows );
		}
		if ( isset( $calls[1] ) ) {
			$view['previous'] = self::call( $calls[1], $names, $badge, $sectors, $shows );
		}
		if ( $config['next_count'] > 0 ) {
			foreach ( Tickets::inOrder( CallSequence::board( (int) $device['location_id'], $queues, $day )->first( $config['next_count'] ) ) as $ticket ) {
				// The next tickets stay neutral (#428): only a call wears its
				// service's colour, so the list names the service where the
				// panel shows it (#589) and marks a priority ticket, nothing more.
				$view['next'][] = array(
					'code'    => Codes::shown( $ticket, $sectors ),
					'service' => $shows['service'] ? self::service( $ticket['service_id'] )['service'] : '',
				) + self::level( $ticket, $badge );
			}
		}
		$view['more'] = max( 0, $waiting['total'] - count( $view['next'] ) );
		return $view;
	}

	/**
	 * The calls of the last RECENT_CALLS seconds, oldest first (#543), so a
	 * panel announces in turn the calls made within one poll instead of the
	 * newest alone. A call again counts at its new time.
	 *
	 * @param list<array<string, mixed>>        $latest The latest calls, newest first.
	 * @param int                               $now    The moment, Unix UTC seconds.
	 * @param bool                              $names  Whether the name may show.
	 * @param bool                              $badge  Whether a priority ticket carries the badge.
	 * @param bool                              $sectors  Whether the panel shows several queues.
	 * @param array{service: bool, place: bool} $shows What else the panel shows of a call.
	 * @phpstan-param list<Ticket> $latest
	 * @return list<CallView>
	 */
	private static function recent( array $latest, int $now, bool $names, bool $badge, bool $sectors, array $shows ): array {
		$recent = array();
		foreach ( $latest as $ticket ) {
			if ( max( (int) $ticket['called_at'], (int) $ticket['recalled_at'] ) >= $now - self::RECENT_CALLS ) {
				$recent[] = self::call( $ticket, $names, $badge, $sectors, $shows );
			}
		}
		return array_reverse( $recent );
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
		$day_figures = TicketFigures::dayFigures( $location, $day );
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
	 * time, or a weekday and a time; empty when none is known. Given the
	 * queues a panel shows, the union of their hours (#577): closed only
	 * while every one of them is.
	 *
	 * @param int        $location Location id.
	 * @param int        $now      The moment, Unix UTC seconds.
	 * @param int[]|null $queues   The panel's queues, or null for the location.
	 * @return array{issuing: bool, opens: string, phase: string}
	 */
	public static function hours( int $location, int $now, ?array $queues = null ): array {
		if ( OpeningHours::issuing( $location, $now, $queues ) ) {
			return array(
				'issuing' => true,
				'opens'   => '',
				'phase'   => OpeningHours::PHASE_OPEN,
			);
		}
		$next = OpeningHours::nextOpening( $location, $now, $queues );
		return array(
			'issuing' => false,
			'opens'   => null === $next ? '' : OpeningHours::inWords( $next, $now ),
			'phase'   => OpeningHours::phase( $location, $now, $next, $queues ),
		);
	}

	/**
	 * What decides a grouped panel's content (#651): the phase and the
	 * count of the queues of all its group's panels together, and the first
	 * member's choice of a dark closed screen, so every member reads the
	 * same rules and builds the same list. Null when the panel plays alone.
	 *
	 * @param array<string, mixed> $device The panel.
	 * @param string               $day    The day, `Y-m-d`.
	 * @return array{phase: string, waiting: int, dark: bool}|null
	 */
	public static function groupStatus( array $device, string $day ): ?array {
		$sync = SyncGroups::of( $device );
		if ( null === $sync ) {
			return null;
		}
		$location = (int) $device['location_id'];
		$queues   = array();
		$dark     = true;
		foreach ( $sync['members'] as $index => $member ) {
			$row = Devices::find( $member );
			if ( null === $row ) {
				continue;
			}
			$config = Config::of( $row );
			$queues = array_merge( $queues, self::queues( $config, $location ) );
			if ( 0 === $index ) {
				$dark = (bool) $config['dark_closed'];
			}
		}
		$queues = array_values( array_unique( $queues ) );
		return array(
			'phase'   => self::hours( $location, time(), $queues )['phase'],
			'waiting' => Tickets::waitingFor( $queues, $day, array() )['total'],
			'dark'    => $dark,
		);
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
	 * @param array<string, mixed>              $ticket The ticket.
	 * @param bool                              $names  Whether the name may show.
	 * @param bool                              $badge  Whether a priority ticket carries the badge (#428).
	 * @param bool                              $sectors  Whether the panel shows several queues.
	 * @param array{service: bool, place: bool} $shows What else the panel shows: the service's name, and where the queue is.
	 * @phpstan-param Ticket $ticket
	 * @return CallView
	 */
	private static function call( array $ticket, bool $names, bool $badge, bool $sectors, array $shows ): array {
		$desk    = null === $ticket['desk_id'] ? null : Desks::find( $ticket['desk_id'] );
		$service = self::service( $ticket['service_id'] );
		if ( ! $shows['service'] ) {
			// Its colour stays on the card; only the name leaves (#589).
			$service['service'] = '';
		}
		$name = null;
		if ( $names && '' !== $ticket['name_encrypted'] ) {
			$plain = Encryption::decrypt( $ticket['name_encrypted'] );
			$name  = null === $plain ? null : Names::abbreviate( $plain );
		}
		return array(
			'key'     => $ticket['id'] . '-' . max( (int) $ticket['called_at'], (int) $ticket['recalled_at'] ),
			'code'    => Codes::shown( $ticket, $sectors ),
			// The voice never spells the sector code (#568).
			'voiced'  => Codes::short( $ticket ),
			'counter' => null === $desk ? '' : (string) $desk['label'],
			'kind'    => self::kind( $ticket['type'] ),
		) + self::level( $ticket, $badge ) + $service + array(
			// Where the ticket's queue is, where tickets of several queues
			// meet; never spoken (#589).
			'place'  => $sectors && $shows['place'] ? (string) ( Queues::find( $ticket['queue_id'] )['place'] ?? '' ) : '',
			// The sector the code names, spoken in its place (#589): where
			// the code shows it.
			'sector' => $sectors || Codes::forwarded( $ticket ) ? self::sector( $ticket ) : '',
			'name'   => $name,
		);
	}

	/**
	 * The name of the sector a ticket's code carries: the location's queue
	 * with that code, or '' for a ticket numbered by service or a sector
	 * that is gone.
	 *
	 * @param array $ticket The ticket.
	 * @phpstan-param array{location_id: int, sector: string} $ticket
	 */
	private static function sector( array $ticket ): string {
		foreach ( Queues::where( array( 'location_id' => $ticket['location_id'] ) ) as $queue ) {
			if ( $queue['code'] === $ticket['sector'] ) {
				return (string) $queue['name'];
			}
		}
		return '';
	}

	/**
	 * Whether a ticket wears the priority badge, and its level's name, colour
	 * (#504) and mark, which the badge prints; '' when the badge is off or the
	 * ticket is general.
	 *
	 * @param array $ticket The ticket.
	 * @param bool  $badge  Whether the panel shows the badge.
	 * @phpstan-param array{type: string, tier: string} $ticket
	 * @return array{priority: bool, level: string, level_color: string, level_mark: string}
	 */
	private static function level( array $ticket, bool $badge ): array {
		if ( ! $badge || TicketService::TYPE_PRIORITY !== $ticket['type'] ) {
			return array(
				'priority'    => false,
				'level'       => '',
				'level_color' => '',
				'level_mark'  => '',
			);
		}
		$level = PriorityTiers::resolve( $ticket['tier'] );
		return array(
			'priority'    => true,
			'level'       => $level['name'],
			'level_color' => $level['color'],
			'level_mark'  => PriorityTiers::mark( $level ),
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
	 * A service as a ticket's card shows it: its name, and its card colour
	 * (#345) with the text colour that reads on it, both '' where the card
	 * keeps the panel's accent.
	 *
	 * @param int $id Service id.
	 * @return array{service: string, color: string, ink: string}
	 */
	private static function service( int $id ): array {
		$service = Services::find( $id );
		$color   = null === $service ? '' : (string) $service['card_color'];
		return array(
			'service' => null === $service ? '' : (string) $service['name'],
			'color'   => $color,
			'ink'     => '' === $color ? '' : Color::ink( $color ),
		);
	}

	/**
	 * What the location's services and queues look like on a call, for the
	 * panel's ETag: a renamed or recoloured service, and a queue renamed or
	 * moved (#589), reach the panels at their next poll, not at the next
	 * ticket.
	 *
	 * @param int $location The location.
	 */
	public static function namesVersion( int $location ): string {
		$parts = array();
		foreach ( Services::where( array( 'location_id' => $location ) ) as $row ) {
			$parts[] = $row['id'] . ':' . $row['name'] . ':' . $row['card_color'];
		}
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $row ) {
			$parts[] = 'q' . $row['id'] . ':' . $row['name'] . ':' . $row['code'] . ':' . $row['place'];
		}
		return md5( implode( '|', $parts ) );
	}
}
