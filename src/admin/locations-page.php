<?php
/**
 * WaitCast → Locations.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Color;
use WaitCast\Console\OperatorLocations;
use WaitCast\Console\OperatorQueues;
use WaitCast\Issuer\PaperHeader;
use WaitCast\Issuer\PaperNotes;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Push\TicketAlerts;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\DayClose;
use WaitCast\Rest\DevicesController;
use WP_Error;

/**
 * The locations and, per location, its general settings, opening hours and
 * closed days (#44), its own call order ({@see CallOrderPage::saveLocation()},
 * #367), queues, services and desks ({@see LocationStructure}, #46), as #1's "Admin · Local" mockup lays them out: a list, then an edit
 * page with tabs. The list also holds the holidays that close every location
 * ({@see Holidays}, #200), read-only while Free Form Certificate keeps them.
 *
 * Printed on the server with no script. Every form posts back to this screen
 * and is handled on its `load-` hook, before any output: a success redirects
 * (post/redirect/get), so a reload never posts twice; a refusal renders the
 * form again with what was typed and the reason beside the field. Each form
 * checks {@see Roles::MANAGE_LOCATIONS} and the screen's nonce.
 *
 * @phpstan-type Errors array<string, string>
 */
final class LocationsPage {

	public const CAPABILITY = Roles::MANAGE_LOCATIONS;

	/**
	 * The nonce action every form of the screen carries.
	 */
	public const NONCE = 'waitcast_locations';

	public const TAB_GENERAL = 'general';
	public const TAB_HOURS   = 'hours';
	public const TAB_QUEUES  = 'queues';
	public const TAB_DESKS   = 'desks';
	public const TAB_CALL    = 'call-order';
	public const TAB_SHEET   = 'sheet';
	public const TABS        = array( self::TAB_GENERAL, self::TAB_HOURS, self::TAB_QUEUES, self::TAB_DESKS, self::TAB_CALL, self::TAB_SHEET );

	/**
	 * The forms of the list that belong to no location.
	 */
	public const LIST_ACTIONS = array( 'add_location', 'add_holiday', 'delete_holiday', LocationTransfer::PREVIEW, LocationTransfer::CREATE );

	/**
	 * Free Form Certificate's screen that keeps its global holidays.
	 */
	public const FFC_HOLIDAYS_PAGE = 'admin.php?page=ffc-scheduling-settings&tab=general';

	/**
	 * The time a weekday offers when it opens for the first time.
	 */
	public const DEFAULT_HOURS = array(
		'opens'      => '08:00',
		'last_issue' => '16:30',
		'closes'     => '17:00',
	);

	/**
	 * What a refused form said, field => reason, for this request only.
	 *
	 * @var array<string, string>
	 */
	private static array $errors = array();

	/**
	 * What a refused form posted, so the screen shows it again.
	 *
	 * @var array<string, mixed>
	 */
	private static array $old = array();

	/**
	 * A location's scripts, on its tabs only: the Weather card's place search
	 * (#225), the ↑ / ↓ of its queues, services and desks (#340), which
	 * save through the REST route with the REST nonce, and the sample card of
	 * a service's card colour (#345). {@see Menu::enqueue()}
	 * calls it on this section.
	 */
	public static function enqueue(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which page is open; nothing is written.
		if ( '' === sanitize_key( (string) wp_unslash( $_GET['location'] ?? '' ) ) ) {
			return;
		}
		AdminRest::registerScript();
		Color::registerScript();
		wp_enqueue_script( 'waitcast-admin-weather', Plugin::asset( 'js/admin-weather.js' ), array( AdminRest::SCRIPT ), Plugin::assetVersion( 'js/admin-weather.js' ), true );
		wp_enqueue_script( 'waitcast-admin-order', Plugin::asset( 'js/admin-order.js' ), array( AdminRest::SCRIPT ), Plugin::assetVersion( 'js/admin-order.js' ), true );
		wp_enqueue_script( 'waitcast-admin-card-color', Plugin::asset( 'js/admin-card-color.js' ), array( Color::SCRIPT ), Plugin::assetVersion( 'js/admin-card-color.js' ), true );
		wp_enqueue_script( 'waitcast-admin-toggle', Plugin::asset( 'js/admin-toggle.js' ), array(), Plugin::assetVersion( 'js/admin-toggle.js' ), true );
		wp_enqueue_script( 'waitcast-admin-rows', Plugin::asset( 'js/admin-rows.js' ), array(), Plugin::assetVersion( 'js/admin-rows.js' ), true );
		wp_enqueue_script( 'waitcast-admin-transfer', Plugin::asset( 'js/admin-transfer.js' ), array(), Plugin::assetVersion( 'js/admin-transfer.js' ), true );
		wp_enqueue_script( 'waitcast-admin-desks', Plugin::asset( 'js/admin-desks.js' ), array(), Plugin::assetVersion( 'js/admin-desks.js' ), true );
		wp_localize_script(
			'waitcast-admin-order',
			'waitcastOrder',
			array(
				'url'    => rest_url( DevicesController::NAMESPACE . '/locations/' ),
				'nonce'  => wp_create_nonce( 'wp_rest' ),
				'saved'  => __( 'Order saved.', 'waitcast' ),
				'failed' => __( 'The order could not be saved. Reload the page and try again.', 'waitcast' ),
			)
		);
	}

