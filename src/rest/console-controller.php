<?php
/**
 * REST routes for the operator's console.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Console\Session;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Follow\Page as FollowPage;
use WaitCast\Issuer\Issuer;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The routes a signed-in operator's console calls (#20).
 *
 * They go through WordPress's cookie authentication, which treats a request
 * without the REST nonce as a visitor's, and every one requires
 * {@see Roles::CALL}. An action acts only at the operator's own desk
 * ({@see Shift}); a ticket action names the ticket, so a screen that is a
 * moment behind cannot finish the next one by mistake. Every route answers
 * the console's whole state ({@see State}), never cached.
 */
final class ConsoleController {

	/**
	 * The request parameter that names each list's page (#534).
	 */
	private const PAGES = array(
		'next'   => 'next_page',
		'absent' => 'absent_page',
	);

	/**
	 * The pages the request being answered asked for.
	 *
	 * @var array<string, int>
	 */
	private static array $pages = array();

	/**
	 * Hook the routes on `rest_api_init`, where WordPress expects them;
	 * default priority.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		$ticket = array(
			'ticket' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		// The queue whose day a close or an undo is about, 0 for the location's (#579).
		$scope  = array(
			'queue' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
		);
		$routes = array(
			''            => array( WP_REST_Server::READABLE, 'state', array() ),
			'/desk'       => array(
				WP_REST_Server::CREATABLE,
				'choose',
				array(
					'desk' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'app'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			'/pause'      => array(
				WP_REST_Server::CREATABLE,
				'pause',
				array(
					'reason' => array(
						'type'      => 'string',
						'maxLength' => 20,
						'required'  => true,
					),
				),
			),
			'/resume'     => array( WP_REST_Server::CREATABLE, 'resume', array() ),
			'/release'    => array( WP_REST_Server::CREATABLE, 'release', array() ),
			'/call'       => array( WP_REST_Server::CREATABLE, 'call', array() ),
			'/recall'     => array( WP_REST_Server::CREATABLE, 'recall', $ticket ),
			'/finish'     => array( WP_REST_Server::CREATABLE, 'finish', $ticket ),
			'/absent'     => array( WP_REST_Server::CREATABLE, 'absent', $ticket ),
			'/return'     => array( WP_REST_Server::CREATABLE, 'giveBack', $ticket ),
			'/forward'    => array(
				WP_REST_Server::CREATABLE,
				'forward',
				$ticket + array(
					'service' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					// One of the forward reasons' ids (#741), or none.
					'reason'  => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9]{0,20}$',
						'default' => '',
					),
				),
			),
			'/reclassify' => array(
				WP_REST_Server::CREATABLE,
				'reclassify',
				$ticket + array(
					'type' => array(
						'type'     => 'string',
						'enum'     => array( TicketService::TYPE_GENERAL, TicketService::TYPE_PRIORITY ),
						'required' => true,
					),
					'tier' => array(
						'type'      => 'string',
						'maxLength' => 10,
						'default'   => '',
					),
				),
			),
			'/close'      => array(
				WP_REST_Server::CREATABLE,
				'close',
				$scope + array(
					'mode' => array(
						'type'    => 'string',
						'enum'    => array( '', Locations::LEFTOVER_DISCARD, Locations::LEFTOVER_CARRY ),
						'default' => '',
					),
				),
			),
			'/close/undo' => array( WP_REST_Server::CREATABLE, 'undoClose', $scope ),
			'/tickets'    => array(
				WP_REST_Server::CREATABLE,
				'issue',
				array(
					'service' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'type'    => array(
						'type'     => 'string',
						'enum'     => array( TicketService::TYPE_GENERAL, TicketService::TYPE_PRIORITY ),
						'required' => true,
					),
					'name'    => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
					'tier'    => array(
						'type'      => 'string',
						'maxLength' => 10,
						'default'   => '',
					),
				),
			),
		);
		// Every answer is the console's state, so every route takes the page
		// each list shows (#534): an action never sends the operator back to
		// the first page.
		$pages = array();
		foreach ( self::PAGES as $list => $param ) {
			$pages[ $param ] = array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			);
		}
		foreach ( $routes as $path => $route ) {
			$method = $route[1];
			register_rest_route(
				DevicesController::NAMESPACE,
				'/console' . $path,
				array(
					'methods'             => $route[0],
					'callback'            => static function ( WP_REST_Request $request ) use ( $method ): WP_REST_Response|WP_Error {
						self::$pages = array();
						foreach ( self::PAGES as $list => $param ) {
							self::$pages[ $list ] = (int) $request[ $param ];
						}
						return call_user_func( array( self::class, $method ), $request );
					},
					'permission_callback' => array( self::class, 'canCall' ),
					'args'                => $route[2] + $pages,
				)
			);
		}
	}

	/**
	 * Whether the current user may work at a console.
	 */
	public static function canCall(): bool {
		return current_user_can( Roles::CALL );
	}

	/**
	 * The console's state.
	 */
	public static function state(): WP_REST_Response|WP_Error {
		return self::answer();
	}

	/**
	 * Choose the desk for the rest of the day. The sign-in lasts until the
	 * end of the day too, unless the console runs in the installed app,
	 * whose own rule keeps it (`app`, or a session the app opened).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function choose( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user   = get_current_user_id();
		$now    = time();
		$chosen = Shift::choose( $user, (int) $request['desk'], $now );
		if ( ! is_wp_error( $chosen ) && ! $request['app'] ) {
			Session::keep( $user, $now, (int) $chosen['location_id'] );
		}
		return self::answer( $chosen );
	}

	/**
	 * Pause for one of the listed reasons; the desk is free meanwhile (#202).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function pause( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( Shift::pause( get_current_user_id(), time(), (string) $request->get_param( 'reason' ) ) );
	}

	/**
	 * End the pause, back at the desk while nobody took it.
	 */
	public static function resume(): WP_REST_Response|WP_Error {
		return self::answer( Shift::resume( get_current_user_id(), time() ) );
	}

