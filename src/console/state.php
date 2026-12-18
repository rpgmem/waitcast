<?php
/**
 * What the console shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Panel\Wake;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Codes;
use WaitCast\Queue\CallSequence;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;

/**
 * The console's whole state for one operator, answered by every console route
 * so the screen redraws from one answer.
 *
 * The ticket being served carries its full name, so the operator can confirm
 * whom they called (#204); the next ticket and the queue carry it
 * abbreviated, and the Absent list too unless its location shows absent
 * names whole (#510). Each says whether it is priority, which
 * the screen draws as the issuer's icon beside the code. `rule` is how the
 * location's call order orders priority tickets against general
 * ones (#82, #365): `always`, or one ratio. `pause` is the
 * operator's pause (#202): its reason, since when, the desk it left and
 * whether that desk is still theirs to resume at; a desk closed before pauses
 * had reasons reads as a pause without one. `reasons` lists what a pause may
 * be for.
 *
 * `absent` is the day's absent tickets the desk could serve (#346), with the
 * location's `mode`: `off` lists nothing (operators may not mark absent),
 * `see` lists them, and `return` (the call order has a Returned block, #365)
 * says per ticket whether it may go back to the queue (`can_return`, or the
 * `reason` it may not). A returned ticket that waits again is listed too,
 * with the tickets the order would still call before it. An absent ticket
 * carries `return_until`, the moment its Returned block's window closes, or
 * null for no window, so the screen disables Return when it passes between
 * two answers (#367). In the queue, a returned ticket carries `back`, the
 * place it took when it came back (1 for first), while the order has a
 * Returned block; null otherwise. The ticket being served carries
 * `returns_left` and `final_absence`, true when it was returned before and
 * has no return left, so the screen asks before marking it absent.
 *
 * `close` is closing days at the desk (#349, #579, {@see DayClose::view()}):
 * the location's, a manager's alone, and each queue's the user may be
 * offered, each with whether they may now and, if not, why; the tickets
 * waiting, the other desks open and the default for the waiting; the
 * closes in their Undo window, with the seconds left and whether this
 * operator may undo them; and which days are closed. `released` says,
 * without a desk, that the early close of its queues' day released the
 * desk the operator held today (#579). A ticket carried
 * from an earlier day says `carried`, and its `issued_at` is the moment its
 * wait began again.
 *
 * `signal` is the desk's location's change signal (#518, {@see Signal}):
 * the file's address and the seconds between asks the screen still makes
 * while it stands still, or null without a desk or a writable signal, when
 * the screen asks on its own interval as before.
 *
 * `wake` is the new-ticket alert of a panel that shows the desk's queues
 * (#547, {@see Wake::forConsole()}): its id and text, or null while there is
 * none or Settings leaves it off.
 *
 * `terms` are the close-the-day labels in the term the desk's location gives
 * its queues (#583, {@see QueueTerm::console()}), the undo note already
 * holding its seconds, or null without a desk.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type DeskView array{id: int, label: string, location_id: int, location: string, open: bool, taken: bool, closed: bool, reopens: string}
 * @phpstan-type TicketView array{id: int, code: string, priority: bool, level: string, level_color: string, level_mark: string, tier: string, name: string, service: string, forwarded: bool, reclassified: bool, issued_at: int, called_at: int|null, recalled_at: int|null, carried: bool, back: int|null}
 * @phpstan-type LastView array{code: string, absent: bool, called_at: int|null, finished_at: int|null}
 * @phpstan-type Figures array{finished: int, absent: int, wait_mean: int|null, service_mean: int|null}
 * @phpstan-type ServingView array{id: int, code: string, priority: bool, level: string, level_color: string, level_mark: string, tier: string, name: string, service: string, forwarded: bool, reclassified: bool, issued_at: int, called_at: int|null, recalled_at: int|null, carried: bool, back: int|null, returns_left: int, final_absence: bool, reclassify: bool}
 * @phpstan-type AbsentItem array{id: int, code: string, priority: bool, level: string, level_color: string, level_mark: string, name: string, service: string, state: string, absent_at: int|null, returns_left: int, ahead: int, can_return: bool, reason: string, return_until: int|null}
 * @phpstan-type PageView array{page: int, total: int, size: int}
 * @phpstan-type AbsentView array{mode: string, list: list<AbsentItem>, page: PageView, absent: int}
 * @phpstan-type View array{now: int, day: string, desk: DeskView|null, desks: list<DeskView>, serving: ServingView|null, next: TicketView|null, queue: list<TicketView>, queue_page: PageView, last: LastView|null, waiting: array{total: int, priority: int, tiers: array<string, int>}|null, tiers: list<array{id: string, name: string, color: string, groups: list<string>, text: string}>, figures: Figures|null, open_desks: int, rule: array{order: string, ratio: int}|null, services: list<array{id: int, name: string, queue: int}>, sectors: list<array{id: int, name: string, place: string}>, session_until: int|null, pause: PauseView|null, reasons: list<array{id: string, label: string}>, absent: AbsentView, close: CloseView|null, released: bool, signal: array{url: string, heartbeat: int}|null, wake: array{id: string, text: string}|null}
 * @phpstan-type CloseOffer array{queue: int, name: string, allowed: bool, refusal: string|null, why: string, waiting: int, open_desks: int, default_mode: string}
 * @phpstan-type CloseView array{location: CloseOffer|null, queues: list<CloseOffer>, pending: list<array{queue: int, name: string, mode: string, seconds_left: int, by_me: bool, can_undo: bool}>, closed: bool, closed_queues: list<string>, open_queues: list<string>}
 * @phpstan-type PauseView array{reason: string, label: string, since: int|null, desk: string, back: bool}
 */
