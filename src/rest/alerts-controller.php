<?php
/**
 * Panel messages and emergency notices over REST.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * What the Alerts section sends, for an external service (#326): a panel
 * message under `waitcast_manage_content`, an emergency notice under
 * `waitcast_send_emergency`, each listed, sent and ended with its own
 * capability, as on the screen. Every rule stays in `Messages::send()` and
 * `Emergency::sendTo()`, which check the capability again whoever calls;
 * this class only reads the request and shapes the answer.
 *
 * @phpstan-import-type Message from Messages
 * @phpstan-import-type Notice from Emergency
 */
final class AlertsController {

	/**
	 * The `source` a message sent here carries unless the request names one.
	 */
	public const SOURCE = 'api';

	/**
	 * Add the routes. Default priority: nothing else registers on them.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * The routes.
	 */
	public static function routes(): void {
		$text    = array(
			'type'     => 'string',
			'required' => true,
		);
		$minutes = array(
			'type'     => 'integer',
			'required' => true,
		);
		$ids     = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'integer' ),
			'default' => array(),
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/messages',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'messages' ),
					'permission_callback' => array( self::class, 'canMessage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'sendMessage' ),
					'permission_callback' => array( self::class, 'canMessage' ),
					'args'                => array(
						'panels'  => array_merge( $ids, array( 'required' => true ) ),
						'title'   => $text,
						'body'    => array(
							'type'    => 'string',
							'default' => '',
						),
						'minutes' => $minutes,
						'source'  => array(
							'type'    => 'string',
							'default' => self::SOURCE,
						),
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/messages/(?P<id>[0-9a-f]{16})',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'endMessage' ),
				'permission_callback' => array( self::class, 'canMessage' ),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/emergencies',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'emergencies' ),
					'permission_callback' => array( self::class, 'canEmergency' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'sendEmergency' ),
					'permission_callback' => array( self::class, 'canEmergency' ),
					'args'                => array(
						'everywhere' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'locations'  => $ids,
						'panels'     => $ids,
						'level'      => array(
							'type'     => 'string',
							'enum'     => array_keys( Emergency::levels() ),
							'required' => true,
						),
						'title'      => $text,
						'body'       => array(
							'type'    => 'string',
							'default' => '',
						),
						'minutes'    => $minutes,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/emergencies/(?P<id>[0-9a-f]{16})',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'endEmergency' ),
				'permission_callback' => array( self::class, 'canEmergency' ),
			)
		);
	}

	/**
	 * Whether the current user may send and end panel messages.
	 */
	public static function canMessage(): bool {
		return current_user_can( Roles::MANAGE_CONTENT );
	}

	/**
	 * Whether the current user may send and end emergency notices.
	 */
	public static function canEmergency(): bool {
		return current_user_can( Roles::SEND_EMERGENCY );
	}

	/**
	 * The messages showing now, one per message with the panels it reached.
	 */
	public static function messages(): WP_REST_Response {
		$now  = time();
		$list = array();
		foreach ( Messages::live( $now ) as $panel => $message ) {
			if ( ! isset( $list[ $message['id'] ] ) ) {
				$list[ $message['id'] ] = array(
					'id'      => $message['id'],
					'title'   => $message['title'],
					'body'    => $message['body'],
					'until'   => $message['until'],
					'sent_at' => $message['sent_at'],
					'source'  => $message['source'],
					'panels'  => array(),
				);
			}
			$list[ $message['id'] ]['panels'][] = $panel;
		}
		return DevicesController::private( array_values( $list ) );
	}

	/**
	 * Send a message; `201` with the message as listed.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function sendMessage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$now  = time();
		$sent = Messages::send( self::ids( $request['panels'] ), (string) $request['title'], (string) $request['body'], (int) $request['minutes'], (string) $request['source'], $now );
		if ( $sent instanceof WP_Error ) {
			return $sent;
		}
		$id = Messages::live( $now )[ $sent[0] ]['id'];
		foreach ( self::messages()->get_data() as $message ) {
			if ( $message['id'] === $id ) {
				return DevicesController::private( $message, 201 );
			}
		}
		return DevicesController::private( array( 'id' => $id ), 201 );
	}

	/**
	 * End a message on every panel it reached; `204`, or `404` when none
	 * shows with that id.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function endMessage( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return Messages::endMessage( (string) $request['id'], time() ) ? DevicesController::private( null, 204 ) : self::missing();
	}

	/**
	 * The notices showing now, one per notice with where it shows.
	 */
	public static function emergencies(): WP_REST_Response {
		$list = array();
		foreach ( Emergency::live( time() ) as $scope => $notice ) {
			if ( ! isset( $list[ $notice['id'] ] ) ) {
				$list[ $notice['id'] ] = self::notice( $notice );
			}
			$panel = Emergency::panelOf( $scope );
			if ( null !== $panel ) {
				$list[ $notice['id'] ]['panels'][] = $panel;
			} elseif ( Emergency::EVERYWHERE === $scope ) {
				$list[ $notice['id'] ]['everywhere'] = true;
			} else {
				$list[ $notice['id'] ]['locations'][] = (int) $scope;
			}
		}
		return DevicesController::private( array_values( $list ) );
	}

	/**
	 * Send a notice to every location, or to locations and panels; `201`
	 * with the notice as listed.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function sendEmergency( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$sent = Emergency::sendTo( (bool) $request['everywhere'], self::ids( $request['locations'] ), self::ids( $request['panels'] ), (string) $request['level'], (string) $request['title'], (string) $request['body'], (int) $request['minutes'], time() );
		if ( $sent instanceof WP_Error ) {
			return $sent;
		}
		foreach ( self::emergencies()->get_data() as $notice ) {
			if ( $notice['id'] === $sent['id'] ) {
				return DevicesController::private( $notice, 201 );
			}
		}
		return DevicesController::private( self::notice( $sent ), 201 );
	}

	/**
	 * End a notice wherever it shows; `204`, or `404` when none shows with
	 * that id.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function endEmergency( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return Emergency::endNotice( (string) $request['id'], time() ) ? DevicesController::private( null, 204 ) : self::missing();
	}

	/**
	 * A notice as listed, before its scopes are added.
	 *
	 * @param array<string, mixed> $notice The stored notice.
	 * @phpstan-param Notice $notice
	 * @return array{id: string, level: string, title: string, body: string, until: int, sent_at: int, everywhere: bool, locations: list<int>, panels: list<int>}
	 */
	private static function notice( array $notice ): array {
		return array(
			'id'         => $notice['id'],
			'level'      => $notice['level'],
			'title'      => $notice['title'],
			'body'       => $notice['body'],
			'until'      => $notice['until'],
			'sent_at'    => $notice['sent_at'],
			'everywhere' => false,
			'locations'  => array(),
			'panels'     => array(),
		);
	}

	/**
	 * A list of ids from a request value.
	 *
	 * @param mixed $value The value.
	 * @return list<int>
	 */
	private static function ids( mixed $value ): array {
		return array_values( array_filter( array_map( 'intval', is_array( $value ) ? $value : array() ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Nothing shows with that id.
	 */
	private static function missing(): WP_Error {
		return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
	}
}
