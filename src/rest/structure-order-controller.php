<?php
/**
 * The order of a location's queues, services and desks.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST waitcast/v1/locations/<id>/order` (#340): the ↑ / ↓ buttons of a
 * location's Queues and Desks tabs save through it at once, as the Content
 * screen's do through `content/order`. It names the list (`kind`, and the
 * queue for services) and its new head; {@see \WaitCast\Database\TableRepository::arrange()}
 * keeps the rest and refuses an id from another list; a queue's services
 * move among the places they hold in the location's list, which is the
 * order the issuer shows. Admin only: it is not one of the routes
 * `docs/api.md` promises a service.
 */
final class StructureOrderController {

	public const ROUTE = '/locations/(?P<id>\d+)/order';

	/**
	 * The lists a request may order.
	 */
	public const KINDS = array( 'queues', 'services', 'desks' );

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
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'order' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'kind'  => array(
						'type'     => 'string',
						'enum'     => self::KINDS,
						'required' => true,
					),
					'queue' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'ids'   => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Whether the current user manages locations.
	 */
	public static function canManage(): bool {
		return current_user_can( Roles::MANAGE_LOCATIONS );
	}

	/**
	 * Put the list in the order given and answer its ids in the new order.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function order( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = (int) $request['id'];
		if ( null === Locations::find( $location ) ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$ids   = array_values( array_map( 'intval', (array) $request['ids'] ) );
		$scope = array( 'location_id' => $location );
		$model = match ( (string) $request['kind'] ) {
			'services' => Services::class,
			'desks'    => Desks::class,
			default    => Queues::class,
		};
		if ( Services::class === $model ) {
			$ids = self::withinQueue( $location, (int) $request['queue'], $ids );
			if ( $ids instanceof WP_Error ) {
				return DevicesController::badRequest( $ids );
			}
		}
		$done = $model::arrange( $scope, $ids );
		if ( $done instanceof WP_Error ) {
			return DevicesController::badRequest( $done );
		}
		return DevicesController::private( array_map( static fn( array $row ): int => (int) $row['id'], $model::where( $scope, 'position' ) ) );
	}

	/**
	 * The location's whole service order with one queue's services put in
	 * the order given. The issuer lists a location's services by position
	 * across its queues, so a queue's services keep the places they held in
	 * that list and only change places with each other.
	 *
	 * @param int   $location The location.
	 * @param int   $queue    The queue whose services move.
	 * @param int[] $ids      The queue's services, the new head of its list.
	 * @phpstan-param list<int> $ids
	 * @return list<int>|WP_Error
	 */
	private static function withinQueue( int $location, int $queue, array $ids ): array|WP_Error {
		$rows   = Services::where( array( 'location_id' => $location ), 'position' );
		$queued = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['queue_id'] === $queue ) {
				$queued[] = (int) $row['id'];
			}
		}
		if ( array() === $queued || array() !== array_diff( $ids, $queued ) ) {
			return new WP_Error( 'waitcast_invalid', __( 'The order names a service of another queue.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$order = array_values( array_unique( array_merge( $ids, $queued ) ) );
		$whole = array();
		foreach ( $rows as $row ) {
			$whole[] = (int) $row['queue_id'] === $queue ? (int) array_shift( $order ) : (int) $row['id'];
		}
		return $whole;
	}
}
