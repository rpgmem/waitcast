<?php
/**
 * The Message on panels section of the WaitCast page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Panel\Messages;
use WaitCast\Plugin;

/**
 * Send a message to panels, or end one, from its section of the WaitCast
 * page (#88, #125).
 *
 * The card posts to `admin-post.php`. Each action checks
 * {@see Roles::MANAGE_CONTENT} and its nonce, then redirects back to the
 * section with `wc_message` (sent or ended) or `wc_message_error` (a code of
 * {@see Messages::reasons()}).
 */
final class PanelMessagesForm {

	public const SEND_ACTION = 'waitcast_panel_message';

	public const END_ACTION = 'waitcast_panel_message_end';

	/**
	 * Hook the two `admin_post_` actions, which WordPress fires only for a
	 * signed-in user posting to `admin-post.php`.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::SEND_ACTION, array( self::class, 'send' ) );
		add_action( 'admin_post_' . self::END_ACTION, array( self::class, 'end' ) );
	}

	/**
	 * Print the section (#125), gated like its two actions.
	 */
	public static function render(): void {
		if ( ! current_user_can( Roles::MANAGE_CONTENT ) ) {
			wp_die( esc_html__( 'You do not have permission to manage content.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$panel_messages = self::rows( time() );
		$panel_feedback = self::feedback( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the redirect's message keys, only looked up in fixed lists.
		require Plugin::dir() . 'templates/admin/panel-messages.php';
	}

	/**
	 * Send the posted message, then go back to the screen.
	 */
	public static function send(): void {
		self::guard( self::SEND_ACTION );
		$sent = self::process( wp_unslash( $_POST ), time() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		wp_safe_redirect( self::back( $sent ) );
		exit;
	}

	/**
	 * End the message of the posted panel, then go back to the screen.
	 */
	public static function end(): void {
		self::guard( self::END_ACTION );
		$panel = absint( wp_unslash( $_POST['panel'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		Messages::end( $panel, time() );
		wp_safe_redirect( self::back( array( 'wc_message' => 'ended' ) ) );
		exit;
	}

	/**
	 * Send what a form posted.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @param int                  $now  Unix UTC timestamp.
	 * @return array<string, string> The redirect's arguments.
	 */
	public static function process( array $post, int $now ): array {
		$panels = isset( $post['panels'] ) && is_array( $post['panels'] ) ? array_map( 'absint', $post['panels'] ) : array();
		$sent   = Messages::send(
			array_values( $panels ),
			is_string( $post['title'] ?? null ) ? sanitize_text_field( $post['title'] ) : '',
			is_string( $post['body'] ?? null ) ? sanitize_textarea_field( $post['body'] ) : '',
			absint( $post['minutes'] ?? 0 ),
			'waitcast',
			$now
		);
		if ( is_wp_error( $sent ) ) {
			return array( 'wc_message_error' => (string) $sent->get_error_code() );
		}
		return array( 'wc_message' => 'sent' );
	}

	/**
	 * What the card prints after a redirect: the message and the refusal.
	 *
	 * @param array<string, mixed> $get The unslashed query.
	 * @return array{notice: string, error: string}
	 */
	public static function feedback( array $get ): array {
		$notices = array(
			'sent'  => __( 'Sent. The panels show it within a few seconds.', 'waitcast' ),
			'ended' => __( 'The message left the panel.', 'waitcast' ),
		);
		$notice  = is_string( $get['wc_message'] ?? null ) ? $get['wc_message'] : '';
		$error   = is_string( $get['wc_message_error'] ?? null ) ? $get['wc_message_error'] : '';
		return array(
			'notice' => $notices[ $notice ] ?? '',
			'error'  => Messages::reasons()[ $error ] ?? '',
		);
	}

	/**
	 * What the card lists: the panels and the message each shows now.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<array{id: int, label: string, location: string, message: array{title: string, until: int}|null}>
	 */
	public static function rows( int $now ): array {
		$live = Messages::live( $now );
		$rows = array();
		foreach ( Messages::panels() as $panel ) {
			$message = $live[ $panel['id'] ] ?? null;
			$rows[]  = array_merge(
				$panel,
				array(
					'message' => null === $message ? null : array(
						'title' => $message['title'],
						'until' => $message['until'],
					),
				)
			);
		}
		return $rows;
	}

	/**
	 * The capability, then the nonce; either failing ends the request.
	 *
	 * @param string $action The nonce's action.
	 */
	private static function guard( string $action ): void {
		if ( ! current_user_can( Roles::MANAGE_CONTENT ) ) {
			wp_die( esc_html__( 'You do not have permission to manage content.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * The screen's address with the redirect's arguments.
	 *
	 * @param array<string, string> $args The arguments.
	 */
	private static function back( array $args ): string {
		return Menu::url( Menu::MESSAGES, $args );
	}
}
