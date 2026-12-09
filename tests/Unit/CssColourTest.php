<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The stylesheets' colour contract (#312), ported from Total Mail Queue's
 * `ColorTokensTest` and widened to every sheet under `assets/css`.
 *
 * - A colour literal lives only in a custom property's value: a literal in a
 *   painting property is a colour no theme and no token can reach.
 * - Every `var(--wc-*)` without a fallback names a property the sheet, or a
 *   sheet it depends on, declares: an undeclared one drops the whole
 *   declaration in silence.
 * - The admin's dark block redefines colour tokens only, and every light one.
 * - Every rule that paints a text colour on a ground, and every rule that
 *   declares both halves of a listed token pair (the emergency levels), meets
 *   4.5:1 (WCAG AA for body text), in the light theme and in the admin's dark.
 *
 * Measured only where both colours are opaque hex values: a translucent ground
 * (the diagnostic card's) depends on what is under it, which a stylesheet
 * cannot say. The panel's configured colours are held to 3:1 when saved, by
 * `Panel\Config`, not here.
 *
 * Reads the sheets as text; no WordPress needed.
 *
 * @coversNothing
 */
final class CssColourTest extends TestCase {

	/**
	 * Every source sheet => the sheets it is enqueued after, whose
	 * properties it may read (`wp_enqueue_style()` dependencies).
	 */
	private const SHEETS = array(
		'admin-chrome.css'        => array(),
		'admin-media-private.css' => array(),
		'admin.css'               => array(),
		'console.css'             => array(),
		'device.css'              => array(),
		'follow.css'              => array(),
		'issuer.css'              => array( 'device.css' ),
		'panel.css'               => array( 'device.css' ),
	);

	/**
	 * The sheets with a dark theme => its token block, whose declarations
	 * override the light ones.
	 */
	private const DARK = array(
		'admin.css' => ':root.wc-admin-dark .waitcast-admin',
	);

	/**
	 * The admin's light token block, the one the dark block overrides.
	 */
	private const ADMIN_LIGHT = '.waitcast-admin';

	/**
	 * Text token => ground token, measured in every rule that declares both:
	 * the pairs whose values change by class rather than by theme.
	 */
	private const TOKEN_PAIRS = array(
		'--wc-level-ink' => '--wc-level-bg',
		'--wc-e-ink'     => '--wc-e-bg',
		'--wc-p-bg-ink'  => '--wc-p-bg',
	);

	/**
	 * Properties whose value is, or carries, a colour.
	 */
	private const COLOR_PROPERTIES = '/^(color|background(-color|-image)?|border(-(top|right|bottom|left|block|inline)(-(start|end))?)?(-color)?|outline(-color)?|box-shadow|text-shadow|text-decoration(-color)?|caret-color|accent-color|column-rule(-color)?|fill|stroke)$/';

	private const MIN_RATIO = 4.5;

	private static function path( string $sheet ): string {
		return dirname( __DIR__, 2 ) . '/assets/css/' . $sheet;
	}

	/**
	 * A sheet without its comments.
	 */
	private static function css( string $sheet ): string {
		return self::strip( (string) file_get_contents( self::path( $sheet ) ) );
	}

	private static function strip( string $css ): string {
		return (string) preg_replace( '#/\*.*?\*/#s', '', $css );
	}

	/**
	 * The openings of block at-rules (`@media`, `@supports`, `@keyframes`),
	 * whose inner rules are read as ordinary rules.
	 */
	private const AT_BLOCK = '/@[\w-]+[^{;]*\{/';

	/**
	 * Every rule of a sheet's text: its selector and its declarations, in
	 * order, a property set twice kept twice.
	 *
	 * @return list<array{0:string,1:list<array{0:string,1:string}>}>
	 */
	private static function rules( string $css ): array {
		$flat = (string) preg_replace( self::AT_BLOCK, '', $css );
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $flat, $m, PREG_SET_ORDER );
		$rules = array();
		foreach ( $m as $rule ) {
			// A data URL holds no `;`, so it never splits a declaration.
			preg_match_all( '/(--[\w-]+|[\w-]+)\s*:\s*([^;]+)/', $rule[2], $decls, PREG_SET_ORDER );
			$list = array();
			foreach ( $decls as $d ) {
				$list[] = array( $d[1], trim( $d[2] ) );
			}
			$rules[] = array( trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) ), $list );
		}
		return $rules;
	}

	/**
	 * The painting declarations of a sheet's text that hold a colour literal.
	 *
	 * @return list<string>
	 */
	private static function literals( string $css ): array {
		$found = array();
		foreach ( self::rules( $css ) as list( $selector, $decls ) ) {
			foreach ( $decls as list( $property, $value ) ) {
				if ( ! preg_match( self::COLOR_PROPERTIES, $property ) ) {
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
	 * @return list<string>
	 */
	private static function undeclared( string $css, string $declares ): array {
		preg_match_all( '/(--wc-[\w-]+)\s*:/', $declares, $own );
		preg_match_all( '/var\(\s*(--wc-[\w-]+)\s*\)/', $css, $read );
		return array_values( array_unique( array_diff( $read[1], $own[1] ) ) );
	}

	/**
	 * Token => opaque hex, from the first value each token is given in the
	 * text, an alias (`--a: var(--b)`) resolved; then the overrides.
	 *
	 * @param string                $css       The text to read.
	 * @param array<string,string>  $overrides Declarations that win.
	 * @return array<string,string>
	 */
	private static function palette( string $css, array $overrides = array() ): array {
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

	/**
	 * One block's declarations, `property => value`, the last one winning.
	 *
	 * @return array<string,string>
	 */
	private static function block( string $css, string $selector ): array {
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

	private static function isHex( string $value ): bool {
		return 1 === preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value );
	}

	/**
	 * Whether a value carries a colour: a colour, or a shadow drawn in one.
	 */
	private static function isColour( string $value ): bool {
		return 1 === preg_match( '/#[0-9a-f]{3,8}\b|\b(rgba?|hsla?)\(/i', $value );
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

	private static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * Measure every rule that paints a text colour on a ground, and every
	 * rule that declares both halves of a token pair.
	 *
	 * @param string               $css     The sheet's text.
	 * @param array<string,string> $palette Token => hex.
	 * @return array{0:int,1:list<string>} How many pairs were measured, and the failing ones.
	 */
	private static function measure( string $css, array $palette ): array {
		$measured = 0;
		$failing  = array();
		$resolve  = static function ( string $value, array $local ) use ( $palette ): ?string {
			if ( preg_match( '/^var\((--[\w-]+)\)$/', $value, $token ) ) {
				$value = $local[ $token[1] ] ?? $palette[ $token[1] ] ?? '';
			}
			return self::isHex( $value ) ? $value : null;
		};
		foreach ( self::rules( $css ) as list( $selector, $decls ) ) {
			$map = array();
			foreach ( $decls as list( $property, $value ) ) {
				$map[ $property ] = $value;
			}
			$local = array_filter( $map, array( self::class, 'isHex' ) );
			$pairs = array();
			$bg    = $map['background-color'] ?? $map['background'] ?? null;
			if ( isset( $map['color'] ) && null !== $bg ) {
				$pairs[ $map['color'] . ' on ' . $bg ] = array( $resolve( $map['color'], $local ), $resolve( $bg, $local ) );
			}
			foreach ( self::TOKEN_PAIRS as $ink => $ground ) {
				if ( isset( $map[ $ink ], $map[ $ground ] ) ) {
					$pairs[ "{$ink} on {$ground}" ] = array( $resolve( $map[ $ink ], $local ), $resolve( $map[ $ground ], $local ) );
				}
			}
			foreach ( $pairs as $label => list( $fg, $ground ) ) {
				if ( null === $fg || null === $ground ) {
					continue;
				}
				++$measured;
				$ratio = self::contrast( $fg, $ground );
				if ( $ratio < self::MIN_RATIO ) {
					$failing[] = sprintf( '%s — %s: %.2f:1', $selector, $label, $ratio );
				}
			}
		}
		return array( $measured, $failing );
	}

	/**
	 * The text of a sheet's dependencies and the sheet, in load order.
	 */
	private static function withDependencies( string $sheet ): string {
		$css = '';
		foreach ( self::SHEETS[ $sheet ] as $dependency ) {
			$css .= self::css( $dependency );
		}
		return $css . self::css( $sheet );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function sheets(): array {
		$out = array();
		foreach ( array_keys( self::SHEETS ) as $sheet ) {
			$out[ $sheet ] = array( $sheet );
		}
		return $out;
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function themes(): array {
		$out = array();
		foreach ( array_keys( self::SHEETS ) as $sheet ) {
			$out[ "{$sheet} light" ] = array( $sheet, 'light' );
			if ( isset( self::DARK[ $sheet ] ) ) {
				$out[ "{$sheet} dark" ] = array( $sheet, 'dark' );
			}
		}
		return $out;
	}

	public function test_the_list_names_every_source_sheet(): void {
		$found = array();
		foreach ( (array) glob( self::path( '*.css' ) ) as $file ) {
			if ( ! str_ends_with( (string) $file, '.min.css' ) ) {
				$found[] = basename( (string) $file );
			}
		}
		sort( $found );

		self::assertNotEmpty( $found, 'Listing assets/css collapsed.' );
		self::assertSame( $found, array_keys( self::SHEETS ), 'A sheet joins SHEETS, with the sheets it is enqueued after.' );
	}

	/**
	 * The scan's self-check: the rules read are recounted by their braces,
	 * so a parser that reads nothing fails rather than reports a clean sheet.
	 *
	 * @dataProvider sheets
	 */
	public function test_the_scan_reads_every_rule( string $sheet ): void {
		$css   = self::css( $sheet );
		$count = substr_count( $css, '{' ) - (int) preg_match_all( self::AT_BLOCK, $css );

		self::assertGreaterThan( 0, $count, "{$sheet} has no rule." );
		self::assertCount( $count, self::rules( $css ), "The rule scan of {$sheet} lost rules." );
	}

	/**
	 * @dataProvider sheets
	 */
	public function test_a_colour_literal_lives_only_in_a_custom_property( string $sheet ): void {
		self::assertSame( array(), self::literals( self::css( $sheet ) ), 'Declare the colour as a --wc-* property and read it with var().' );
	}

	/**
	 * @dataProvider sheets
	 */
	public function test_every_property_read_is_declared( string $sheet ): void {
		self::assertSame(
			array(),
			self::undeclared( self::css( $sheet ), self::withDependencies( $sheet ) ),
			'An undeclared custom property drops the whole declaration.'
		);
	}

	public function test_the_admin_dark_block_redefines_every_light_colour_and_colours_only(): void {
		$css   = self::css( 'admin.css' );
		$light = self::block( $css, self::ADMIN_LIGHT );
		$dark  = self::block( $css, self::DARK['admin.css'] );

		self::assertNotEmpty( $light, 'The light token block was not found.' );
		self::assertNotEmpty( $dark, 'The dark token block was not found.' );

		foreach ( $dark as $name => $value ) {
			if ( 0 !== strpos( $name, '--' ) ) {
				continue; // A property the block paints with, read from its tokens.
			}
			self::assertArrayHasKey( $name, $light, "{$name} is dark only; the dark block overrides the light tokens." );
			// `none` takes a light shadow away, which is still a colour decision.
			self::assertTrue( self::isColour( $value ) || 'none' === $value, "{$name} is not a colour; the dark block overrides colours only." );
		}
		$colours = array_keys( array_filter( $light, array( self::class, 'isColour' ) ) );
		self::assertSame( array(), array_values( array_diff( $colours, array_keys( $dark ) ) ), 'A light colour the dark theme would inherit.' );
	}

	/**
	 * @dataProvider themes
	 */
	public function test_every_painted_pair_meets_aa( string $sheet, string $theme ): void {
		$css       = self::css( $sheet );
		$overrides = 'dark' === $theme ? self::block( $css, self::DARK[ $sheet ] ) : array();
		$palette   = self::palette( self::withDependencies( $sheet ), $overrides );

		list( , $failing ) = self::measure( $css, $palette );

		self::assertSame( array(), $failing );
	}

	/**
	 * The pair scan's self-check: across the sheets it measures something in
	 * each theme, and every level of the emergency palette.
	 */
	public function test_the_pair_scan_measures(): void {
		$light = 0;
		foreach ( array_keys( self::SHEETS ) as $sheet ) {
			list( $count ) = self::measure( self::css( $sheet ), self::palette( self::withDependencies( $sheet ) ) );
			$light        += $count;
		}
		$admin       = self::css( 'admin.css' );
		list( $dark ) = self::measure( $admin, self::palette( $admin, self::block( $admin, self::DARK['admin.css'] ) ) );

		self::assertGreaterThan( 0, $light, 'The light pair scan measured nothing.' );
		self::assertGreaterThan( 0, $dark, 'The dark pair scan measured nothing.' );

		preg_match_all( '/\.wc-emergency-level\.is-level-(\w+)\s*,/', $admin, $levels );
		self::assertNotEmpty( $levels[1], 'No emergency level was found.' );
		foreach ( $levels[1] as $level ) {
			$block = self::block( $admin, ".wc-emergency-level.is-level-{$level}, .wc-alerts-screen.is-level-{$level}" );
			self::assertArrayHasKey( '--wc-level-ink', $block, "The {$level} level declares no ink." );
			self::assertArrayHasKey( '--wc-level-bg', $block, "The {$level} level declares no ground." );
		}
	}

	/**
	 * Each detector fires on a planted defect, so a clean result means a
	 * clean sheet and not a blind scan.
	 */
	public function test_each_detector_fires_on_a_planted_defect(): void {
		$literal = self::strip( '.a { color: #123456; } .b { border: 1px solid red; } .c { --wc-x: #fff; background: var(--wc-x); }' );
		self::assertCount( 2, self::literals( $literal ) );

		self::assertSame( array( '--wc-gone' ), self::undeclared( '.a { color: var(--wc-gone); background: var(--wc-soft, #fff); }', '.a { --wc-here: #000; }' ) );

		$css = ':root { --wc-ink: #777777; --wc-ground: #888888; } .a { color: var(--wc-ink); background: var(--wc-ground); }';
		list( $count, $failing ) = self::measure( $css, self::palette( $css ) );
		self::assertSame( 1, $count );
		self::assertCount( 1, $failing, 'A light pair below 4.5:1 must fail.' );

		$dark = $css . ' :root.dark { --wc-ink: #333333; }';
		list( , $failing ) = self::measure( $css, self::palette( $css, self::block( $dark, ':root.dark' ) ) );
		self::assertCount( 1, $failing, 'A dark pair below 4.5:1 must fail.' );

		$levels = '.l.is-x { --wc-level-bg: #ffd400; --wc-level-ink: #fff; }';
		list( , $failing ) = self::measure( $levels, array() );
		self::assertCount( 1, $failing, 'A token pair below 4.5:1 must fail.' );
	}
}
