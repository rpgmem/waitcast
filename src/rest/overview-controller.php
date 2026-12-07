<?php
/**
 * The Overview's live refresh.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Admin\OverviewPage;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET waitcast/v1/overview` (#213): the Overview's Today and Needs a look
 * cards, printed by the same partials as the screen, so the refresh and the
 * screen cannot disagree. Cookie authentication with the REST nonce and
 * {@see OverviewPage::CAPABILITY}; the figures hold no ticket's name.
 */
final class OverviewController {

	/**
	 * The route, under {@see DevicesController::NAMESPACE}.
	 */
	public const ROUTE = '/overview';

	/**
	 * The namespace every WaitCast route shares.
	 */
	public const NAMESPACE = DevicesController::NAMESPACE;

	/**
	 * Hook the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the route.
	 */
	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'cards' ),
				'permission_callback' => static fn(): bool => current_user_can( OverviewPage::CAPABILITY ),
			)
		);
	}

	/**
	 * The two cards and the moment they were read. Never cached by a proxy.
	 */
	public static function cards(): WP_REST_Response {
		$now      = time();
		$response = new WP_REST_Response( OverviewPage::partials( $now ) + array( 'at' => $now ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
