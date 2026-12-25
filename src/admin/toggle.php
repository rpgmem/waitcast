<?php
/**
 * The admin's toggle script.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Plugin;

/**
 * The script behind an on/off setting (#356): a row that only matters while a
 * toggle is on carries `data-wc-shown-by`, and `assets/js/admin-toggle.js`
 * shows and hides it. More than one screen draws toggles, so the script is
 * declared here once (#774) and each screen enqueues {@see self::SCRIPT}.
 */
final class Toggle {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-admin-toggle';

	/**
	 * Register the script; a screen enqueues {@see self::SCRIPT}.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/admin-toggle.js' ), array(), Plugin::assetVersion( 'js/admin-toggle.js' ), true );
	}
}