	/**
	 * Handle a posted form: redirect on success, or keep the errors for
	 * {@see render()}.
	 */
	public static function handle(): void {
		if ( 'POST' !== sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
			return;
		}
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- process() checks the capability and the nonce before anything else.
		// An imported file reaches process() as text; nothing is kept on disk (#742).
		if ( isset( $_FILES[ LocationTransfer::FIELD ] ) && is_array( $_FILES[ LocationTransfer::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only into the post process() checks.
			$post[ LocationTransfer::FIELD ] = LocationTransfer::uploaded( $_FILES[ LocationTransfer::FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload's temporary path, checked by is_uploaded_file(); the text is checked whole by LocationFile::read().
		}
		$redirect = self::process( $post );
		$download = LocationTransfer::download();
		if ( null !== $download ) {
			LocationTransfer::send( $download );
		}
		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Run a posted form. The capability and the nonce are checked first; a
	 * failure of either ends the request.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( array $post ): ?string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage locations.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		self::$errors = array();
		self::$old    = $post;

		$location = self::int( $post['location'] ?? 0 );
		$action   = is_string( $post['waitcast_action'] ?? null ) ? $post['waitcast_action'] : '';
		if ( ! in_array( $action, self::LIST_ACTIONS, true ) && null === Locations::find( $location ) ) {
			self::$errors['form'] = __( 'This location no longer exists.', 'waitcast' );
			return null;
		}

		if ( in_array( $action, LocationTransfer::ACTIONS, true ) ) {
			return LocationTransfer::process( $action, $location, $post, self::$errors );
		}
		if ( in_array( $action, LocationStructure::ACTIONS, true ) ) {
			return LocationStructure::process( $action, $location, $post, self::$errors );
		}
		return match ( $action ) {
			CallOrderPage::LOCATION_ACTION => self::saveCallOrder( $location, $post ),
			'add_location'    => self::addLocation( $post ),
			'save_general'    => self::saveGeneral( $location, $post ),
			'delete_location' => self::deleteLocation( $location ),
			'save_hours'      => self::saveHours( $location, $post ),
			'add_closure'     => self::addClosure( $location, $post ),
			'delete_closure'  => self::deleteClosure( $location, $post ),
			'add_holiday'     => self::addHoliday( $post ),
			'delete_holiday'  => self::deleteHoliday( $post ),
			'close_day'       => self::closeDay( $location, $post ),
			'undo_close'      => self::undoClose( $location, $post ),
			default           => null,
		};
	}

	/**
	 * Print the list, or a location's edit page.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage locations.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which page and tab to show, and the message of a redirect; nothing is written.
		$id     = self::int( sanitize_key( (string) wp_unslash( $_GET['location'] ?? '' ) ) );
		$tab    = sanitize_key( (string) ( $_GET['tab'] ?? self::TAB_GENERAL ) );
		$done   = sanitize_key( (string) ( $_GET['done'] ?? '' ) );
		$kept   = ! empty( $_GET['kept'] );
		$errors = self::$errors;
		$old    = self::$old;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$notice = self::notice( $done, $id );
		if ( $kept && ! isset( $errors['form'] ) ) {
			$errors['form'] = __( 'A value out of its range kept its saved setting. Check the order below.', 'waitcast' );
		}

		if ( 0 === $id ) {
			$locations = self::summaries();
			$holidays  = self::holidays();
			$preview   = LocationTransfer::shown();
			require Plugin::dir() . 'templates/admin/locations.php';
			return;
		}
		$location = Locations::find( $id );
		if ( null === $location ) {
			$notice    = '';
			$errors    = array( 'form' => __( 'This location no longer exists.', 'waitcast' ) );
			$locations = self::summaries();
			$holidays  = self::holidays();
			$preview   = null;
			require Plugin::dir() . 'templates/admin/locations.php';
			return;
		}
		$tab      = in_array( $tab, self::TABS, true ) ? $tab : self::TAB_GENERAL;
		$weekdays = self::weekdays();
		$hours    = self::hours( $id, $old );
		$closures = self::upcomingClosures( $id );
		// A close whose Undo window passed settles before the card reads it.
		DayClose::settleDue( time(), $id );
		$now       = self::now( $id, time() );
		$closing   = self::closing( $id, get_current_user_id(), time() );
		$queues    = LocationStructure::queues( $id, $old );
		$desks     = LocationStructure::desks( $id, $old, time() );
		$operators = OperatorLocations::forLocation( $id );
		// What the operators' queue limits leave uncovered (#363), on the tabs that set them.
		$queue_notices = in_array( $tab, array( self::TAB_QUEUES, self::TAB_DESKS ), true ) ? LocationStructure::queueNotices( $id ) : array();
		// Who serves each queue (#575), on the Queues tab only; the managers and administrators allowed here serve every queue, shown fixed (#621).
		$queue_operators = array();
		$queue_fixed     = array();
		if ( self::TAB_QUEUES === $tab ) {
			foreach ( LocationStructure::limitable( $id ) as $user => $name ) {
				$queue_operators[ $user ] = array(
					'name'   => $name,
					'queues' => OperatorQueues::stored( $user, $id ),
				);
			}
			foreach ( OperatorLocations::servingAll( $id ) as $user => $name ) {
				$queue_fixed[ $user ] = array(
					'name' => $name,
					'role' => self::roleBadge( $user ),
				);
			}
		}
		// Whether a desk's First changes anything here (#581), on the Desks tab only.
		$desk_block = self::TAB_DESKS !== $tab || isset( CallOrder::forLocation( $id )[ CallOrder::DESK_SERVICE ] );
		$calendars  = LocationStructure::calendars( $queues );
		// Why a linked calendar does not show on the issuers (#436), on the Queues tab only.
		$calendar_notices = self::TAB_QUEUES === $tab ? LocationStructure::calendarNotices( $id, $queues ) : array();
		// A location's call order (#367), on its Call order tab only (#564).
		$call_order = self::TAB_CALL === $tab ? CallOrderPage::locationView( $id, $old ) : null;
		// What the order in force does with the day's leftovers and with an absent ticket (#564), on the tabs that show them.
		$order_notes = in_array( $tab, array( self::TAB_HOURS, self::TAB_CALL ), true ) ? CallOrderPage::locationNotes( $id ) : null;
		require Plugin::dir() . 'templates/admin/location.php';
	}

	/**
	 * The badge of an operator who serves every queue (#621): Administrator
	 * for a WordPress administrator, Manager for anyone else who manages
	 * locations, and nothing for a limited operator.
	 *
	 * @param int $user The account.
	 * @return string The translated badge, or ''.
	 */
	public static function roleBadge( int $user ): string {
		if ( user_can( $user, 'manage_options' ) ) {
			return __( 'Administrator', 'waitcast' );
		}
		return OperatorQueues::unlimited( $user ) ? __( 'Manager', 'waitcast' ) : '';
	}

	/**
	 * A page of the screen.
	 *
	 * @param int                   $location A location's id, or 0 for the list.
	 * @param string                $tab      The tab.
	 * @param array<string, string> $args    More query arguments.
	 */
	public static function url( int $location = 0, string $tab = '', array $args = array() ): string {
		$query = array();
		if ( $location > 0 ) {
			$query['location'] = $location;
		}
		if ( '' !== $tab ) {
			$query['tab'] = $tab;
		}
		return Menu::url( Menu::LOCATIONS, $query + $args );
	}

	/**
	 * The locations as the list shows them.
	 *
	 * @return list<array{id: int, name: string, active: bool, days: int, services: int, desks: int, closures: int}>
	 */
	public static function summaries(): array {
		$today = (string) wp_date( 'Y-m-d' );
		$rows  = array();
		foreach ( Locations::where( array(), 'name' ) as $location ) {
			$id     = (int) $location['id'];
			$rows[] = array(
				'id'       => $id,
				'name'     => (string) $location['name'],
				'active'   => (bool) $location['active'],
				'days'     => count( OpeningHours::rows( $id ) ),
				'services' => count( Services::where( array( 'location_id' => $id ) ) ),
				'desks'    => count( Desks::where( array( 'location_id' => $id ) ) ),
				'closures' => count( array_filter( Closures::where( array( 'location_id' => $id ) ), static fn( array $row ): bool => (string) $row['day'] >= $today ) ),
			);
		}
		return $rows;
	}

	/**
	 * The weekdays in the site's week order, `date( 'w' )` => name.
	 *
	 * @return array<int, string>
	 */
	public static function weekdays(): array {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week', 0 );
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day          = ( $start + $i ) % 7;
			$days[ $day ] = (string) $wp_locale->get_weekday( $day );
		}
		return $days;
	}

	/**
	 * Each weekday's hours as the form shows them: what was posted when a
	 * save was refused, else what is stored, else closed with the default
	 * times ready.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $old      What a refused form posted.
	 * @return array<int, array{open: bool, opens: string, last_issue: string, closes: string}>
	 */
	public static function hours( int $location, array $old = array() ): array {
		$posted = 'save_hours' === ( $old['waitcast_action'] ?? '' ) && is_array( $old['hours'] ?? null ) ? $old['hours'] : null;
		return self::week( $location, 0, $posted );
	}

	/**
	 * One week of hours as a grid shows them, the location's or a queue's
	 * own (#577): what was posted, else what is stored, else closed with the
	 * default times ready.
	 *
	 * @param int                      $location The location.
	 * @param int                      $queue    A queue of it, 0 for the location's own.
	 * @param array<mixed, mixed>|null $posted   What a refused form posted for this week.
	 * @return array<int, array{open: bool, opens: string, last_issue: string, closes: string}>
	 */
	public static function week( int $location, int $queue, ?array $posted ): array {
		$stored = array();
		foreach ( OpeningHours::rows( $location, $queue ) as $row ) {
			$stored[ (int) $row['weekday'] ] = $row;
		}
		$hours = array();
		for ( $day = 0; $day < 7; $day++ ) {
			if ( null !== $posted ) {
				$input         = is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array();
				$hours[ $day ] = array(
					'open'       => ! empty( $input['open'] ),
					'opens'      => self::text( $input['opens'] ?? '' ),
					'last_issue' => self::text( $input['last_issue'] ?? '' ),
					'closes'     => self::text( $input['closes'] ?? '' ),
				);
				continue;
			}
			$row           = $stored[ $day ] ?? null;
			$hours[ $day ] = array(
				'open'       => null !== $row,
				'opens'      => null !== $row ? substr( (string) $row['opens'], 0, 5 ) : self::DEFAULT_HOURS['opens'],
				'last_issue' => null !== $row ? substr( (string) $row['last_issue'], 0, 5 ) : self::DEFAULT_HOURS['last_issue'],
				'closes'     => null !== $row ? substr( (string) $row['closes'], 0, 5 ) : self::DEFAULT_HOURS['closes'],
			);
		}
		return $hours;
	}

	/**
	 * A location's closed days from today on, in date order.
	 *
	 * @param int $location The location.
	 * @return list<array{id: int, day: string, label: string}>
	 */
	public static function upcomingClosures( int $location ): array {
		$today = (string) wp_date( 'Y-m-d' );
		$rows  = array();
		foreach ( Closures::where( array( 'location_id' => $location ), 'day' ) as $row ) {
			if ( (string) $row['day'] >= $today ) {
				$rows[] = array(
					'id'    => (int) $row['id'],
					'day'   => (string) $row['day'],
					'label' => (string) $row['label'],
				);
			}
		}
		return $rows;
	}

	/**
	 * The holidays as the list shows them: those from today on, where they
	 * come from, and the address of FFC's screen when the list is FFC's.
	 *
	 * @return array{list: list<array{day: string, kind: string, label: string}>, ffc: bool, ffc_url: string}
	 */
	public static function holidays(): array {
		$ffc = Holidays::fromFfc();
		return array(
			'list'    => Holidays::from( (string) wp_date( 'Y-m-d' ) ),
			'ffc'     => $ffc,
			'ffc_url' => $ffc ? admin_url( self::FFC_HOLIDAYS_PAGE ) : '',
		);
	}

	/**
	 * A holiday's kind as the screens name it.
	 *
	 * @param string $kind One of {@see Holidays::KINDS}.
	 */
	public static function holidayKind( string $kind ): string {
		return Holidays::KIND_OPTIONAL === $kind
			? __( 'Optional holiday', 'waitcast' )
			: __( 'Holiday', 'waitcast' );
	}

	/**
	 * Whether a location issues now, and when it next opens if not; with
	 * more than one queue, the same for each of them (#577), because a queue
	 * may keep hours of its own.
	 *
	 * @param int $location The location.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return array{issuing: bool, next: int|null, until: int|null, queues: list<array{name: string, issuing: bool, next: int|null, until: int|null}>}
	 */
	public static function now( int $location, int $now ): array {
		$state  = self::state( $location, $now, null );
		$queues = array();
		$rows   = Queues::where( array( 'location_id' => $location ), 'position' );
		if ( count( $rows ) > 1 ) {
			foreach ( $rows as $row ) {
				$queues[] = array( 'name' => (string) $row['name'] ) + self::state( $location, $now, (int) $row['id'] );
			}
		}
		return $state + array( 'queues' => $queues );
	}

	/**
	 * Whether a location, or one queue of it, issues now: until when, or
	 * when it next opens.
	 *
	 * @param int      $location The location.
	 * @param int      $now      The moment.
	 * @param int|null $queue    A queue, or null for the location.
	 * @return array{issuing: bool, next: int|null, until: int|null}
	 */
	private static function state( int $location, int $now, ?int $queue ): array {
		$issuing = OpeningHours::issuing( $location, $now, $queue );
		return array(
			'issuing' => $issuing,
			'next'    => $issuing ? null : OpeningHours::nextOpening( $location, $now, $queue ),
			'until'   => $issuing ? OpeningHours::issuingUntil( $location, $now, $queue ) : null,
		);
	}

	/**
	 * What the Now card offers to close (#579): the location's day, and each
	 * queue's when it has more than one. A day with no closing time ends at
	 * the turnover and offers nothing; a closed location lists no queue.
	 *
	 * @param int $location The location.
	 * @param int $user     The manager.
	 * @param int $now      The moment.
	 * @return list<array{queue: int, name: string, allowed: bool, why: string, closed: bool, pending: array{mode: string, seconds_left: int}|null, mode: string}>
	 */
	public static function closing( int $location, int $user, int $now ): array {
		$row = Locations::find( $location );
		if ( null === $row || ! (bool) $row['active'] ) {
			return array();
		}
		$rows   = array();
		$shut   = LocationDay::closed( $location, $now );
		$queues = Queues::where( array( 'location_id' => $location ), 'position' );
		$scopes = array( 0 => (string) $row['name'] );
		if ( ! $shut && count( $queues ) > 1 ) {
			foreach ( $queues as $queue ) {
				$scopes[ (int) $queue['id'] ] = (string) $queue['name'];
			}
		}
		$day = LocationDay::day( $location, $now );
		foreach ( $scopes as $queue => $name ) {
			if ( OpeningHours::endless( $location, $queue ) ) {
				continue;
			}
			$pending = DayClose::pending( $location, $queue );
			$closed  = 0 === $queue ? $shut : LocationDay::queueClosedDay( $queue ) === $day;
			$refused = DayClose::refusalAt( $user, $location, $queue, $now );
			$rows[]  = array(
				'queue'   => $queue,
				'name'    => $name,
				'allowed' => null === $refused,
				'why'     => null === $refused ? '' : $refused->get_error_message(),
				'closed'  => $closed && null === $pending,
				'pending' => null === $pending ? null : array(
					'mode'         => $pending['mode'],
					'seconds_left' => max( 0, $pending['at'] + DayClose::UNDO_SECONDS - $now ),
				),
				'mode'    => DayClose::defaultMode( $location, $queue ),
			);
		}
		return $rows;
	}

	/**
	 * Close the location's day, or one queue's, from the Now card (#579).
	 * Only a manager reaches this page, so the close needs no desk.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function closeDay( int $location, array $post ): ?string {
		$closed = DayClose::closeAt( get_current_user_id(), $location, self::int( $post['queue'] ?? 0 ), self::text( $post['mode'] ?? '' ), time() );
		if ( $closed instanceof WP_Error ) {
			self::$errors['close'] = $closed->get_error_message();
			return null;
		}
		return self::url( $location, self::tab( $post ), array( 'done' => 'day-closing' ) );
	}

	/**
	 * Undo a close from the Now card while its window lasts.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function undoClose( int $location, array $post ): ?string {
		$undone = DayClose::undoAt( get_current_user_id(), $location, self::int( $post['queue'] ?? 0 ), time() );
		if ( $undone instanceof WP_Error ) {
			self::$errors['close'] = $undone->get_error_message();
			return null;
		}
		return self::url( $location, self::tab( $post ), array( 'done' => 'day-undone' ) );
	}

	/**
	 * The tab a form of the side column was posted from, to return to it.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function tab( array $post ): string {
		$tab = self::text( $post['tab'] ?? '' );
		return in_array( $tab, self::TABS, true ) ? $tab : self::TAB_GENERAL;
	}

	/**
	 * Add a location with its default queue, then open it.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function addLocation( array $post ): ?string {
		// A new location numbers by sector (#569); the column's default keeps
		// the locations made before it on the service's letter.
		$id = Locations::insert(
			array(
				'name'      => self::text( $post['name'] ?? '' ),
				'code_mode' => Locations::CODE_SECTOR,
			)
		);
		if ( $id instanceof WP_Error ) {
			self::$errors['name'] = __( 'Give the location a name, up to 100 characters.', 'waitcast' );
			return null;
		}
		// #1: by default one queue holds every service of a location.
		Queues::insert(
			array(
				'location_id' => $id,
				'name'        => __( 'Main queue', 'waitcast' ),
			)
		);
		return self::url( $id, self::TAB_GENERAL, array( 'done' => 'added' ) );
	}

	/**
	 * Save a location's name, whether it is active, the header of its
	 * printed tickets (#599) and the place whose weather its panels show
	 * (#225). The end of its day is saved with its
	 * hours, and its absent tickets with its call order (#564).
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function saveGeneral( int $location, array $post ): ?string {
		$saved = Locations::update(
			$location,
			array(
				'name'         => self::text( $post['name'] ?? '' ),
				'active'       => ! empty( $post['active'] ),
				'place'        => self::text( $post['place'] ?? '' ),
				'paper_header' => PaperHeader::normalize( is_string( $post['paper_header'] ?? null ) ? sanitize_textarea_field( $post['paper_header'] ) : '' ),
				'latitude'     => self::coordinate( $post['latitude'] ?? '' ),
				'longitude'    => self::coordinate( $post['longitude'] ?? '' ),
			) + array_map( static fn( string $column ): string => self::text( $post[ $column ] ?? '' ), array_combine( PaperNotes::COLUMNS, PaperNotes::COLUMNS ) )
		);
		if ( $saved instanceof WP_Error ) {
			$data   = $saved->get_error_data();
			$column = is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '';
			if ( 'latitude' === $column ) {
				self::$errors['latitude'] = __( 'Type a latitude between -90 and 90, with a point for the decimals, together with a longitude.', 'waitcast' );
			} elseif ( 'longitude' === $column ) {
				self::$errors['longitude'] = __( 'Type a longitude between -180 and 180, with a point for the decimals, together with a latitude.', 'waitcast' );
			} elseif ( 'place' === $column ) {
				self::$errors['place'] = __( 'Name the place in up to 150 characters.', 'waitcast' );
			} elseif ( in_array( $column, PaperNotes::COLUMNS, true ) ) {
				/* translators: %d: the most characters the line may have. */
				self::$errors[ $column ] = sprintf( __( 'Write the line in up to %d characters.', 'waitcast' ), PaperNotes::MAX );
			} elseif ( 'paper_header' === $column ) {
				/* translators: 1: the most lines, 2: the most characters per line. */
				self::$errors['paper_header'] = sprintf( __( 'Write the paper header in up to %1$d lines of up to %2$d characters.', 'waitcast' ), PaperHeader::LINES, PaperHeader::WIDTH );
			} else {
				self::$errors['name'] = __( 'Give the location a name, up to 100 characters.', 'waitcast' );
			}
			return null;
		}
		return self::url( $location, self::TAB_GENERAL, array( 'done' => 'saved' ) );
	}

