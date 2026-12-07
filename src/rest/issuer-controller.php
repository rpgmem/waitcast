<?php
/**
 * REST routes for the issuer.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Issuer\Issuer;
use WaitCast\Model\Devices;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The two routes a paired issuer calls: what it may issue, and issue one.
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
		$ticket = Issuer::issue( $auth['device'], (int) $request['service'], (string) $request['type'], (string) $request['name'], time() );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return DevicesController::withNext( self::private( $ticket, 201 ), $auth['next'] );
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
		$ticket = Issuer::issueBooking( $auth['device'], (string) $request['code'], (int) $request['service'], (string) $request['type'], time() );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return DevicesController::withNext( self::private( $ticket, 201 ), $auth['next'] );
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
	 * An answer no cache may keep.
	 *
	 * @param mixed $data   The body.
	 * @param int   $status The status.
	 */
	private static function private( mixed $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status, array( 'Cache-Control' => 'no-store' ) );
	}
}