final class State {

	/**
	 * How many tickets a page of the Next and the Absent lists holds (#534).
	 */
	public const PAGE_SIZE = 10;

	/**
	 * The console's absent modes (#346, #365): nothing listed, the day's
	 * absent tickets listed, or listed with Return.
	 */
	public const ABSENT_OFF    = 'off';
	public const ABSENT_SEE    = 'see';
	public const ABSENT_RETURN = 'return';

	/**
	 * The seconds between asks while the signal stands still (#518): what a
	 * change the signal does not mark, such as the session's end or a pause
	 * elsewhere, waits at most.
	 */
	public const SIGNAL_HEARTBEAT = 30;

	/**
	 * The console's state for an operator.
	 *
	 * @param int                $user  The operator.
	 * @param int                $now   The moment.
	 * @param array<string, int> $pages The page each list shows, `next` and
	 *                                  `absent`, from 1; past the end, the last.
	 * @return View
	 */
	public static function forUser( int $user, int $now, array $pages = array() ): array {
		$locations = array();
		foreach ( Locations::where( array( 'active' => true ), 'name' ) as $location ) {
			$locations[ (int) $location['id'] ] = (string) $location['name'];
		}

		// The desk list is drawn only while the operator has no desk, so only
		// then is it worth asking which locations are closed (#248).
		$mine = Shift::desk( $user, $now );
		if ( null !== $mine ) {
			// A close past its Undo window is applied before anything is read
			// (#349), and may have released this very desk (#579).
			DayClose::settleDue( $now, (int) $mine['location_id'] );
			$mine = Shift::desk( $user, $now );
		}
		$desks  = array();
		$closed = array();
		foreach ( Desks::where( array(), 'position' ) as $desk ) {
			$location = (int) $desk['location_id'];
			if ( isset( $locations[ $location ] ) && OperatorLocations::allows( $user, $location ) && OperatorQueues::opens( $user, $desk ) ) {
				// A queue may keep its own hours (#577): each set of queues once.
				$served = Desks::servedQueues( $desk );
				$key    = $location . ':' . implode( ',', $served );
				if ( null === $mine && ! array_key_exists( $key, $closed ) ) {
					$closed[ $key ] = Shift::closedUntil( $location, $now, $served );
				}
				$desks[] = self::desk( $desk, $locations, $user, Shift::dayStart( $now, $location ), $closed[ $key ] ?? null );
			}
		}

		// Today is the working day of the desk's location (#348); without a
		// desk, the calendar date.
		$here    = null === $mine ? 0 : (int) $mine['location_id'];
		$day     = LocationDay::day( $here, $now );
		$since   = Shift::dayStart( $now, $here );
		$pause   = self::pause( $user, $since, $mine );
		$reasons = Settings::pauseReasons();
		if ( null === $mine || ! isset( $locations[ (int) $mine['location_id'] ] ) ) {
			return array(
				'now'           => $now,
				'day'           => $day,
				'desk'          => null,
				'desks'         => $desks,
				'serving'       => null,
				'next'          => null,
				'queue'         => array(),
				'queue_page'    => self::page( 1, 0 ),
				'last'          => null,
				'waiting'       => null,
				'tiers'         => PriorityTiers::shown(),
				'figures'       => null,
				'open_desks'    => 0,
				'rule'          => null,
				'services'      => array(),
				'sectors'       => array(),
				'session_until' => null,
				'pause'         => $pause,
				'reasons'       => $reasons,
				'absent'        => self::absentOff(),
				'close'         => null,
				'released'      => Shift::releasedByClose( $user, $now ),
				'signal'        => null,
				'wake'          => null,
				'terms'         => null,
			);
		}

		$serving  = Tickets::servingAt( (int) $mine['id'] );
		$services = array();
		$where    = array(
			'location_id' => (int) $mine['location_id'],
			'active'      => true,
		);
		$forward  = array();
		foreach ( Services::where( $where, 'position' ) as $service ) {
			$services[]                            = array(
				'id'    => (int) $service['id'],
				'name'  => (string) $service['name'],
				'queue' => (int) $service['queue_id'],
			);
			$forward[ (int) $service['queue_id'] ] = true;
		}
		$forward  = self::sectors( (int) $mine['location_id'], $forward );
		$queues   = Desks::servedQueues( $mine );
		$filter   = array( 'modes' => Desks::modes( (int) $mine['id'] ) );
		$next     = TicketService::next( $mine, $day );
		$last     = Tickets::lastClosedAt( (int) $mine['id'], $day );
		$figures  = Tickets::dayFigures( (int) $mine['location_id'], $day );
		$waiting  = Tickets::waitingFor( $queues, $day, $filter );
		$open     = Desks::where(
			array(
				'location_id' => (int) $mine['location_id'],
				'is_open'     => true,
			)
		);
		$sequence = self::nextPage( $mine, $day, (int) ( $pages['next'] ?? 1 ) );
		// A desk of several queues sees the sector of each ticket (#569).
		$sectors = count( $queues ) > 1;
		return array(
			'now'           => $now,
			'day'           => $day,
			'desk'          => self::desk( $mine, $locations, $user, $since ),
			'desks'         => $desks,
			'serving'       => null === $serving ? null : self::serving( $serving, $sectors ),
			'next'          => null === $next ? null : self::ticket( $next, false, $sectors ),
			'queue'         => self::queue( Tickets::inOrder( $sequence['ids'] ), (int) $mine['location_id'], $sectors ),
			'queue_page'    => $sequence['page'],
			'last'          => null === $last ? null : array(
				'code'        => Codes::shown( $last, $sectors ),
				'absent'      => TicketService::STATUS_ABSENT === $last['status'],
				'called_at'   => $last['called_at'],
				'finished_at' => $last['finished_at'],
			),
			'waiting'       => $waiting,
			'tiers'         => PriorityTiers::shown(),
			'figures'       => array(
				'finished'     => $figures['finished'],
				'absent'       => $figures['absent'],
				'wait_mean'    => $figures['wait_count'] > 0 ? intdiv( $figures['wait_seconds'], $figures['wait_count'] ) : null,
				'service_mean' => $figures['service_count'] > 0 ? intdiv( $figures['service_seconds'], $figures['service_count'] ) : null,
			),
			'open_desks'    => count( $open ),
			'rule'          => self::rule( (int) $mine['location_id'] ),
			'services'      => $services,
			'sectors'       => $forward,
			'session_until' => Session::until( $now ),
			'pause'         => $pause,
			'reasons'       => $reasons,
			'absent'        => self::absent( $mine, $queues, $filter, $user, $now, (int) ( $pages['absent'] ?? 1 ) ),
			'close'         => DayClose::view( $user, $mine, $now ),
			'released'      => false,
			'signal'        => self::signal( (int) $mine['location_id'] ),
			'wake'          => Wake::forConsole( (int) $mine['location_id'], $queues, $user, $now ),
			'terms'         => self::terms( (int) $mine['location_id'] ),
		);
	}

