<?php
/**
 * The script every admin screen asks the REST routes through.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Plugin;

/**
 * `assets/js/admin-rest.js` (#690): `WaitCast.adminRest.request()` sends a
 * request to `waitcast/v1` as the signed-in manager, with the REST nonce,
 * `Accept: application/json` and `_locale=user` (#654), and always answers
 * `{ ok, status, data }`; `message()` reads the site's message on a refusal.
 * An admin script that asks a route names {@see self::SCRIPT} as a
 * dependency, and `AdminRestTest` refuses one that calls `fetch()` itself.
 */
final class AdminRest {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-admin-rest';

	/**
	 * Register the script; a screen names {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/admin-rest.js' ), array(), Plugin::assetVersion( 'js/admin-rest.js' ), true );
	}
}