	/**
	 * Save a location's absent tickets (#346, #510) together with its call
	 * order, the two cards of its Call order tab (#564), then the order
	 * through {@see CallOrderPage::saveLocation()}. The absent fields are
	 * on/off, so they save whatever the order then refuses.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function saveCallOrder( int $location, array $post ): ?string {
		$fields = self::absentFields( $post ) + self::alertField( $post );
		if ( array() !== $fields ) {
			Locations::update( $location, $fields );
		}
		return CallOrderPage::saveLocation( $location, $post, self::$errors );
	}

	/**
	 * The end of a location's day as its Hours and day tab posted it (#564):
	 * when the day turns over (#348) and who may close it (#349). Saved only
	 * when posted; a refusal sets its field's error.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function saveDayEnd( int $location, array $post ): void {
		$fields = self::turnoverField( $post ) + self::closeFields( $post );
		if ( array() === $fields ) {
			return;
		}
		$saved = Locations::update( $location, $fields );
		if ( $saved instanceof WP_Error ) {
			$data   = $saved->get_error_data();
			$column = is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '';
			if ( 'close_desk_rule' === $column ) {
				self::$errors['close_desk_rule'] = __( 'Choose from which desk an operator may close the day.', 'waitcast' );
			} else {
				self::$errors['day_turnover'] = __( 'Choose a time from 00:00 to 12:00, in steps of 15 minutes.', 'waitcast' );
			}
		}
	}

	/**
	 * Whether operators may mark absent (#346, #365) and whether the Absent
	 * tab shows whole names (#510), as a Call order save posted them, each only
	 * when it was posted; each checkbox posts a hidden 0 before itself, so
	 * unticking it is a real off.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, bool>
	 */
	private static function absentFields( array $post ): array {
		$fields = array();
		foreach ( array( 'absent_marking', 'absent_full_names' ) as $key ) {
			if ( array_key_exists( $key, $post ) ) {
				$fields[ $key ] = '1' === self::text( $post[ $key ] );
			}
		}
		return $fields;
	}