	/**
	 * The close-the-day labels in the location's term (#583).
	 *
	 * @param int $location The desk's location.
	 * @return array<string, string>
	 */
	private static function terms( int $location ): array {
		$terms              = QueueTerm::console( QueueTerm::ofLocation( $location ) );
		$terms['closeNote'] = sprintf( $terms['closeNote'], DayClose::UNDO_SECONDS );
		return $terms;
	}

	/**
	 * The location's change signal for the screen, or null.
	 *
	 * @param int $location The desk's location.
	 * @return array{url: string, heartbeat: int}|null
	 */
	private static function signal( int $location ): ?array {
		$url = Signal::url( $location );
		return null === $url ? null : array(
			'url'       => $url,
			'heartbeat' => self::SIGNAL_HEARTBEAT,
		);
	}

	/**
	 * The ticket being served, with what marking it absent would mean and
	 * whether it may be reclassified.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param bool                 $sectors  Whether the desk serves several queues.
	 * @phpstan-param Ticket $ticket
	 * @return ServingView
	 */
	private static function serving( array $ticket, bool $sectors ): array {
		$block   = CallOrder::returned( $ticket['location_id'] );
		$returns = null === $block ? 0 : (int) ( $block['max_returns'] ?? 1 );
		$left    = max( 0, $returns - $ticket['returns'] );
		return self::ticket( $ticket, true, $sectors ) + array(
			'returns_left'  => $left,
			'final_absence' => $returns > 0 && $ticket['returns'] > 0 && 0 === $left,
			// Whether Reclassify is offered (#514): once, never a booking's.
			'reclassify'    => null === TicketService::reclassifyRefusal( $ticket ),
		);
	}

