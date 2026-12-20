<?php
/**
 * The script every screen fills translated placeholders through.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * `assets/js/format.js` (#689): `WaitCast.format()` fills `%s`, `%d`,
 * `%1$s` and `%02d` in a translated string, as PHP's `sprintf()` does, so a
 * translation that reorders its placeholders reads the same on every
 * screen. A script that fills one names {@see self::SCRIPT} as a
 * dependency, and `ScriptPlaceholderTest` refuses one filled by hand.
 */
final class Format {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-format';

	/**
	 * Register the script; a screen names {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/format.js' ), array(), Plugin::assetVersion( 'js/format.js' ), true );
	}
}
