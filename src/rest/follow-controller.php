<?php
/**
 * REST route for following a ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Follow\View;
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
	 * Register the route.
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
			return new WP_Error( 'waitcast_ticket_gone', __( 'This ticket can no longer be followed. A ticket is followed on the day it was issued.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$etag     = View::etag( $ticket );
		$sent     = trim( (string) $request->get_header( 'if_none_match' ) );
		$response = $sent === $etag
			? new WP_REST_Response( null, 304 )
			: new WP_REST_Response( View::of( $ticket, $now ), 200 );
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
