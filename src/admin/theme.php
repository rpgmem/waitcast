<?php
/**
 * The admin's dark mode.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Plugin;
use WaitCast\Settings;

/**
 * Light or dark on the WaitCast page (#148), in Free Form Certificate's
 * palette. The mode is the plugin's own setting (General → Appearance), and
 * Free Form Certificate's `ffc_settings['dark_mode']` whenever that plugin is
 * active, so the two read alike; neither plugin requires the other.
 *
 * The mode reaches assets/js/admin-dark.js as an attribute of its tag, and
 * the script puts `wc-admin-dark` on <html> before the first paint; `auto`
 * follows the device and changes with it. Nothing is printed for `off`.
 */
final class Theme {

	/**
	 * The script's handle.
	 */
	public const HANDLE = 'waitcast-admin-dark';

	/**
	 * Whether Free Form Certificate is active, and so decides the mode.
	 */
	public static function ffcControls(): bool {
		return defined( 'FFC_VERSION' );
	}

	/**
	 * The mode the page uses: Free Form Certificate's when it decides,
	 * otherwise the plugin's own. Anything unreadable, FFC's setting never
	 * saved included, reads as `off`, which is FFC's own default.
	 *
	 * @param bool|null $ffc Whether FFC decides; null asks {@see self::ffcControls()}.
	 */
	public static function mode( ?bool $ffc = null ): string {
		if ( $ffc ?? self::ffcControls() ) {
			$settings = get_option( 'ffc_settings', array() );
			$mode     = is_array( $settings ) ? ( $settings['dark_mode'] ?? 'off' ) : 'off';
			return is_string( $mode ) && in_array( $mode, Settings::DARK_MODES, true ) ? $mode : 'off';
		}
		return Settings::darkMode();
	}

	/**
	 * Enqueue the script in the head, where it runs before the page paints;
	 * {@see Menu::enqueue()} calls it on the WaitCast page only.
	 */
	public static function enqueue(): void {
		if ( 'off' === self::mode() ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, Plugin::asset( 'js/admin-dark.js' ), array(), Plugin::assetVersion( 'js/admin-dark.js' ), array( 'in_footer' => false ) );
		// Default priority: only this handle's tag changes.
		add_filter( 'script_loader_tag', array( self::class, 'tag' ), 10, 2 );
	}

	/**
	 * Hand the mode to the script through its tag.
	 *
	 * @param string $tag    The tag.
	 * @param string $handle Its handle.
	 */
	public static function tag( string $tag, string $handle ): string {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		return (string) preg_replace( '/<script\b/', '<script data-mode="' . esc_attr( self::mode() ) . '"', $tag, 1 );
	}
}
