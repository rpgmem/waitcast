<?php
/**
 * REST route for following a ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Follow\Survey;
use WaitCast\Follow\View;
use WaitCast\Panel\Signal;
use WaitCast\Push\TicketAlerts;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET waitcast/v1/follow` (#38): the page at `/waitcast/follow/` asks it
 * every few seconds with the ticket's token in the `X-WaitCast-Ticket`
 * header, never in the address, so the token reaches no access log.
 *
 * The route is public because the token is the credential. It answers 404
 * the same way for a malformed token, an unknown one and one of another day,
 * and 304 when the `ETag` sent back still matches, after one indexed query.
 * Every answer about a ticket carries its location's board signal
 * ({@see Signal}, #518), so the page reads that static file between asks
 * and asks again only when it moves, or every {@see Signal::FOLLOW_HEARTBEAT}
 * seconds whatever it says.
 *
 * `POST waitcast/v1/follow/rating` (#221) takes the same header and records
 * the satisfaction score of a finished ticket ({@see Survey}).
 * `POST` and `DELETE waitcast/v1/follow/alert` (#746) turn the ticket's
 * push alert on, with the page's subscription, and off ({@see TicketAlerts}).
 */
final class FollowController {

	/**
	 * The header carrying the ticket's token.
	 */
	public const HEADER = 'X-WaitCast-Ticket';

	/**
	 * Hook the route on `rest_api_init`, where WordPress expects it; default
	 * priority.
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
			'/follow',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'state' ),
				// Public: the ticket's token, checked in the callback, is the credential.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/follow/rating',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'rate' ),
				// Public: the ticket's token, checked in the callback, is the credential.
				'permission_callback' => '__return_true',
				'args'                => array(
					'score'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'comment' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/follow/alert',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'alertOn' ),
					// Public: the ticket's token, checked in the callback, is the credential.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'alertOff' ),
					// Public: the ticket's token, checked in the callback, is the credential.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Turn on the push alert of the ticket the header names (#746), with the
	 * subscription the page got from Site PWA.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function alertOn( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$now    = time();
		$ticket = View::ticket( trim( (string) $request->get_header( 'x_waitcast_ticket' ) ), $now );
		if ( null === $ticket ) {
			return self::gone();
		}
		$done = TicketAlerts::subscribe( $ticket, $request->get_json_params(), $now );
		if ( $done instanceof WP_Error ) {
			return $done;
		}
		return new WP_REST_Response( array( 'alert' => true ), 201, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Turn off the push alert of the ticket the header names.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function alertOff( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$ticket = View::ticket( trim( (string) $request->get_header( 'x_waitcast_ticket' ) ), time() );
		if ( null === $ticket ) {
			return self::gone();
		}
		TicketAlerts::forget( $ticket['id'] );
		return new WP_REST_Response( array( 'alert' => false ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * The ticket's state, or 304 when nothing changed since the last ask.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function state( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$now    = time();
		$ticket = View::ticket( trim( (string) $request->get_header( 'x_waitcast_ticket' ) ), $now );
		if ( null === $ticket ) {
			return self::gone();
		}
		$etag = View::etag( $ticket, $now );
		$sent = trim( (string) $request->get_header( 'if_none_match' ) );
		return Signal::respond(
			$etag,
			$sent,
			static fn() => View::of( $ticket, $now ),
			$ticket['location_id'],
			Signal::FOLLOW_HEARTBEAT
		);
	}

	/**
	 * Record the score of the ticket the header names.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function rate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$now    = time();
		$ticket = View::ticket( trim( (string) $request->get_header( 'x_waitcast_ticket' ) ), $now );
		if ( null === $ticket ) {
			return self::gone();
		}
		$rated = Survey::rate( $ticket, (int) $request['score'], (string) $request['comment'], $now );
		if ( $rated instanceof WP_Error ) {
			return $rated;
		}
		return new WP_REST_Response( array( 'survey' => Survey::STATE_SENT ), 201, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * The answer to a token that names no ticket of today, the same for every
	 * case.
	 */
	private static function gone(): WP_Error {
		return new WP_Error( 'waitcast_ticket_gone', __( 'This ticket can no longer be followed. A ticket is followed on the day it was issued.', 'waitcast' ), array( 'status' => 404 ) );
	}
}
