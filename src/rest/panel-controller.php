<?php
/**
 * REST routes for the panel.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Diagnostics;
use WaitCast\Panel\SoundTest;
use WaitCast\Panel\Messages;
use WaitCast\Panel\Signal;
use WaitCast\Panel\Weather;
use WaitCast\Panel\Wake;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * A paired panel polls `waitcast/v1/panel` every couple of seconds (#26).
 *
 * The answer carries an `ETag` built from the board's version (the last
 * change to any ticket of the panel's location today), the day, the panel's
 * configuration and the global names setting. A poll that sends it back in
 * `If-None-Match` while none of those moved gets a 304 after one indexed
 * query, so many panels cost little. A manager sets a panel's configuration
 * through `waitcast/v1/devices/{id}/panel`.
 *
 * @phpstan-import-type Device from Devices
 */
final class PanelController {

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
			'/panel',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'state' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/devices/(?P<id>\d+)/panel',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'configuration' ),
					'permission_callback' => array( DevicesController::class, 'canManage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'configure' ),
					'permission_callback' => array( DevicesController::class, 'canManage' ),
				),
			)
		);
	}

	/**
	 * What the panel shows, or 304 when nothing changed since its last poll.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function state( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = DevicesController::device( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		if ( Devices::KIND_PANEL !== $auth['device']['kind'] ) {
			return new WP_Error( 'waitcast_not_panel', __( 'This device is not a panel.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$device = $auth['device'];
		// A close past its Undo window is applied before the board is read (#349).
		DayClose::settleDue( time(), $device['location_id'] );
		$day  = LocationDay::day( $device['location_id'], time() );
		$etag = self::etag( $device, $day );
		$sent = trim( (string) $request->get_header( 'if_none_match' ) );

		$response = $sent === $etag
			? new WP_REST_Response( null, 304 )
			: new WP_REST_Response( Board::view( $device, $day ), 200 );
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'no-store' );
		// The file the panel reads between polls of this route (#450).
		$signal = Signal::url( $device['location_id'] );
		if ( null !== $signal ) {
			$response->header( Signal::HEADER, $signal );
			$response->header( Signal::HEARTBEAT_HEADER, (string) Signal::HEARTBEAT );
		}
		return DevicesController::withNext( $response, $auth['next'] );
	}

	/**
	 * A panel's configuration as it draws it, the same values a save
	 * answers, so an external service reads what it would write (#326).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function configuration( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device = Devices::find( (int) $request['id'] );
		if ( null === $device || Devices::KIND_PANEL !== $device['kind'] ) {
			return new WP_Error( 'waitcast_not_panel', __( 'This device is not a panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( Config::of( $device ), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * Set a panel's configuration; answers what was saved.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function configure( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body  = $request->get_json_params();
		$input = is_array( $body ) && array() !== $body ? $body : $request->get_body_params();
		$saved = Config::save( (int) $request['id'], is_array( $input ) ? $input : array() );
		if ( $saved instanceof WP_Error ) {
			return $saved;
		}
		return new WP_REST_Response( $saved, 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * The tag of a panel's answer: it changes when a ticket of its location
	 * changes, when the day turns, and when its configuration, the global
	 * names setting, its location's name or the message it shows does; a
	 * message that runs out changes it too (#88), as does an emergency notice
	 * (#215), and so does the location
	 * starting or stopping issuing, or its next opening (#184), and a new
	 * forecast or one that grew too old to show (#225), and the diagnostic
	 * card shown or taken off (#292), a test call sent from Devices
	 * (#321), and a service of its location renamed or given another card
	 * colour (#345).
	 *
	 * @param array<string, mixed> $device The panel.
	 * @param string               $day    The day, `Y-m-d`.
	 * @phpstan-param Device $device
	 */
	public static function etag( array $device, string $day ): string {
		$parts = array(
			Tickets::boardVersion( $device['location_id'], $day ),
			$day,
			(string) $device['settings'],
			Settings::panelNames() ? '1' : '0',
			(string) ( Locations::find( $device['location_id'] )['name'] ?? '' ),
			Messages::current( $device['id'], time() )['id'] ?? '',
			Emergency::current( $device['location_id'], time(), $device['id'] )['id'] ?? '',
			implode( ',', Board::hours( $device['location_id'], time(), Board::queues( Config::of( $device ), $device['location_id'] ) ) ),
			(string) ( Weather::forLocation( $device['location_id'], time() )['fetched_at'] ?? '' ),
			Diagnostics::current( $device['id'], time() )['id'] ?? '',
			SoundTest::current( $device['id'], time() )['id'] ?? '',
			Wake::current( $device['id'], time() )['id'] ?? '',
			Board::servicesVersion( $device['location_id'] ),
		);
		return '"' . md5( implode( '|', $parts ) ) . '"';
	}
}
