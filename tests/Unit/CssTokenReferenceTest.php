<?php
/**
 * A colour lives in a token, and every token read is declared.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\CssPalette;
use WaitCast\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * Free Form Certificate's `CssTokenReferenceTest` and the literal half of its
 * `AdminStylesheetTokensTest`, under this plugin's prefix:
 *
 * - A colour literal lives only in a custom property's value. A literal in a
 *   painting property is a colour no theme reaches, which is how a light
 *   colour survives in the dark theme.
 * - Every `var(--wc-*)` without a fallback names a property the sheet, or a
 *   sheet it is enqueued after, declares. An undeclared one drops the whole
 *   declaration, in silence.
 *
 * Reads the sheets as text; no WordPress needed.
 *
 * @coversNothing
 */
final class CssTokenReferenceTest extends TestCase {

	/**
	 * The painting declarations of a text that hold a colour literal.
	 *
	 * @return array<int, string>
	 */
	private static function literals( string $css ): array {
		$found = array();
		foreach ( CssPalette::rules( $css ) as list( $selector, $decls ) ) {
			foreach ( $decls as list( $property, $value ) ) {
				if ( ! preg_match( CssPalette::COLOR_PROPERTIES, $property ) ) {
					continue;
				}
				$bare = (string) preg_replace( array( '/url\([^)]*\)/', '/var\([^)]*\)/' ), '', $value );
				if ( preg_match( '/#[0-9a-f]{3,8}\b|\b(rgba?|hsla?|hwb|lab|lch|oklab|oklch)\(|\b(white|black|red|green|blue|orange|yellow|purple|gray|grey|silver|navy|maroon|teal|olive|lime|aqua|fuchsia)\b/i', $bare ) ) {
					$found[] = "{$selector} { {$property}: {$value} }";
				}
			}
		}
		return $found;
	}

	/**
	 * The `var(--wc-*)` reads without a fallback that nothing declares.
	 *
	 * @param string $css      The sheet's text.
	 * @param string $declares The text of the sheet and its dependencies.
	 * @return array<int, string>
	 */
	private static function undeclared( string $css, string $declares ): array {
		preg_match_all( '/(--wc-[\w-]+)\s*:/', $declares, $own );
		preg_match_all( '/var\(\s*(--wc-[\w-]+)\s*\)/', $css, $read );
		return array_values( array_unique( array_diff( $read[1], $own[1] ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function sheets(): array {
		$out = array();
		foreach ( array_keys( CssPalette::SHEETS ) as $sheet ) {
			$out[ $sheet ] = array( $sheet );
		}
		return $out;
	}

	public function test_the_list_names_every_source_sheet(): void {
		$found = array_map( 'basename', CssSelectors::sheets() );
		sort( $found );

		self::assertNotEmpty( $found, 'Listing assets/css collapsed.' );
		self::assertSame( $found, array_keys( CssPalette::SHEETS ), 'A sheet joins CssPalette::SHEETS, with the sheets it is enqueued after.' );
	}

	/**
	 * @dataProvider sheets
	 */
	public function test_a_colour_literal_lives_only_in_a_custom_property( string $sheet ): void {
		self::assertSame( array(), self::literals( CssPalette::css( $sheet ) ), 'Declare the colour as a --wc-* property and read it with var().' );
	}

	/**
	 * @dataProvider sheets
	 */
	public function test_every_property_read_is_declared( string $sheet ): void {
		foreach ( CssPalette::contexts( $sheet ) as $label => list( $declares ) ) {
			self::assertSame(
				array(),
				self::undeclared( CssPalette::css( $sheet ), $declares ),
				"{$label}: an undeclared custom property drops the whole declaration."
			);
		}
	}

	/**
	 * Each detector fires on a planted defect, so a clean result means a
	 * clean sheet and not a blind scan.
	 */
	public function test_each_detector_fires_on_a_planted_defect(): void {
		$css = '.a { color: #123456; } .b { border: 1px solid red; } .c { --wc-x: #fff; background: var(--wc-x); } .d { background: url("data:image/svg+xml;charset=x,%23fff"); }';
		self::assertCount( 2, self::literals( $css ) );

		self::assertSame( array( '--wc-gone' ), self::undeclared( '.a { color: var(--wc-gone); background: var(--wc-soft, #fff); }', '.a { --wc-here: #000; }' ) );
	}
}
