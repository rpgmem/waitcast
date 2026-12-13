<?php
/**
 * REST route for revealing an access record.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Capture;
use WaitCast\Access\Identity;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Privacy\Encryption;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Reveal (#378): one visitor's full record, for a holder of
 * {@see Roles::VIEW_ACCESS}, with the REST nonce (cookie authentication).
 * Each Reveal is written to Free Form Certificate's activity log, with the
 * record's number only, before anything is answered; with that log out of
 * reach nothing is revealed. Never cached.
 */
final class AccessAuditController {

	/**
	 * The namespace every WaitCast route shares.
	 */
	public const NAMESPACE = DevicesController::NAMESPACE;

	/**
	 * The action written to Free Form Certificate's log.
	 */
	public const LOG_REVEAL = 'access_revealed';

	/**
	 * Hook the route on `rest_api_init`, default priority.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the route. POST, so a Reveal is an act the nonce covers and no
	 * cache or prefetch makes one.
	 */
	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/access/visitors/(?P<id>\d+)/reveal',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'reveal' ),
				'permission_callback' => static fn(): bool => current_user_can( Roles::VIEW_ACCESS ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * One visitor's record in full.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function reveal( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! Identity::available() ) {
			return new WP_Error( 'waitcast_access_unaudited', __( 'Access records are revealed only while Free Form Certificate can log it.', 'waitcast' ), array( 'status' => 503 ) );
		}
		$visitor = Records::visitorById( (int) $request['id'] );
		if ( null === $visitor ) {
			return new WP_Error( 'waitcast_access_not_found', __( 'This record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		do_action(
			'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
			Capture::LOG_SOURCE,
			self::LOG_REVEAL,
			array( 'visitor' => $visitor['id'] ),
			get_current_user_id()
		);

		$photo   = '' === $visitor['photo_file'] ? null : PhotoStore::read( $visitor['photo_file'] );
		$account = null === $visitor['user_id'] ? false : get_userdata( $visitor['user_id'] );
		return new WP_REST_Response(
			array(
				'name'     => (string) Encryption::decrypt( $visitor['name_encrypted'] ),
				'document' => self::document( $visitor['document_kind'], '' === $visitor['document_encrypted'] ? '' : (string) Encryption::decrypt( $visitor['document_encrypted'] ) ),
				'email'    => '' === $visitor['email_encrypted'] ? '' : (string) Encryption::decrypt( $visitor['email_encrypted'] ),
				'photo'    => null === $photo ? null : 'data:image/jpeg;base64,' . base64_encode( $photo ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a photo's transport form, not obfuscation.
				'account'  => $account instanceof \WP_User ? $account->display_name : '',
			),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	/**
	 * A CPF or RF written the usual way.
	 *
	 * @param string $kind   `cpf` or `rf`.
	 * @param string $digits The digits.
	 */
	public static function document( string $kind, string $digits ): string {
		if ( 'cpf' === $kind && 11 === strlen( $digits ) ) {
			return substr( $digits, 0, 3 ) . '.' . substr( $digits, 3, 3 ) . '.' . substr( $digits, 6, 3 ) . '-' . substr( $digits, 9 );
		}
		if ( 'rf' === $kind && 7 === strlen( $digits ) ) {
			return substr( $digits, 0, 3 ) . '.' . substr( $digits, 3, 3 ) . '-' . substr( $digits, 6 );
		}
		return $digits;
	}
}