	/**
	 * The day's absent tickets a desk could serve, as the console lists
	 * them, under its location's mode (#346): none where operators may not
	 * mark absent, listed where they may, and listed with Return where the
	 * call order has a Returned block (#365).
	 *
	 * @param array<string, mixed> $desk   The operator's desk.
	 * @param int[]                $queues The queues it serves.
	 * @param array<string, mixed> $filter Its narrowing, as {@see Tickets::waitingFor()} reads it.
	 * @param int                  $user   The operator.
	 * @param int                  $now    The moment.
	 * @param int                  $page   The page asked for.
	 * @phpstan-param list<int> $queues
	 * @return AbsentView
	 */
	private static function absent( array $desk, array $queues, array $filter, int $user, int $now, int $page ): array {
		$location = Locations::find( (int) $desk['location_id'] );
		if ( null === $location || ! $location['absent_marking'] ) {
			return self::absentOff();
		}
		$block   = CallOrder::returned( (int) $location['id'] );
		$mode    = null === $block ? self::ABSENT_SEE : self::ABSENT_RETURN;
		$returns = null === $block ? 0 : (int) ( $block['max_returns'] ?? 1 );
		$window  = null === $block ? 0 : (int) ( $block['window'] ?? 0 ) * MINUTE_IN_SECONDS;
		$day     = LocationDay::day( (int) $desk['location_id'], $now );
		$full    = (bool) $location['absent_full_names'];
		$places  = array();
		$list    = array();
		$counts  = Tickets::absentCounts( $queues, $day, $filter );
		$shown   = self::page( $page, $counts['total'] );
		foreach ( Tickets::absentList( $queues, $day, $filter, self::PAGE_SIZE, ( $shown['page'] - 1 ) * self::PAGE_SIZE ) as $ticket ) {
			$waiting = TicketService::STATUS_ISSUED === $ticket['status'];
			$refusal = $waiting || self::ABSENT_RETURN !== $mode ? null : TicketService::returnRefusal( $ticket, $desk, $user, $now );
			if ( $waiting && ! isset( $places[ $ticket['queue_id'] ] ) ) {
				$places[ $ticket['queue_id'] ] = Estimate::places( $ticket['location_id'], $ticket['queue_id'], $ticket['day'] );
			}
			$view   = self::ticket( $ticket, $full, count( $queues ) > 1 );
			$list[] = array(
				'id'           => $view['id'],
				'code'         => $view['code'],
				'priority'     => $view['priority'],
				'level'        => $view['level'],
				'level_color'  => $view['level_color'],
				'level_mark'   => $view['level_mark'],
				'name'         => $view['name'],
				'service'      => $view['service'],
				'state'        => $waiting ? 'returned' : 'absent',
				'absent_at'    => $ticket['absent_at'],
				'returns_left' => max( 0, $returns - $ticket['returns'] ),
				'ahead'        => $waiting ? ( $places[ $ticket['queue_id'] ][ $ticket['id'] ] ?? 0 ) : 0,
				'can_return'   => self::ABSENT_RETURN === $mode && ! $waiting && null === $refusal,
				'reason'       => null === $refusal ? '' : $refusal->get_error_message(),
				'return_until' => $waiting || $window <= 0 || null === $ticket['absent_at'] ? null : $ticket['absent_at'] + $window,
			);
		}
		return array(
			'mode'   => $mode,
			'list'   => $list,
			'page'   => $shown,
			'absent' => $counts['absent'],
		);
	}

