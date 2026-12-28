<?php
/**
 * The script that fits a ticket code to its box.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * `assets/js/fit.js` (#759): `WaitCast.fit` shrinks a ticket code to its
 * box when it would overflow it, a code past three digits with its sector
 * or a service prefix, and leaves it at its size everywhere else. A screen
 * that draws codes names {@see self::SCRIPT} as a dependency, and its
 * stylesheet multiplies the code's size by `--wc-fit`.
 */
final class Fit {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-fit';

	/**
	 * Register the script; a screen names {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/fit.js' ), array(), Plugin::assetVersion( 'js/fit.js' ), true );
	}
}
