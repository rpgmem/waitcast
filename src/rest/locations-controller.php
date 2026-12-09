<?php
/**
 * The locations an external service can address.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET waitcast/v1/locations` (#326): each location's id, name and whether
 * it is active, for whoever manages content or devices. The content and
 * device routes take a location id, and this is where a caller with no
 * admin screen finds one; a location is created and edited on the admin
 * only.
 */
final class LocationsController {

	public const ROUTE = '/locations';

	/**
	 * Add the route. Default priority: nothing else registers on it.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * The route.
	 */
	public static function routes(): void {
		register_rest_route(
			DevicesController::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'index' ),
				'permission_callback' => array( self::class, 'canRead' ),
			)
		);
	}

	/**
	 * Whether the current user manages content or devices.
	 */
	public static function canRead(): bool {
		return current_user_can( Roles::MANAGE_CONTENT ) || current_user_can( Roles::MANAGE_DEVICES );
	}

	/**
	 * Every location, by name.
	 */
	public static function index(): WP_REST_Response {
		return DevicesController::private(
			array_map(
				static fn( array $location ): array => array(
					'id'     => (int) $location['id'],
					'name'   => (string) $location['name'],
					'active' => (bool) $location['active'],
				),
				Locations::where( array(), 'name' )
			)
		);
	}
}
