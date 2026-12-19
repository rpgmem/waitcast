<?php
/**
 * REST routes for the issuer.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Capture;
use WaitCast\Access\Lookup;
use WaitCast\Issuer\Booking;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\PrintTest;
use WaitCast\Model\Devices;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The routes a paired issuer calls: what it may issue, issue one, read a
 * booking's code and, where its mode books (#305), book a later day.
 *
 * Both carry the device's token, checked in the callback like every device
 * route ({@see DevicesController::device()}), and answer only a device of
 * the issuer kind. Neither may be cached: one names the wait of the moment,
 * the other a ticket.
 *
 * @phpstan-import-type Device from Devices
 */
final class IssuerController {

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
		$capture = self::captureArgs();
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'state' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/tickets',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'issue' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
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
						'required'  => true,
					),
					'tier'    => array(
						'type'      => 'string',
						'maxLength' => 10,
						'default'   => '',
					),
				) + $capture,
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/access',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'access' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				// The name may be left out for a visitor the CPF or RF finds (#379).
				'args'                => array(
					'name' => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
				) + $capture,
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/access/lookup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'lookup' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'document' => array(
						'type'      => 'string',
						'maxLength' => 40,
						'required'  => true,
					),
				),
			)
		);
		$code = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 500,
			'required'  => true,
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/printer/setup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'printerSetup' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'code' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 12,
						'required'  => true,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/printer/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'printerTest' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'request' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 32,
						'required'  => true,
					),
					'result'  => array(
						'type'     => 'string',
						'enum'     => PrintTest::RESULTS,
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/booking',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'booking' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array( 'code' => $code ),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/booking/ticket',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'issueBooking' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'code'    => $code,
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
				) + $capture,
			)
		);

		$calendar = array(
			'type'      => 'string',
			'minLength' => 3,
			'maxLength' => 62,
			'required'  => true,
		);
		$day      = array(
			'type'     => 'string',
			'pattern'  => '^\\d{4}-\\d{2}-\\d{2}$',
			'required' => true,
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/book',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'calendars' ),
					// The device's token is checked in the callback.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'book' ),
					// The device's token is checked in the callback.
					'permission_callback' => '__return_true',
					'args'                => array(
						'calendar' => $calendar,
						'day'      => $day,
						'slot'     => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 40,
							'required'  => true,
						),
						'name'     => array(
							'type'      => 'string',
							'maxLength' => 200,
							'required'  => true,
						),
						'email'    => array(
							'type'      => 'string',
							'maxLength' => 200,
							'required'  => true,
						),
						'document' => array(
							'type'      => 'string',
							'maxLength' => 20,
							'required'  => true,
						),
						'consent'  => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/book/days',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'days' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array( 'calendar' => $calendar ),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/issuer/book/slots',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'slots' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'calendar' => $calendar,
					'day'      => $day,
				),
			)
		);
	}

	/**
	 * What the issuer shows now.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function state( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		// A close past its Undo window is applied before anything is read (#349).
		DayClose::settleDue( time(), $auth['device']['location_id'] );
		return DevicesController::withNext( self::private( Issuer::state( $auth['device'], time() ) ), $auth['next'] );
	}

	/**
	 * Issue a ticket.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function issue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$ticket = Issuer::issue( $auth['device'], (int) $request['service'], (string) $request['type'], (string) $request['name'], time(), self::capture( $request ), (string) $request['tier'] );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return DevicesController::withNext( self::private( $ticket, 201 ), $auth['next'] );
	}

	/**
	 * Record an entry with no ticket, at an issuer that records access (#377).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function access( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$input         = self::capture( $request );
		$input['name'] = (string) $request['name'];
		$recorded      = Issuer::recordAccess( $auth['device'], $input, time() );
		if ( $recorded instanceof WP_Error ) {
			return $recorded;
		}
		return DevicesController::withNext( self::private( $recorded, 201 ), $auth['next'] );
	}

	/**
	 * Spend the setup code typed on the issuer, which opens its printer
	 * panel (#599). A POST, so the code stays out of the address; the code
	 * is checked and spent by {@see Printing::claim()}.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function printerSetup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$claimed = Printing::claim( (int) $auth['device']['id'], trim( (string) $request['code'] ), time() );
		if ( $claimed instanceof WP_Error ) {
			return $claimed;
		}
		return DevicesController::withNext( self::private( array( 'ok' => true ) ), $auth['next'] );
	}

	/**
	 * What the issuer did with a test print asked from Devices (#605).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function printerTest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$kept = PrintTest::report( (int) $auth['device']['id'], (string) $request['request'], (string) $request['result'], time() );
		if ( $kept instanceof WP_Error ) {
			return $kept;
		}
		return DevicesController::withNext( self::private( array( 'ok' => true ) ), $auth['next'] );
	}

	/**
	 * Find a recurring visitor by the CPF or RF (#379). A POST, so the
	 * document stays out of the address and every log that keeps one.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function lookup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$found = Lookup::find( $auth['device'], (string) $request['document'], time() );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		return DevicesController::withNext( self::private( $found ), $auth['next'] );
	}

	/**
	 * Read a booking's code (#56). A POST, so the code stays out of the
	 * address and every log that keeps one.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function booking( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$booking = Issuer::booking( $auth['device'], (string) $request['code'], time() );
		if ( $booking instanceof WP_Error ) {
			return $booking;
		}
		return DevicesController::withNext( self::private( $booking ), $auth['next'] );
	}

	/**
	 * Issue the ticket of a booking.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function issueBooking( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$ticket = Issuer::issueBooking( $auth['device'], (string) $request['code'], (int) $request['service'], (string) $request['type'], time(), self::capture( $request ) );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return DevicesController::withNext( self::private( $ticket, 201 ), $auth['next'] );
	}

	/**
	 * The calendars this issuer books, with their terms (#305).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function calendars( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		return self::answer( Booking::calendars( $auth['device'] ), $auth['next'] );
	}

	/**
	 * A calendar's days with free places, from tomorrow.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function days( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		return self::answer( Booking::days( $auth['device'], (string) $request['calendar'], time() ), $auth['next'] );
	}

	/**
	 * A day's free slots.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function slots( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		return self::answer( Booking::slots( $auth['device'], (string) $request['calendar'], (string) $request['day'], time() ), $auth['next'] );
	}

	/**
	 * Book a slot. A POST, so the person's details stay out of the address
	 * and every log that keeps one; the answer never repeats them.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function book( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::issuer( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$input = array();
		foreach ( array( 'calendar', 'day', 'slot', 'name', 'email', 'document', 'consent' ) as $key ) {
			$input[ $key ] = $request[ $key ];
		}
		$booked = Booking::book( $auth['device'], $input, time() );
		if ( $booked instanceof WP_Error ) {
			return $booked;
		}
		return DevicesController::withNext( self::private( $booked, 201 ), $auth['next'] );
	}

	/**
	 * A booking answer with the device's next token, or the refusal.
	 *
	 * @param mixed       $data What the issuer's booking answered.
	 * @param string|null $next The next token offered.
	 */
	private static function answer( mixed $data, ?string $next ): WP_REST_Response|WP_Error {
		if ( $data instanceof WP_Error ) {
			return $data;
		}
		return DevicesController::withNext( self::private( $data ), $next );
	}

	/**
	 * The calling device, when it is an issuer.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{device: Device, next: string|null}|WP_Error
	 */
	private static function issuer( WP_REST_Request $request ): array|WP_Error {
		$auth = DevicesController::device( $request );
		if ( ! $auth instanceof WP_Error && Devices::KIND_ISSUER !== $auth['device']['kind'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an issuer.', 'waitcast' ), array( 'status' => 403 ) );
		}
		return $auth;
	}

	/**
	 * The optional fields of an access capture (#377). The photo is a JPEG as
	 * a data URL, at most a little over its megabyte once encoded.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function captureArgs(): array {
		return array(
			'email'    => array(
				'type'      => 'string',
				'maxLength' => 200,
			),
			'document' => array(
				'type'      => 'string',
				'maxLength' => 40,
			),
			'photo'    => array(
				'type'      => 'string',
				'maxLength' => 1500000,
			),
			'mismatch' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	/**
	 * What the request carried of an access capture.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{name: string, email: string, document: string, photo: string, mismatch: bool}
	 */
	private static function capture( WP_REST_Request $request ): array {
		return Capture::input(
			array(
				'email'    => $request['email'],
				'document' => $request['document'],
				'photo'    => $request['photo'],
				'mismatch' => $request['mismatch'],
			)
		);
	}

	/**
	 * An answer no cache may keep.
	 *
	 * @param mixed $data   The body.
	 * @param int   $status The status.
	 *
	 * @phpstan-param int<100, 599> $status
	 */
	private static function private( mixed $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status, array( 'Cache-Control' => 'no-store' ) );
	}
}
