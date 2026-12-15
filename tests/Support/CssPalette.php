<?php
/**
 * Colour reading for the stylesheet guards.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Support;

/**
 * What `CssTokenReferenceTest` and `DarkModeCssTest` need to read a sheet's
 * colours, in one place: the sheets and the order they load in, a token
 * block, the palette a sheet resolves, and WCAG's contrast ratio. Ported
 * from Total Mail Queue's `ColorTokensTest` and WaitCast's `CssColourTest`
 * (#312), over Free Form Certificate's parser (`CssSelectors`).
 */
final class CssPalette {

	/**
	 * Every source sheet => the sheets it is enqueued after, whose properties
	 * it may read (its `wp_enqueue_style()` dependencies).
	 */
	public const SHEETS = array(
		'admin-chrome.css'        => array(),
		'admin-media-private.css' => array(),
		'admin.css'               => array(),
		'console.css'             => array(),
		'device.css'              => array(),
		'follow.css'              => array(),
		'issuer.css'              => array( 'device.css' ),
		'manual-sheet.css'        => array(),
		'panel.css'               => array( 'device.css' ),
	);

	/**
	 * Sheet => the palettes that declare the tokens it reads. None here.
	 */
	public const PALETTES = array();

	/**
	 * Sheet => its light token block => the dark block that overrides it.
	 * Only the admin has a dark theme: a panel, an issuer and the follow page
	 * draw in the colours the administrator configured.
	 */
	public const DARK = array(
		'admin.css' => array( '.waitcast-admin' => ':root.wc-admin-dark .waitcast-admin' ),
	);

	/**
	 * Properties whose value is, or carries, a colour.
	 */
	public const COLOR_PROPERTIES = '/^(color|background(-color|-image)?|border(-(top|right|bottom|left|block|inline)(-(start|end))?)?(-color)?|outline(-color)?|box-shadow|text-shadow|text-decoration(-color)?|caret-color|accent-color|column-rule(-color)?|fill|stroke)$/';

	/**
	 * A sheet's text.
	 */
	public static function css( string $sheet ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/' . $sheet );
	}

	/**
	 * The text of a sheet's dependencies and the sheet, in load order.
	 */
	public static function withDependencies( string $sheet ): string {
		$css = '';
		foreach ( self::SHEETS[ $sheet ] as $dependency ) {
			$css .= self::css( $dependency );
		}
		return $css . self::css( $sheet );
	}

	/**
	 * The texts a sheet's tokens resolve in, label => [text, dark overrides]:
	 * the sheet after its dependencies, or, for a sheet listed in
	 * `PALETTES`, once per palette that maps its tokens.
	 *
	 * @return array<string, array{0: string, 1: array<string, string>}>
	 */
	public static function contexts( string $sheet ): array {
		if ( ! isset( self::PALETTES[ $sheet ] ) ) {
			return array( $sheet => array( self::withDependencies( $sheet ), self::darkOverrides( $sheet ) ) );
		}
		$out = array();
		foreach ( self::PALETTES[ $sheet ] as $palette ) {
			$out[ "{$sheet} in {$palette}" ] = array( self::withDependencies( $sheet ) . self::css( $palette ), array_merge( self::darkOverrides( $sheet ), self::darkOverrides( $palette ) ) );
		}
		return $out;
	}

	/**
	 * Every rule of a text, selector and declarations.
	 *
	 * @return array<int, array{0: string, 1: array<int, array{0: string, 1: string}>}>
	 */
	public static function rules( string $css ): array {
		$out = array();
		foreach ( CssSelectors::rules( $css ) as $rule ) {
			$out[] = array( trim( (string) preg_replace( '/\s+/', ' ', $rule['selector'] ) ), CssSelectors::declarations( $rule['body'] ) );
		}
		return $out;
	}

	/**
	 * One block's declarations, `property => value`, the last one winning.
	 *
	 * @return array<string, string>
	 */
	public static function block( string $css, string $selector ): array {
		$out = array();
		foreach ( self::rules( $css ) as list( $sel, $decls ) ) {
			if ( $sel !== $selector ) {
				continue;
			}
			foreach ( $decls as list( $property, $value ) ) {
				$out[ $property ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The dark overrides a sheet is drawn with: its dependencies' and its own.
	 *
	 * @return array<string, string>
	 */
	public static function darkOverrides( string $sheet ): array {
		$out = array();
		foreach ( array_merge( self::SHEETS[ $sheet ], array( $sheet ) ) as $one ) {
			foreach ( self::DARK[ $one ] ?? array() as $dark ) {
				$out = array_merge( $out, self::block( self::css( $one ), $dark ) );
			}
		}
		return $out;
	}

	/**
	 * Token => opaque hex, from the first value each token is given in the
	 * text, an alias (`--a: var(--b)`) resolved; then the overrides.
	 *
	 * @param string                $css       The text to read.
	 * @param array<string, string> $overrides Declarations that win.
	 * @return array<string, string>
	 */
	public static function palette( string $css, array $overrides = array() ): array {
		$values = array();
		foreach ( self::rules( $css ) as list( , $decls ) ) {
			foreach ( $decls as list( $property, $value ) ) {
				if ( 0 === strpos( $property, '--' ) && ! isset( $values[ $property ] ) ) {
					$values[ $property ] = $value;
				}
			}
		}
		$values = array_merge( $values, $overrides );
		$hex    = array();
		foreach ( $values as $token => $value ) {
			for ( $hops = 0; $hops < 5 && preg_match( '/^var\((--[\w-]+)\)$/', $value, $alias ); $hops++ ) {
				$value = $values[ $alias[1] ] ?? '';
			}
			if ( self::isHex( $value ) ) {
				$hex[ $token ] = $value;
			}
		}
		return $hex;
	}

	public static function isHex( string $value ): bool {
		return 1 === preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value );
	}

	/**
	 * Whether a value carries a colour: a colour, or a shadow drawn in one.
	 */
	public static function isColour( string $value ): bool {
		return 1 === preg_match( '/#[0-9a-f]{3,8}\b|\b(rgba?|hsla?)\(/i', $value );
	}

	/**
	 * WCAG 2's contrast ratio between two opaque hex colours.
	 */
	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	private static function luminance( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$lin = array();
		foreach ( array( 0, 2, 4 ) as $at ) {
			$c     = hexdec( substr( $hex, $at, 2 ) ) / 255;
			$lin[] = $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
	}
}