	/**
	 * Leave the desk: the end of the shift.
	 */
	public static function release(): WP_REST_Response|WP_Error {
		return self::answer( Shift::release( get_current_user_id(), time() ) );
	}

	/**
	 * Call the next ticket. Nothing waiting is not an error: the state says so.
	 */
	public static function call(): WP_REST_Response|WP_Error {
		$user = get_current_user_id();
		$now  = time();
		$desk = Shift::held( $user, $now );
		if ( $desk instanceof WP_Error ) {
			return $desk;
		}
		return self::answer( TicketService::callNext( (int) $desk['id'], $user, $now ) );
	}

	/**
	 * Call the ticket being served again.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function recall( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::atDesk( static fn ( int $desk ) => TicketService::recall( (int) $request['ticket'], $desk ) );
	}

	/**
	 * Finish the ticket being served.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function finish( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::atDesk( static fn ( int $desk ) => TicketService::finish( (int) $request['ticket'], $desk ) );
	}

	/**
	 * Mark absent the ticket being served.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function absent( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::atDesk( static fn ( int $desk ) => TicketService::absent( (int) $request['ticket'], $desk ) );
	}

	/**
	 * Return a ticket marked absent today to its queue, from the operator's
	 * desk, where the location allows it (#346). The service checks the
	 * location's mode, the returns left, the time window, the hours and that
	 * the desk serves the ticket.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function giveBack( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user = get_current_user_id();
		return self::atDesk( static fn ( int $desk ) => TicketService::returnToQueue( (int) $request['ticket'], $desk, $user ) );
	}

	/**
	 * Send the ticket being served to another service.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function forward( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::atDesk( static fn ( int $desk ) => TicketService::forward( (int) $request['ticket'], $desk, (int) $request['service'], null, (string) $request['reason'] ) );
	}

	/**
	 * Give the ticket being served another kind (#514).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function reclassify( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::atDesk( static fn ( int $desk ) => TicketService::reclassify( (int) $request['ticket'], $desk, (string) $request['type'], (string) $request['tier'] ) );
	}

	/**
	 * Close a day from the operator's desk (#349, #579): `queue` names the
	 * queue whose day closes, 0 the location's, a manager's alone; `mode`
	 * says what becomes of the tickets still waiting, the default when
	 * empty. Nothing moves until the Undo window ends ({@see DayClose}).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function close( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( DayClose::close( get_current_user_id(), (string) $request['mode'], time(), (int) $request['queue'] ) );
	}

	/**
	 * Undo a close while its window lasts: its closer, or a manager (#349);
	 * `queue` names a queue's close, 0 the location's (#579).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function undoClose( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::answer( DayClose::undo( get_current_user_id(), time(), (int) $request['queue'] ) );
	}

	/**
	 * Issue a ticket from the console, for whoever cannot use the issuer. It
	 * must be a service of the operator's location, and the name a full name
	 * under the issuer's rule (#204).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function issue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$now  = time();
		$desk = Shift::held( get_current_user_id(), $now );
		if ( $desk instanceof WP_Error ) {
			return $desk;
		}
		$service = Services::find( (int) $request['service'] );
		if ( null === $service || $service['location_id'] !== $desk['location_id'] ) {
			return self::refused( new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 409 ) ) );
		}
		if ( ! Issuer::fullName( (string) $request['name'] ) ) {
			return new WP_Error( 'waitcast_name_invalid', __( 'Type the person\'s full name, with at least a first and a last name.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$refused = PriorityTiers::refuses( (string) $request['tier'] );
		if ( null !== $refused ) {
			return $refused;
		}
		$issued = TicketService::issue( (int) $service['id'], (string) $request['type'], (string) $request['name'], TicketService::SOURCE_CONSOLE, array( 'tier' => (string) $request['tier'] ), $now );
		if ( $issued instanceof WP_Error ) {
			return self::refused( $issued );
		}
		return new WP_REST_Response(
			State::forUser( get_current_user_id(), $now, self::$pages ) + array(
				'issued' => array(
					'code'   => Codes::shown( $issued['ticket'], false ),
					'follow' => FollowPage::url( $issued['token'] ),
				),
			),
			201,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * Run a ticket action at the operator's desk.
	 *
	 * @param callable(int): (array<string, mixed>|WP_Error) $action The action, given the desk id.
	 */
	private static function atDesk( callable $action ): WP_REST_Response|WP_Error {
		$desk = Shift::held( get_current_user_id(), time() );
		if ( $desk instanceof WP_Error ) {
			return $desk;
		}
		return self::answer( $action( (int) $desk['id'] ) );
	}

	/**
	 * The state after an action, or the action's error.
	 *
	 * @param mixed $result What the action returned.
	 */
	private static function answer( mixed $result = null ): WP_REST_Response|WP_Error {
		if ( $result instanceof WP_Error ) {
			return self::refused( $result );
		}
		$user = get_current_user_id();
		$now  = time();
		$desk = Shift::desk( $user, $now );
		if ( null !== $desk ) {
			// The console answered; Devices shows it online from this (#336).
			Desks::seen( (int) $desk['id'], $user, $now );
		}
		return new WP_REST_Response( State::forUser( $user, $now, self::$pages ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * An error with a status: the one it carries, or 409, since a refused
	 * action is the queue's state disagreeing with the screen's.
	 *
	 * @param WP_Error $error The error.
	 */
	private static function refused( WP_Error $error ): WP_Error {
		return Errors::withStatus( $error, 409 );
	}
}
