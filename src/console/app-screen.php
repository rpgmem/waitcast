<?php
/**
 * The console as a screen of the Site PWA app.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Access\Roles;

/**
 * The epic recommends the installed app for the console: its own window, the
 * app lock and the app session's protection from a forced sign-out (#66). The
 * screen draws the shortcode's markup, so the two never drift.
 *
 * Site PWA is optional: without it, `site_pwa_register_screens` never fires
 * and nothing here runs.
 */
final class AppScreen {

	/**
	 * The screen's id, part of its address (`/app/s/<id>/`).
	 */
	public const ID = 'waitcast-console';

	/**
	 * The contract version this screen is written for.
	 */
	public const API = 1;

	/**
	 * Hook the app's screen registration.
	 *
	 * Site PWA fires the action once, lazily, the first time the app asks for
	 * its screens; the default priority is enough, since a screen's order is
	 * its `position`, not the order of registration.
	 */
	public static function register(): void {
		add_action( 'site_pwa_register_screens', array( self::class, 'add' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which hands over its screen registry.
	}

	/**
	 * Register the screen on a registry that speaks contract version 1.
	 *
	 * It sits in More's Operator group (#136), beside the other screens for
	 * work done for others, because the bottom bar's few slots belong to what
	 * every user of the app uses.
	 *
	 * @param mixed $screens The app's registry, with `add( string $id, array $args )`.
	 * @param mixed $api     The contract version.
	 */
	public static function add( $screens, $api = 0 ): void {
		if ( self::API !== $api || ! is_object( $screens ) || ! method_exists( $screens, 'add' ) ) {
			return;
		}
		$screens->add(
			self::ID,
			array(
				'label'      => __( 'WaitCast console', 'waitcast' ),
				'icon'       => 'megaphone',
				'place'      => 'more',
				'section'    => 'operator',
				'subtitle'   => __( 'Call tickets at your desk', 'waitcast' ),
				'capability' => Roles::CALL,
				'position'   => 20,
				'render'     => array( self::class, 'render' ),
			)
		);
	}

	/**
	 * The screen's markup; sign-in and End shift come back to the screen.
	 */
	public static function render(): string {
		return Shortcode::markup( self::url(), true );
	}

	/**
	 * Whether the request is a page of the installed app: the screen, or a
	 * page the app shows in its frame, all under the app's path.
	 */
	public static function inApp(): bool {
		$path = (string) wp_parse_url( self::url(), PHP_URL_PATH );
		$base = substr( $path, 0, (int) strpos( $path, '/s/' ) + 1 );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		return '' !== $uri && '' !== $base && str_starts_with( trailingslashit( $uri ), $base );
	}

	/**
	 * The screen's address in the app, its path read as Site PWA reads it
	 * (`App\Routes::prefix()`), without calling into that plugin.
	 */
	public static function url(): string {
		$prefix = (string) apply_filters( 'site_pwa_app_prefix', 'app' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's filter, which names the app's path.
		$prefix = strtolower( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $prefix ) );
		return home_url( '/' . ( '' === $prefix ? 'app' : $prefix ) . '/s/' . self::ID . '/' );
	}
}
