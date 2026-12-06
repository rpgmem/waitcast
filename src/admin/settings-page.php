<?php
/**
 * WaitCast → Settings.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Panel\Voice;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Settings;

/**
 * The plugin's settings screen: the general settings, and the encryption key
 * card that says where the key comes from and helps an administrator put one
 * in `wp-config.php`.
 *
 * The settings save through `options.php` (the Settings API), which checks
 * the screen's nonce and `manage_options` and passes the values through
 * `Settings::sanitize()`. The key is never shown, saved or received: the
 * card only reports which constants are in use, and the suggested key is made
 * in the browser.
 *
 * @phpstan-import-type KeyStatus from Encryption
 */
final class SettingsPage {

	/**
	 * The screen's slug, and the Settings API group its form posts.
	 */
	public const SLUG = 'waitcast';

	/**
	 * The capability the screen and its save require.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * The screen's hook suffix, as `add_submenu_page()` answered it: the
	 * assets load on it alone.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu entry on `admin_menu` at 12, after {@see ContentPage}
	 * adds the WaitCast menu (10) and the screens that join it (11), and
	 * before Documentation (13), so the menu ends with Settings, then
	 * Documentation (#64). The setting goes on
	 * `admin_init`, where `options.php` looks for it when the form posts, and
	 * the assets on `admin_enqueue_scripts`, both at the default priority:
	 * nothing there depends on another plugin's order.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 12 );
		add_action( 'admin_init', array( self::class, 'registerSetting' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add WaitCast → Settings (#64), beside the plugin's other screens.
	 */
	public static function menu(): void {
		$hook       = add_submenu_page( ContentPage::SLUG, __( 'WaitCast settings', 'waitcast' ), __( 'Settings', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Register the option with its sanitizer.
	 */
	public static function registerSetting(): void {
		register_setting(
			self::SLUG,
			Settings::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The posted settings, clamped; anything not an array keeps the stored
	 * values.
	 *
	 * @param mixed $values What the form posted.
	 * @return array{seen_interval: int, issue_rate: int, revoke_idle: int, panel_names: bool, call_desk: string, call_alone: string, chime: string}
	 */
	public static function sanitize( mixed $values ): array {
		$stored = Settings::all();
		if ( ! is_array( $values ) ) {
			return $stored;
		}
		$clean   = Settings::sanitize( array_merge( $stored, $values ) );
		$refused = array();
		foreach ( self::refusals() as $key => $message ) {
			$posted = is_string( $values[ $key ] ?? null ) ? trim( $values[ $key ] ) : '';
			if ( '' !== $posted && '' === ( $clean[ $key ] ?? '' ) ) {
				$refused[ $key ] = true;
				add_settings_error( Settings::OPTION, 'waitcast_' . $key, $message );
			}
		}
		// One key at a time, so each keeps its type.
		$clean['call_desk']  = isset( $refused['call_desk'] ) ? $stored['call_desk'] : $clean['call_desk'];
		$clean['call_alone'] = isset( $refused['call_alone'] ) ? $stored['call_alone'] : $clean['call_alone'];
		$clean['chime']      = isset( $refused['chime'] ) ? $stored['chime'] : $clean['chime'];
		return $clean;
	}

	/**
	 * What the screen says when a text setting is refused, by key. A refused
	 * value keeps the stored one.
	 *
	 * @return array<string, string>
	 */
	public static function refusals(): array {
		return array(
			'call_desk'  => sprintf(
				/* translators: 1: the token the phrase must contain, 2: the most characters. */
				__( 'The call with a desk must contain %1$s and have at most %2$d characters. The previous phrase was kept.', 'waitcast' ),
				'{{ticket}}',
				Voice::PHRASE_MAX
			),
			'call_alone' => sprintf(
				/* translators: 1: the token the phrase must contain, 2: the most characters. */
				__( 'The call without a desk must contain %1$s and have at most %2$d characters. The previous phrase was kept.', 'waitcast' ),
				'{{ticket}}',
				Voice::PHRASE_MAX
			),
			'chime'      => __( 'The chime must be an address on this site, such as a file in the Media Library. The previous chime was kept.', 'waitcast' ),
		);
	}

	/**
	 * The screen's stylesheet and script, on this screen only.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
		wp_enqueue_script( 'waitcast-admin-key', Plugin::asset( 'js/admin-key.js' ), array(), Plugin::assetVersion( 'js/admin-key.js' ), true );
		wp_localize_script(
			'waitcast-admin-key',
			'waitcastKey',
			array(
				'constant' => Encryption::KEY_CONSTANT,
				'strings'  => array(
					'copied' => __( 'Copied. Paste it into wp-config.php.', 'waitcast' ),
					'manual' => __( 'Select the line and copy it with Ctrl+C.', 'waitcast' ),
				),
			)
		);
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$settings = Settings::all();
		$status   = Encryption::keyStatus();
		require Plugin::dir() . 'templates/admin/settings.php';
	}

	/**
	 * The words of the key card's state, from what
	 * {@see Encryption::keyStatus()} reports: whether the plugin's own key is
	 * in use (the badge beside the card's title, #62), a level (`success` or
	 * `warning`), the status in one sentence, and the details under it.
	 *
	 * @param array<string, mixed> $status Where the secret comes from.
	 * @phpstan-param KeyStatus $status
	 * @return array{configured: bool, badge: string, level: string, title: string, lines: list<string>}
	 */
	public static function keyState( array $status ): array {
		$lines = array();
		$level = 'success';
		if ( $status['own'] ) {
			/* translators: %s: the constant's name. */
			$lines[] = sprintf( __( 'Names are encrypted with the plugin\'s own key, %s.', 'waitcast' ), Encryption::KEY_CONSTANT );
		} else {
			$level   = 'warning';
			$lines[] = __( 'Names are encrypted with WordPress\'s secure_auth salt. It works, but changing the salts makes the names of the last 30 days unreadable. Define the plugin\'s own key below.', 'waitcast' );
		}
		if ( $status['previous'] ) {
			/* translators: %s: the constant's name. */
			$lines[] = sprintf( __( 'A previous key, %s, is still read. Remove it 30 days after the rotation, when the last ticket written with it is gone.', 'waitcast' ), Encryption::PREVIOUS_CONSTANT );
		}
		foreach ( $status['ignored'] as $name ) {
			$level = 'warning';
			/* translators: 1: the constant's name, 2: the shortest length a key may have. */
			$lines[] = sprintf( __( '%1$s is defined but ignored: a key needs at least %2$d characters.', 'waitcast' ), $name, Encryption::MIN_SECRET );
		}
		if ( $status['own'] ) {
			$title = __( 'The plugin\'s own key is configured.', 'waitcast' );
		} elseif ( in_array( Encryption::KEY_CONSTANT, $status['ignored'], true ) ) {
			$title = __( 'The key in wp-config.php is too short to be used.', 'waitcast' );
		} else {
			$title = __( 'No own key is configured.', 'waitcast' );
		}
		return array(
			'configured' => $status['own'],
			'badge'      => $status['own'] ? __( 'Configured', 'waitcast' ) : __( 'Not configured', 'waitcast' ),
			'level'      => $level,
			'title'      => $title,
			'lines'      => $lines,
		);
	}
}
