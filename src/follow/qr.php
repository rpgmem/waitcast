<?php
/**
 * The follow QR's scripts.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Follow;

use WaitCast\Plugin;

/**
 * The QR code that carries a ticket's follow address (#40), drawn in the
 * browser on the issuer's ticket screen and in the console.
 *
 * The encoder is Nayuki's `qrcodegen`, the same file Free Form Certificate
 * vendors (`libs/js/`, MIT, its licence beside it), byte for byte, so the
 * two plugins audit one copy; `assets/js/qr.js` turns a text into an SVG
 * built node by node. The path is built from {@see QRCODEGEN_VERSION}, so a
 * bump without the renamed file fails loudly rather than serving the old one.
 */
final class Qr {

	/**
	 * The vendored encoder's version, which names its file. It is declared
	 * in the main plugin file, with the other libraries.
	 */
	public const QRCODEGEN_VERSION = \WAITCAST_QRCODEGEN_VERSION;

	/**
	 * The handle a script that draws the QR depends on.
	 */
	public const HANDLE = 'waitcast-qr';

	/**
	 * The encoder's own handle: a script that only needs the matrix, such as
	 * the issuer's paper (#610), depends on it alone.
	 */
	public const ENCODER = 'waitcast-qrcodegen';

	/**
	 * Register the encoder and the helper; a script that draws the QR names
	 * {@see HANDLE} as a dependency, which enqueues both.
	 */
	public static function register(): void {
		wp_register_script( self::ENCODER, Plugin::url() . 'libs/js/qrcodegen-' . self::QRCODEGEN_VERSION . '.min.js', array(), self::QRCODEGEN_VERSION, true );
		wp_register_script( self::HANDLE, Plugin::asset( 'js/qr.js' ), array( self::ENCODER ), Plugin::assetVersion( 'js/qr.js' ), true );
	}
}