	/**
	 * How many tickets ahead the follow page's push alert fires (#746), as a
	 * Call order save posted it, only when posted and within the range;
	 * anything else keeps the stored value.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, int>
	 */
	private static function alertField( array $post ): array {
		$value = self::text( $post['follow_alert_ahead'] ?? '' );
		if ( 1 !== preg_match( '/^\d{1,2}$/', $value ) || (int) $value < 1 || (int) $value > TicketAlerts::AHEAD_MAX ) {
			return array();
		}
		return array( 'follow_alert_ahead' => (int) $value );
	}

	/**
	 * Closing the day's settings an Hours and day save posted (#349), each only when
	 * it was posted; the checkbox posts a hidden 0 before itself, so
	 * unticking it is a real off.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, bool|string>
	 */
	private static function closeFields( array $post ): array {
		$fields = array();
		if ( array_key_exists( 'close_by_operators', $post ) ) {
			$fields['close_by_operators'] = '1' === self::text( $post['close_by_operators'] );
		}
		if ( array_key_exists( 'close_desk_rule', $post ) ) {
			$fields['close_desk_rule'] = self::text( $post['close_desk_rule'] );
		}
		return $fields;
	}

	/**
	 * The day turnover an Hours and day save posted (#348), only when it was posted,
	 * so a form without it keeps the stored value.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return array<string, string>
	 */
	private static function turnoverField( array $post ): array {
		return array_key_exists( 'day_turnover', $post ) ? array( 'day_turnover' => self::text( $post['day_turnover'] ) ) : array();
	}

