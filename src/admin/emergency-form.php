<?php
/**
 * The Emergency notice section of the WaitCast page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Panel\Emergency;
use WaitCast\Plugin;

/**
 * Send an emergency notice to every panel of a location, or of every
 * location, or end one, from its section of the WaitCast page (#215).
 *
 * The card posts to `admin-post.php`, as the panel message's does. Each
 * action checks {@see Roles::SEND_EMERGENCY} and its nonce, then redirects
 * back to the section with `wc_emergency` (sent or ended) or
 * `wc_emergency_error` (a code of {@see Emergency::reasons()}).
 */
final class EmergencyForm {

	public const SEND_ACTION = 'waitcast_emergency';

	public const END_ACTION = 'waitcast_emergency_end';

	/**
	 * Hook the two `admin_post_` actions, which WordPress fires only for a
	 * signed-in user posting to `admin-post.php`.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::SEND_ACTION, array( self::class, 'send' ) );
		add_action( 'admin_post_' . self::END_ACTION, array( self::class, 'end' ) );
	}

	/**
	 * Print the section, gated like its two actions.
	 */
	public static function render(): void {
		self::allowed();
		$emergency_locations = Emergency::locations();
		$emergency_live      = self::rows( time() );
		$emergency_feedback  = self::feedback( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the redirect's message keys, only looked up in fixed lists.
		require Plugin::dir() . 'templates/admin/emergency.php';
	}

	/**
	 * The alert tones, which wire the form's Listen buttons (#253).
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'waitcast-alert-tones', Plugin::asset( 'js/alert-tones.js' ), array(), Plugin::assetVersion( 'js/alert-tones.js' ), true );
	}

	/**
	 * Send the posted notice, then go back to the screen.
	 */
	public static function send(): void {
		self::guard( self::SEND_ACTION );
		$sent = self::process( wp_unslash( $_POST ), time() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		wp_safe_redirect( self::back( $sent ) );
		exit;
	}

	/**
	 * End the notice of the posted scope, then go back to the screen.
	 */
	public static function end(): void {
		self::guard( self::END_ACTION );
		$scope = absint( wp_unslash( $_POST['scope'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		Emergency::end( $scope, time() );
		wp_safe_redirect( self::back( array( 'wc_emergency' => 'ended' ) ) );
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
		$location = is_numeric( $post['location'] ?? null ) ? absint( $post['location'] ) : -1;
		$sent     = Emergency::send(
			$location,
			is_string( $post['level'] ?? null ) ? sanitize_key( $post['level'] ) : '',
			is_string( $post['title'] ?? null ) ? sanitize_text_field( $post['title'] ) : '',
			is_string( $post['body'] ?? null ) ? sanitize_textarea_field( $post['body'] ) : '',
			absint( $post['minutes'] ?? 0 ),
			$now
		);
		if ( is_wp_error( $sent ) ) {
			return array( 'wc_emergency_error' => (string) $sent->get_error_code() );
		}
		return array( 'wc_emergency' => 'sent' );
	}

	/**
	 * What the card prints after a redirect: the message and the refusal.
	 *
	 * @param array<string, mixed> $get The unslashed query.
	 * @return array{notice: string, error: string}
	 */
	public static function feedback( array $get ): array {
		$notices = array(
			'sent'  => __( 'Sent. The panels of that place show it within a few seconds.', 'waitcast' ),
			'ended' => __( 'The notice left the panels.', 'waitcast' ),
		);
		$notice  = is_string( $get['wc_emergency'] ?? null ) ? $get['wc_emergency'] : '';
		$error   = is_string( $get['wc_emergency_error'] ?? null ) ? $get['wc_emergency_error'] : '';
		return array(
			'notice' => $notices[ $notice ] ?? '',
			'error'  => Emergency::reasons()[ $error ] ?? '',
		);
	}

	/**
	 * The notices showing now, with where they show, every location first.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<array{scope: int, where: string, level: string, label: string, title: string, until: int}>
	 */
	public static function rows( int $now ): array {
		$names = Emergency::locations();
		$rows  = array();
		foreach ( Emergency::live( $now ) as $scope => $notice ) {
			if ( ! is_int( $scope ) ) {
				// A notice to chosen panels is listed by the Alerts screen (#286).
				continue;
			}
			$where = Emergency::EVERYWHERE === $scope ? __( 'Every location', 'waitcast' ) : ( $names[ $scope ] ?? '' );
			if ( '' === $where ) {
				continue;
			}
			$rows[] = array(
				'scope' => $scope,
				'where' => $where,
				'level' => $notice['level'],
				'label' => Emergency::levels()[ $notice['level'] ]['label'],
				'title' => $notice['title'],
				'until' => $notice['until'],
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => array( Emergency::EVERYWHERE !== $a['scope'], $a['where'] ) <=> array( Emergency::EVERYWHERE !== $b['scope'], $b['where'] ) );
		return $rows;
	}

	/**
	 * The capability, then the nonce; either failing ends the request.
	 *
	 * @param string $action The nonce's action.
	 */
	private static function guard( string $action ): void {
		self::allowed();
		check_admin_referer( $action );
	}

	/**
	 * End the request unless the user may send a notice.
	 */
	private static function allowed(): void {
		if ( ! current_user_can( Roles::SEND_EMERGENCY ) ) {
			wp_die( esc_html( Emergency::reasons()['waitcast_emergency_forbidden'] ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The screen's address with the redirect's arguments.
	 *
	 * @param array<string, string> $args The arguments.
	 */
	private static function back( array $args ): string {
		return Menu::url( Menu::EMERGENCY, $args );
	}
}
