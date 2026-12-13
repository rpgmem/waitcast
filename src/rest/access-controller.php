<?php
/**
 * REST routes for registering a visitor's entry on the console.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Console\OperatorLocations;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * An operator registers an entry on the console, signed in under their own
 * account (#377): the record then names who registered it, which a paired
 * issuer, having no account, cannot.
 *
 * An entry is registered at a station: an active issuer whose purpose
 * records access, at a location the operator may use
 * ({@see OperatorLocations}). Cookie authentication with the REST nonce, and
 * {@see Roles::REGISTER_ACCESS}; never cached.
 */
final class AccessController {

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
			'/console/access',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'stations' ),
					'permission_callback' => array( self::class, 'canRegister' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'record' ),
					'permission_callback' => array( self::class, 'canRegister' ),
					'args'                => array(
						'issuer'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'name'     => array(
							'type'      => 'string',
							'maxLength' => 200,
							'required'  => true,
						),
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
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may register entries.
	 */
	public static function canRegister(): bool {
		return current_user_can( Roles::REGISTER_ACCESS );
	}

	/**
	 * The stations the operator may register at, or why there are none.
	 */
	public static function stations(): WP_REST_Response {
		$user     = get_current_user_id();
		$stations = array();
		if ( Identity::available() ) {
			foreach ( self::issuers() as $issuer ) {
				$place = (int) $issuer['location_id'];
				if ( ! OperatorLocations::allows( $user, $place ) ) {
					continue;
				}
				$location   = Locations::find( $place );
				$stations[] = array(
					'id'       => (int) $issuer['id'],
					'label'    => (string) $issuer['label'],
					'location' => null === $location ? '' : (string) $location['name'],
				) + CaptureSettings::forScreen( $issuer );
			}
		}
		return new WP_REST_Response(
			array(
				'unavailable' => Purpose::unavailable(),
				'stations'    => $stations,
			),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * Register an entry at a station.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function record( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user   = get_current_user_id();
		$issuer = Devices::find( (int) $request['issuer'] );
		if ( null === $issuer || Devices::KIND_ISSUER !== $issuer['kind'] || null !== $issuer['revoked_at'] || ! Capture::records( $issuer ) || ! OperatorLocations::allows( $user, $issuer['location_id'] ) ) {
			return new WP_Error( 'waitcast_access_station', __( 'This station does not record access, or is not one you may use.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$stored = Capture::record(
			$issuer,
			Capture::input(
				array(
					'name'     => $request['name'],
					'email'    => $request['email'],
					'document' => $request['document'],
					'photo'    => $request['photo'],
				)
			),
			$user,
			time()
		);
		if ( $stored instanceof WP_Error ) {
			return $stored;
		}
		return new WP_REST_Response( array( 'recorded' => true ), 201, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * The active issuers that record access.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function issuers(): array {
		$issuers = array();
		foreach ( Devices::where( array( 'kind' => Devices::KIND_ISSUER ), 'label' ) as $issuer ) {
			if ( null === $issuer['revoked_at'] && Capture::records( $issuer ) ) {
				$issuers[] = $issuer;
			}
		}
		return $issuers;
	}
}