	/**
	 * Delete a location with its configuration; its figures stay.
	 *
	 * @param int $location The location.
	 */
	private static function deleteLocation( int $location ): string {
		Locations::delete( $location );
		return self::url( 0, '', array( 'done' => 'deleted' ) );
	}

	/**
	 * Save each weekday: insert or update an open day, delete a closed one,
	 * then the end of the day ({@see self::saveDayEnd()}). A refused day keeps
	 * its error and what was typed; the others are saved.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function saveHours( int $location, array $post ): ?string {
		foreach ( self::saveWeek( $location, 0, is_array( $post['hours'] ?? null ) ? $post['hours'] : array() ) as $day => $error ) {
			self::$errors[ 'hours.' . $day ] = $error;
		}
		self::saveDayEnd( $location, $post );
		return array() === self::$errors ? self::url( $location, self::TAB_HOURS, array( 'done' => 'hours' ) ) : null;
	}

	/**
	 * Save one week of hours, the location's or a queue's own (#577): insert
	 * or update an open day, delete a closed one. A refused day is left as
	 * it was and named in the answer; the others are saved.
	 *
	 * @param int                 $location The location.
	 * @param int                 $queue    A queue of it, 0 for the location's own.
	 * @param array<mixed, mixed> $posted   The week, by weekday.
	 * @return array<int, string> The error of each refused weekday.
	 */
	public static function saveWeek( int $location, int $queue, array $posted ): array {
		$errors = array();
		$stored = array();
		foreach ( OpeningHours::rows( $location, $queue ) as $row ) {
			$stored[ (int) $row['weekday'] ] = (int) $row['id'];
		}
		for ( $day = 0; $day < 7; $day++ ) {
			$input = is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array();
			if ( empty( $input['open'] ) ) {
				if ( isset( $stored[ $day ] ) ) {
					OpeningHours::delete( $stored[ $day ] );
				}
				continue;
			}
			$times = array(
				'opens'      => self::text( $input['opens'] ?? '' ),
				'last_issue' => self::text( $input['last_issue'] ?? '' ),
				'closes'     => self::text( $input['closes'] ?? '' ),
			);
			$saved = isset( $stored[ $day ] )
				? OpeningHours::update( $stored[ $day ], $times )
				: OpeningHours::insert(
					$times + array(
						'location_id' => $location,
						'queue_id'    => $queue,
						'weekday'     => $day,
					)
				);
			if ( $saved instanceof WP_Error ) {
				$errors[ $day ] = self::hoursError( $saved );
			}
		}
		return $errors;
	}