	/**
	 * The Absent list where operators may not mark absent: none.
	 *
	 * @return AbsentView
	 */
	private static function absentOff(): array {
		return array(
			'mode'   => self::ABSENT_OFF,
			'list'   => array(),
			'page'   => self::page( 1, 0 ),
			'absent' => 0,
		);
	}

	/**
	 * A page of a list of `$total` items: the one asked for, the last past
	 * the end, the first below it (#534).
	 *
	 * @param int $page  The page asked for, from 1.
	 * @param int $total How many items the list holds.
	 * @return PageView
	 */
	private static function page( int $page, int $total ): array {
		$last = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		return array(
			'page'  => min( max( 1, $page ), $last ),
			'total' => $total,
			'size'  => self::PAGE_SIZE,
		);
	}

	/**
	 * The page of the Next list asked for, in the order the desk calls
	 * (#508, #534). The sequence is played only as far as that page, never
	 * the whole queue, and only the page's tickets are read, so only their
	 * names are decrypted. The total is what the desk may call, so a
	 * returned ticket kept for another desk is not counted (#536).
	 *
	 * @param array<string, mixed> $desk The operator's desk.
	 * @param string               $day  The location's day.
	 * @param int                  $page The page asked for.
	 * @return array{ids: list<int>, page: PageView}
	 */
	private static function nextPage( array $desk, string $day, int $page ): array {
		$sequence = CallSequence::forDesk( $desk, $day );
		$shown    = self::page( $page, $sequence->count() );
		$ids      = $sequence->first( $shown['page'] * self::PAGE_SIZE );
		return array(
			'ids'  => array_slice( $ids, ( $shown['page'] - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE ),
			'page' => $shown,
		);
	}

	/**
	 * The waiting tickets as the console lists them. A returned ticket says
	 * where it went back only while the location's order has a Returned
	 * block; without one it is an ordinary ticket again (#365, #367).
	 *
	 * @param array $tickets  The tickets.
	 * @param int   $location The desk's location.
	 * @param bool  $sectors    Whether the desk serves several queues.
	 * @phpstan-param list<Ticket> $tickets
	 * @return list<TicketView>
	 */
	private static function queue( array $tickets, int $location, bool $sectors ): array {
		$returns = null !== CallOrder::returned( $location );
		$list    = array();
		foreach ( $tickets as $ticket ) {
			$view = self::ticket( $ticket, false, $sectors );
			if ( ! $returns ) {
				$view['back'] = null;
			}
			$list[] = $view;
		}
		return $list;
	}

	/**
	 * The operator's pause as the console shows it, or null when they are
	 * not on one.
	 *
	 * @param int                       $user  The operator.
	 * @param int                       $since The start of the day.
	 * @param array<string, mixed>|null $mine  The desk they hold, open or closed.
	 * @return PauseView|null
	 */
	private static function pause( int $user, int $since, ?array $mine ): ?array {
		$open = Pauses::open( $user, $since );
		if ( null === $open ) {
			if ( null === $mine || $mine['is_open'] ) {
				return null;
			}
			return array(
				'reason' => '',
				'label'  => '',
				'since'  => null,
				'desk'   => (string) $mine['label'],
				'back'   => true,
			);
		}
		$left = Desks::find( $open['desk_id'] );
		return array(
			'reason' => $open['reason'],
			'label'  => $open['reason_label'],
			'since'  => $open['started_at'],
			'desk'   => null === $left ? '' : (string) $left['label'],
			'back'   => null !== $mine && (int) $mine['id'] === $open['desk_id'],
		);
	}

	/**
	 * How the desk's location orders priority tickets against general ones,
	 * the one rule of its call order (#365): `always` (priority first), or
	 * `ratio` with the number of general tickets between two priority ones.
	 *
	 * @param int $location Location id.
	 * @return array{order: string, ratio: int}
	 */
	public static function rule( int $location ): array {
		$rule  = CallOrder::rule( $location );
		$ratio = CallOrder::PRIORITY_RATIO === $rule['priority'];
		return array(
			'order' => $rule['priority'],
			'ratio' => $ratio ? $rule['ratio'] : 0,
		);
	}

	/**
	 * A desk as the console lists it; `taken` when another operator opened it
	 * today and has not closed it, `closed` when its location is closed to
	 * someone sitting down (#245), with `reopens` in words. The operator's own
	 * desk is never closed to them.
	 *
	 * @param array<string, mixed> $desk      The desk.
	 * @param array<int, string>   $locations Active location names by id.
	 * @param int                  $user      The operator.
	 * @param int                  $since     The start of the day.
	 * @param string|null          $reopens   {@see Shift::closedUntil()} for its location.
	 * @return DeskView
	 */
	private static function desk( array $desk, array $locations, int $user, int $since, ?string $reopens = null ): array {
		$mine = $desk['is_open'] && $user === $desk['opened_by'] && (int) $desk['opened_at'] >= $since;
		return array(
			'id'          => (int) $desk['id'],
			'label'       => (string) $desk['label'],
			'location_id' => (int) $desk['location_id'],
			'location'    => $locations[ (int) $desk['location_id'] ] ?? '',
			'open'        => (bool) $desk['is_open'],
			'taken'       => $desk['is_open'] && $user !== $desk['opened_by'] && (int) $desk['opened_at'] >= $since,
			'closed'      => null !== $reopens && ! $mine,
			'reopens'     => $mine ? '' : (string) $reopens,
		);
	}

	/**
	 * The sectors a forward offers, in their order, each with where it is
	 * (#591): the queues of the location with an active service, only
	 * where more than one has; none elsewhere, where the forward is a plain
	 * list of services.
	 *
	 * @param int              $location Location id.
	 * @param array<int, true> $active   The queues with an active service.
	 * @return list<array{id: int, name: string, place: string}>
	 */
	private static function sectors( int $location, array $active ): array {
		if ( count( $active ) < 2 ) {
			return array();
		}
		$sectors = array();
		foreach ( Queues::where( array( 'location_id' => $location ), 'position' ) as $queue ) {
			if ( isset( $active[ (int) $queue['id'] ] ) ) {
				$sectors[] = array(
					'id'    => (int) $queue['id'],
					'name'  => (string) $queue['name'],
					'place' => (string) $queue['place'],
				);
			}
		}
		return $sectors;
	}

	/**
	 * A ticket as the operator sees it.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param bool                 $full   Whether to show the whole name: the
	 *                                     ticket being served only.
	 * @param bool                 $sectors  Whether the desk serves several
	 *                                     queues, so the code shows its sector
	 *                                     ({@see Codes::shown()}, #569).
	 * @phpstan-param Ticket $ticket
	 * @return TicketView
	 */
	public static function ticket( array $ticket, bool $full = false, bool $sectors = false ): array {
		$service = Services::find( $ticket['service_id'] );
		$name    = '' === $ticket['name_encrypted'] ? null : Encryption::decrypt( $ticket['name_encrypted'] );
		$level   = TicketService::TYPE_PRIORITY === $ticket['type'] ? PriorityTiers::resolve( $ticket['tier'] ) : null;
		return array(
			'id'           => $ticket['id'],
			'code'         => Codes::shown( $ticket, $sectors ),
			'priority'     => null !== $level,
			// The level's name and colour (#504), '' for a general ticket.
			'level'        => null === $level ? '' : $level['name'],
			'level_color'  => null === $level ? '' : $level['color'],
			// The one mark the level wears: "80+", or '' for the icon.
			'level_mark'   => null === $level ? '' : PriorityTiers::mark( $level ),
			// The level's id, so Reclassify leaves the current kind out (#514).
			'tier'         => null === $level ? '' : $level['id'],
			'name'         => null === $name ? '' : ( $full ? $name : Names::abbreviate( $name ) ),
			'service'      => null === $service ? '' : (string) $service['name'],
			'forwarded'    => null !== $ticket['forwarded_from'],
			// Marked in the operator's queue while it waits again (#514).
			'reclassified' => $ticket['reclassified'],
			// A carried ticket (#349) waits from the opening of the day it
			// is served on, not from its issue a day earlier.
			'issued_at'    => $ticket['carried_at'] ?? $ticket['issued_at'],
			'called_at'    => $ticket['called_at'],
			'recalled_at'  => $ticket['recalled_at'],
			'carried'      => null !== $ticket['carried_from'],
			// The place a returned ticket took when it came back (#367): behind
			// the tickets its return found ahead of it.
			'back'         => null === $ticket['returned_at'] ? null : count( array_filter( explode( ',', (string) $ticket['return_behind'] ) ) ) + 1,
		);
	}
}
