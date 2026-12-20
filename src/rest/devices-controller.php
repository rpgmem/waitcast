<?php
/**
 * REST routes for devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Page;
use WaitCast\Devices\Pairing;
use WaitCast\Devices\Transport;
use WaitCast\Issuer\PrintTest;
use WaitCast\Model\Devices;
use WaitCast\Panel\SoundTest;
use WaitCast\Reports\Plays;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The routes a manager pairs and revokes devices through, and the two a
 * device calls: claiming a code and asking who it is.
 *
 * A manager's routes go through WordPress's cookie authentication, which
 * requires the REST nonce, and a capability check. A device has no account:
 * claiming is public and bounded by the pairing lockout, and every other
 * device route carries the token in {@see DeviceAuth::HEADER}. Claiming and
 * every device route refuse a request that is not secure
 * ({@see Transport}, #219).
 *
 * @phpstan-import-type Device from Devices
 */
final class DevicesController {

	/**
	 * The plugin's REST namespace.
	 */
	public const NAMESPACE = 'waitcast/v1';

	/**
	 * The capability that pairs, lists and revokes devices: the Manager's,
	 * and every `manage_options` holder's through {@see Roles::grant()}.
	 */
	public const CAP = Roles::MANAGE_DEVICES;

	/**
	 * The header that carries the site's time, in milliseconds since the
	 * epoch, on every device answer (#266).
	 */
	public const TIME_HEADER = 'X-WaitCast-Time';