	/**
	 * Add a closed day, refusing a day already closed.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function addClosure( int $location, array $post ): ?string {
		$day = self::text( $post['day'] ?? '' );
		if ( '' !== $day && array() !== Closures::where(
			array(
				'location_id' => $location,
				'day'         => $day,
			)
		) ) {
			self::$errors['day'] = __( 'This day is already closed.', 'waitcast' );
			return null;
		}
		$saved = Closures::insert(
			array(
				'location_id' => $location,
				'day'         => $day,
				'label'       => self::text( $post['label'] ?? '' ),
			)
		);
		if ( $saved instanceof WP_Error ) {
			$data = $saved->get_error_data();
			if ( is_array( $data ) && 'label' === ( $data['column'] ?? '' ) ) {
				self::$errors['label'] = __( 'Use up to 100 characters.', 'waitcast' );
			} else {
				self::$errors['day'] = __( 'Choose a date.', 'waitcast' );
			}
			return null;
		}
		return self::url( $location, self::TAB_HOURS, array( 'done' => 'closure-added' ) );
	}

	/**
	 * Remove a closed day of this location; one of another is left alone.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function deleteClosure( int $location, array $post ): string {
		$closure = Closures::find( self::int( $post['closure'] ?? 0 ) );
		if ( null !== $closure && $location === (int) $closure['location_id'] ) {
			Closures::delete( (int) $closure['id'] );
		}
		return self::url( $location, self::TAB_HOURS, array( 'done' => 'closure-deleted' ) );
	}

	/**
	 * Add a holiday to the plugin's own list.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function addHoliday( array $post ): ?string {
		$saved = Holidays::add(
			self::text( $post['day'] ?? '' ),
			self::text( $post['kind'] ?? '' ),
			self::text( $post['label'] ?? '' )
		);
		if ( $saved instanceof WP_Error ) {
			$data  = $saved->get_error_data();
			$field = is_array( $data ) ? (string) ( $data['field'] ?? 'form' ) : 'form';
			self::$errors[ 'form' === $field ? 'form' : 'holiday.' . $field ] = match ( $saved->get_error_code() ) {
				'waitcast_holidays_ffc'   => __( 'The holidays are kept in Free Form Certificate while it is active.', 'waitcast' ),
				'waitcast_holiday_taken'  => __( 'This day is already a holiday.', 'waitcast' ),
				'waitcast_holiday_kind'   => __( 'Choose a holiday or an optional holiday.', 'waitcast' ),
				'waitcast_holiday_label'  => __( 'Use up to 100 characters.', 'waitcast' ),
				default                   => __( 'Choose a date.', 'waitcast' ),
			};
			return null;
		}
		return self::url( 0, '', array( 'done' => 'holiday-added' ) );
	}

	/**
	 * Remove a holiday from the plugin's own list.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function deleteHoliday( array $post ): ?string {
		if ( Holidays::fromFfc() ) {
			self::$errors['form'] = __( 'The holidays are kept in Free Form Certificate while it is active.', 'waitcast' );
			return null;
		}
		Holidays::remove( self::text( $post['day'] ?? '' ) );
		return self::url( 0, '', array( 'done' => 'holiday-deleted' ) );
	}

	/**
	 * The reason a day's hours were refused, by the field the model named.
	 *
	 * @param WP_Error $error The model's error.
	 */
	private static function hoursError( WP_Error $error ): string {
		$data   = $error->get_error_data();
		$column = is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '';
		return 'last_issue' === $column
			? __( 'The last issue must come after opening and no later than closing.', 'waitcast' )
			: __( 'Use times such as 08:00.', 'waitcast' );
	}

