<?php
/**
 * A colour, in one place (#693).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * The plugin stores a colour as `#rrggbb` in lowercase, and draws text on it
 * in black or white, whichever contrasts more (WCAG 2). Both rules live here
 * and in `assets/js/color.js` (`WaitCast.color`), and nowhere else:
 * `ColorRuleTest` refuses a copy, and holds the two sides to the same answers
 * on `tests/fixtures/colors.json`.
 */
final class Color {

	/**
	 * A stored colour: `#rrggbb`, lowercase.
	 */
	public const PATTERN = '/^#[0-9a-f]{6}$/';

	/**
	 * A stored colour, or '' for none (a column that may hold no colour).
	 */
	public const PATTERN_OR_EMPTY = '/^(?:#[0-9a-f]{6})?$/';

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-color';

	/**
	 * Register the script; a screen names {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/color.js' ), array(), Plugin::assetVersion( 'js/color.js' ), true );
	}

	/**
	 * A colour as the plugin stores it: `#rrggbb` in lowercase, from a
	 * `#rrggbb` or `#rgb` in any case, or null for anything else.
	 *
	 * @param mixed $value The value.
	 */
	public static function hex( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $short ) ) {
			$value = '#' . $short[1] . $short[1] . $short[2] . $short[2] . $short[3] . $short[3];
		}
		return 1 === preg_match( self::PATTERN, $value ) ? $value : null;
	}

	/**
	 * The text colour on a background: black or white, whichever contrasts
	 * more.
	 *
	 * @param string $color A `#rrggbb` colour.
	 */
	public static function ink( string $color ): string {
		return self::contrast( $color, '#000000' ) >= self::contrast( $color, '#ffffff' ) ? '#000000' : '#ffffff';
	}

	/**
	 * The WCAG contrast ratio of two `#rrggbb` colours, from 1 to 21.
	 *
	 * @param string $a A colour.
	 * @param string $b Another.
	 */
	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * A colour's relative luminance (WCAG 2).
	 *
	 * @param string $color A `#rrggbb` colour.
	 */
	private static function luminance( string $color ): float {
		$channels = array();
		foreach ( array( 1, 3, 5 ) as $at ) {
			$value      = hexdec( substr( $color, $at, 2 ) ) / 255;
			$channels[] = $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}
}