	/**
	 * The header that carries the revision of the device page (#278), which
	 * a device running an older page reloads for.
	 */
	public const REVISION_HEADER = 'X-WaitCast-Revision';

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
			self::NAMESPACE,
			'/pairings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'createPairing' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'kind'        => array(
						'type'     => 'string',
						'enum'     => Devices::KINDS,
						'required' => true,
					),
					'location_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'label'       => array(
						'type'      => 'string',
						'maxLength' => 50,
						'required'  => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'listDevices' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'location_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/(?P<id>\d+)/revoke',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'revoke' ),
				'permission_callback' => array( self::class, 'canManage' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/(?P<id>\d+)/sound-test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'soundTest' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'what'    => array(
						'type'     => 'string',
						'enum'     => SoundTest::KINDS,
						'required' => true,
					),
					'chime'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'content' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/(?P<id>\d+)/print-test',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'printTestView' ),
					'permission_callback' => array( self::class, 'canManage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'printTest' ),
					'permission_callback' => array( self::class, 'canManage' ),
					'args'                => array(
						'paper' => array(
							'type'    => 'string',
							'enum'    => PrintTest::PAPERS,
							'default' => PrintTest::PAPERS[0],
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/pair',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'pair' ),
				// Public on purpose: the device has no account. The code is the
				// credential, and Pairing::claim() locks out an address that
				// guesses.
				'permission_callback' => '__return_true',
				'args'                => array(
					'code' => array(
						'type'      => 'string',
						'maxLength' => 32,
						'required'  => true,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/health',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'health' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/devices/me',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'me' ),
				// The device's token is checked in the callback, which needs
				// the device it names.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Whether the current user may manage devices.
	 */
	public static function canManage(): bool {
		return current_user_can( self::CAP );
	}

	/**
	 * Create a pairing; the code is in this answer only.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function createPairing( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$pairing = Pairing::create( (string) $request['kind'], (int) $request['location_id'], (string) $request['label'], get_current_user_id(), time() );
		if ( $pairing instanceof WP_Error ) {
			return self::badRequest( $pairing );
		}
		return self::private( $pairing, 201 );
	}

	/**
	 * The devices, of one location when asked.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function listDevices( WP_REST_Request $request ): WP_REST_Response {
		$equals = isset( $request['location_id'] ) ? array( 'location_id' => (int) $request['location_id'] ) : array();
		$now    = time();
		return self::private(
			array_map(
				static fn( array $device ): array => DeviceHealth::describe( $device, $now ),
				Devices::where( $equals )
			)
		);
	}

	/**
	 * Revoke a device.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function revoke( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$done = Pairing::revoke( $id, get_current_user_id(), time() );
		if ( $done instanceof WP_Error ) {
			return self::badRequest( $done );
		}
		$device = Devices::find( $id );
		return self::private( null === $device ? array() : Devices::public( $device ) );
	}

	/**
	 * Ask a panel to play a test of the Sound card (#321); the model checks
	 * the capability, the panel and the levels again.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function soundTest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$done = SoundTest::send( (int) $request['id'], (string) $request['what'], (int) $request['chime'], (int) $request['content'], time() );
		if ( $done instanceof WP_Error ) {
			return $done;
		}
		return self::private( array( 'sent' => true ), 202 );
	}

	/**
	 * Ask an issuer to print its test paper (#605); the answer is what the
	 * Printing card shows next.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function printTest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$view = PrintTest::request( (int) $request['id'], time(), (string) $request['paper'] );
		if ( $view instanceof WP_Error ) {
			return $view;
		}
		return self::private( $view, 202 );
	}

	/**
	 * What the Printing card shows of an issuer's test print (#605), which
	 * the card reads while a request waits.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function printTestView( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$device = Devices::find( (int) $request['id'] );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 404 ) );
		}
		return self::private( PrintTest::view( $device, time() ) );
	}

	/**
	 * A device claims a pairing code and receives its token.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function pair( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$insecure = Transport::refusal();
		if ( null !== $insecure ) {
			return $insecure;
		}
		$claim = Pairing::claim( (string) $request['code'], self::address(), time() );
		if ( $claim instanceof WP_Error ) {
			return $claim;
		}
		return self::private(
			array(
				'token'  => $claim['token'],
				'device' => Devices::public( $claim['device'] ),
			),
			201
		);
	}

	/**
	 * Who the calling device is, with the next token when it is time.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function me( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::device( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		return self::withNext( self::private( Devices::public( $auth['device'] ) ), $auth['next'] );
	}

	/**
	 * A device reports its health: version, voice, fullscreen, media cache.
	 * A panel's report also carries what it showed (`plays`, #649), kept
	 * apart from its health.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function health( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = self::device( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		$body   = $request->get_json_params();
		$body   = is_array( $body ) ? $body : array();
		$device = $auth['device'];
		$now    = time();
		if ( Devices::KIND_PANEL === $device['kind'] && isset( $body['plays'] ) ) {
			Plays::record( $device['id'], $device['location_id'], $body['plays'], $now );
		}
		return self::withNext( self::private( DeviceHealth::report( $device, $body, $now ) ), $auth['next'] );
	}

	/**
	 * The device a request's token names, recorded as seen. For every device
	 * route; a request that is not secure is refused before the token is read.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{device: Device, next: string|null}|WP_Error
	 */
	public static function device( WP_REST_Request $request ): array|WP_Error {
		$insecure = Transport::refusal();
		if ( null !== $insecure ) {
			return $insecure;
		}
		$now  = time();
		$auth = DeviceAuth::authenticate( (string) $request->get_header( DeviceAuth::HEADER ), $now );
		if ( ! $auth instanceof WP_Error ) {
			DeviceHealth::seen( $auth['device'], $now );
		}
		return $auth;
	}

	/**
	 * An answer that offers the next token, when there is one, and carries
	 * the site's time in {@see self::TIME_HEADER}, which a device follows
	 * instead of its own clock (#266), and the device page's revision in
	 * {@see self::REVISION_HEADER}, which an older page reloads for (#278).
	 *
	 * @param WP_REST_Response $response The answer.
	 * @param string|null      $next     The next token.
	 */
	public static function withNext( WP_REST_Response $response, ?string $next ): WP_REST_Response {
		if ( null !== $next ) {
			$response->header( DeviceAuth::NEXT_HEADER, $next );
		}
		$response->header( self::TIME_HEADER, (string) (int) floor( microtime( true ) * 1000 ) );
		$response->header( self::REVISION_HEADER, Page::revision() );
		return $response;
	}

	/**
	 * An answer no cache may keep: it names a device or carries a secret.
	 *
	 * @param mixed $data   The body.
	 * @param int   $status The status.
	 *
	 * @phpstan-param int<100, 599> $status
	 */
	public static function private( mixed $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status, array( 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * A model's error as a 400, unless it already carries a status.
	 *
	 * @param WP_Error $error The error.
	 */
	public static function badRequest( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$error->add_data( array_merge( is_array( $data ) ? $data : array(), array( 'status' => 400 ) ) );
		}
		return $error;
	}

	/**
	 * The caller's address, for the pairing lockout. `REMOTE_ADDR` only: a
	 * forwarded header is the caller's to write, and trusting it would let a
	 * guesser pick a new address for every try.
	 */
	private static function address(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $address, FILTER_VALIDATE_IP ) ? $address : '';
	}
}