	/**
	 * The message of a redirect, or an empty string.
	 *
	 * @param string $done     The `done` argument.
	 * @param int    $location The location shown, 0 for the list.
	 */
	private static function notice( string $done, int $location ): string {
		return match ( $done ) {
			'added'           => __( 'Location added, with one queue. Set its hours next.', 'waitcast' ),
			'imported'        => __( 'Location created from the file. It has no screens yet: pair its devices, and link again the booking calendars the preview listed.', 'waitcast' ),
			'saved'           => __( 'Location saved.', 'waitcast' ),
			'deleted'         => __( 'Location deleted. Its figures stay in the reports.', 'waitcast' ),
			'hours'           => __( 'Opening hours saved.', 'waitcast' ),
			'closure-added'   => __( 'Closed day added.', 'waitcast' ),
			'closure-deleted' => __( 'Closed day removed.', 'waitcast' ),
			'holiday-added'   => __( 'Holiday added. Every location is closed that day.', 'waitcast' ),
			'holiday-deleted' => __( 'Holiday removed.', 'waitcast' ),
			'queues'          => QueueTerm::text( QueueTerm::ofLocation( $location ), 'saved' ),
			'desks'           => __( 'Desks saved.', 'waitcast' ),
			'day-closing'     => __( 'Day closed. Issuing and calling stopped; you can still undo it for a few seconds.', 'waitcast' ),
			'day-undone'      => __( 'Close undone. The day goes on.', 'waitcast' ),
			default           => CallOrderPage::locationNotice( $done ),
		};
	}

	/**
	 * A posted text, trimmed, or an empty string.
	 *
	 * @param mixed $value The input.
	 */
	public static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}

	/**
	 * A coordinate as typed, with a comma read as the decimal point.
	 *
	 * @param mixed $value The posted value.
	 */
	public static function coordinate( mixed $value ): string {
		return str_replace( ',', '.', self::text( $value ) );
	}

	/**
	 * A positive id, or 0.
	 *
	 * @param mixed $value The input.
	 */
	public static function int( mixed $value ): int {
		return is_scalar( $value ) && 1 === preg_match( '/^\d{1,19}$/', (string) $value ) ? (int) $value : 0;
	}
}
