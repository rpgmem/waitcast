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
 * and asks again only when it moves, or every {@see self::HEARTBEAT}
 * seconds whatever it says.
 *
 * `POST waitcast/v1/follow/rating` (#221) takes the same header and records
 * the satisfaction score of a finished ticket ({@see Survey}).
 */
final class FollowController {

	/**
	 * The header carrying the ticket's token.
	 */
	public const HEADER = 'X-WaitCast-Ticket';

	/**
	 * Seconds between the page's asks while the signal holds (#518). What
	 * the answer shows moves with a ticket or a desk, both of which mark the
	 * signal, so this only catches a file that could not be written.
	 */
	public const HEARTBEAT = 300;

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
		$etag     = View::etag( $ticket, $now );
		$sent     = trim( (string) $request->get_header( 'if_none_match' ) );
		$response = $sent === $etag
			? new WP_REST_Response( null, 304 )
			: new WP_REST_Response( View::of( $ticket, $now ), 200 );
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'no-store' );
		$signal = Signal::url( $ticket['location_id'] );
		if ( null !== $signal ) {
			$response->header( Signal::HEADER, $signal );
			$response->header( Signal::HEARTBEAT_HEADER, (string) self::HEARTBEAT );
		}
		return $response;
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
