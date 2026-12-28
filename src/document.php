<?php
/**
 * The script every screen shapes and checks a CPF or RF through.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * `assets/js/document.js` (#795): `WaitCast.document` writes a CPF or RF as
 * it is typed and checks it by {@see Access\Capture::kind()}'s rule before a
 * screen sends it, so a mistyped digit is caught where it was typed. The
 * site checks again and stays the authority. A script that takes a CPF or
 * RF names {@see self::SCRIPT} as a dependency.
 */
final class Document {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-document';

	/**
	 * Register the script; a screen names {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/document.js' ), array(), Plugin::assetVersion( 'js/document.js' ), true );
	}
}
