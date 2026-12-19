<?php
/**
 * The dark palette overrides colours only, and every painted pair reads.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\CssPalette;
use WaitCast\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * Free Form Certificate's `DarkModeCssTest`, under this plugin's prefix:
 *
 * - Dark is light overridden: each dark block redefines colour tokens only,
 *   and every light colour.
 * - Every rule that paints a text colour and a ground in the same rule, and
 *   every rule that declares both halves of a token pair (the emergency
 *   levels), meets 4.5:1 (WCAG AA for body text) in the light theme and in
 *   the admin's dark.
 *
 * Measured only where both colours resolve to opaque hex values: a
 * translucent ground (the diagnostic card's) depends on what is under it. The
 * panel's configured colours are held to 3:1 when saved, by `Panel\Config`,
 * not here. A pair that
 * inheritance creates (a text token over its container's ground) is not seen;
 * a render with the real screen is what confirms one.
 *
 * Reads the sheets as text; no WordPress needed.
 *
 * @coversNothing
 */
final class DarkModeCssTest extends TestCase {

	/**
	 * Text token => ground token, measured in every rule that declares both:
	 * the pairs whose values change by class rather than by theme (the
	 * emergency levels, the panel's ground). Kept from CssColourTest, which
	 * this test and CssTokenReferenceTest replace.
	 */
	private const TOKEN_PAIRS = array(
		'--wc-level-ink' => '--wc-level-bg',
		'--wc-e-ink'     => '--wc-e-bg',
		'--wc-p-bg-ink'  => '--wc-p-bg',
	);

	private const MIN_RATIO = 4.5;

	/**
	 * The text elements a class of ours colours. Form controls are left out:
	 * core colours them under `.wp-core-ui`, so the dark rule that recolours
	 * them needs a class of weight, and no class of ours gives them a colour.
	 */
	private const TEXT_TAGS = array( 'h1', 'h2', 'h3', 'h4', 'p', 'label', 'legend', 'th', 'td', 'dt', 'dd', 'li', 'span', 'strong', 'small' );

	/**
	 * Measure every rule that paints a text colour on a ground, and every
	 * rule that declares both halves of a token pair.
	 *
	 * @param string                $css     The sheet's text.
	 * @param array<string, string> $palette Token => hex.
	 * @return array{0: int, 1: array<int, string>} How many pairs were measured, and the failing ones.
	 */
	private static function measure( string $css, array $palette ): array {
		$measured = 0;
		$failing  = array();
		foreach ( CssPalette::rules( $css ) as list( $selector, $decls ) ) {
			$map = array();
			foreach ( $decls as list( $property, $value ) ) {
				$map[ $property ] = $value;
			}
			$local   = array_filter( $map, array( CssPalette::class, 'isHex' ) );
			$resolve = static function ( string $value ) use ( $palette, $local ): ?string {
				if ( preg_match( '/^var\((--[\w-]+)\)$/', $value, $token ) ) {
					$value = $local[ $token[1] ] ?? $palette[ $token[1] ] ?? '';
				}
				return CssPalette::isHex( $value ) ? $value : null;
			};
			$pairs  = array();
			$ground = $map['background-color'] ?? $map['background'] ?? null;
			if ( isset( $map['color'] ) && null !== $ground ) {
				$pairs[ $map['color'] . ' on ' . $ground ] = array( $resolve( $map['color'] ), $resolve( $ground ) );
			}
			foreach ( self::TOKEN_PAIRS as $ink => $bg ) {
				if ( isset( $map[ $ink ], $map[ $bg ] ) ) {
					$pairs[ "{$ink} on {$bg}" ] = array( $resolve( $map[ $ink ] ), $resolve( $map[ $bg ] ) );
				}
			}
			foreach ( $pairs as $label => list( $fg, $bg ) ) {
				if ( null === $fg || null === $bg ) {
					continue;
				}
				++$measured;
				$ratio = CssPalette::contrast( $fg, $bg );
				if ( $ratio < self::MIN_RATIO ) {
					$failing[] = sprintf( '%s — %s: %.2f:1', $selector, $label, $ratio );
				}
			}
		}
		return array( $measured, $failing );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function darkBlocks(): array {
		$out = array();
		foreach ( CssPalette::DARK as $sheet => $blocks ) {
			foreach ( $blocks as $light => $dark ) {
				$out[ "{$sheet} {$dark}" ] = array( $sheet, $light, $dark );
			}
		}
		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function themes(): array {
		$out = array();
		foreach ( array_keys( CssPalette::SHEETS ) as $sheet ) {
			$out[ "{$sheet} light" ] = array( $sheet, 'light' );
			$out[ "{$sheet} dark" ]  = array( $sheet, 'dark' );
		}
		return $out;
	}

	/**
	 * @dataProvider darkBlocks
	 */
	public function test_the_dark_block_redefines_every_light_colour_and_colours_only( string $sheet, string $light_selector, string $dark_selector ): void {
		$css   = CssPalette::css( $sheet );
		$light = CssPalette::block( $css, $light_selector );
		$dark  = CssPalette::block( $css, $dark_selector );

		self::assertNotEmpty( $light, "{$sheet}: the light block {$light_selector} was not found." );
		self::assertNotEmpty( $dark, "{$sheet}: the dark block {$dark_selector} was not found." );

		foreach ( $dark as $name => $value ) {
			if ( 0 !== strpos( $name, '--' ) ) {
				continue; // A property the block paints with (`color-scheme`), not a token.
			}
			self::assertArrayHasKey( $name, $light, "{$name} is dark only; the dark block overrides the light tokens." );
			// `none` takes a light shadow away, which is still a colour decision.
			self::assertTrue( CssPalette::isColour( $value ) || 'none' === $value, "{$name} is not a colour; the dark block overrides colours only." );
		}
		$colours = array_keys( array_filter( $light, array( CssPalette::class, 'isColour' ) ) );
		$missing = array_values( array_diff( $colours, array_keys( $dark ) ) );
		self::assertSame( array(), $missing, 'A light colour the dark theme would inherit.' );
	}

	/**
	 * @dataProvider themes
	 */
	public function test_every_painted_pair_meets_aa( string $sheet, string $theme ): void {
		$failing = array();
		foreach ( CssPalette::contexts( $sheet ) as $label => list( $text, $dark ) ) {
			$palette           = CssPalette::palette( $text, 'dark' === $theme ? $dark : array() );
			list( , $found )   = self::measure( CssPalette::css( $sheet ), $palette );
			foreach ( $found as $pair ) {
				$failing[] = "{$label}: {$pair}";
			}
		}

		self::assertSame( array(), $failing );
	}

	/**
	 * The pair scan's self-check: across the sheets it measures something in
	 * each theme, so a reader that resolves nothing fails rather than passes.
	 */
	public function test_the_pair_scan_measures_in_both_themes(): void {
		$counts = array(
			'light' => 0,
			'dark'  => 0,
		);
		foreach ( array_keys( CssPalette::SHEETS ) as $sheet ) {
			foreach ( array_keys( $counts ) as $theme ) {
				foreach ( CssPalette::contexts( $sheet ) as list( $text, $dark ) ) {
					list( $count )      = self::measure( CssPalette::css( $sheet ), CssPalette::palette( $text, 'dark' === $theme ? $dark : array() ) );
					$counts[ $theme ] += $count;
				}
			}
		}

		self::assertGreaterThan( 0, $counts['light'], 'The light pair scan measured nothing.' );
		self::assertGreaterThan( 0, $counts['dark'], 'The dark pair scan measured nothing.' );

		$admin = CssPalette::css( 'admin.css' );
		preg_match_all( '/\.wc-emergency-level\.is-level-(\w+)\s*,/', $admin, $levels );
		self::assertNotEmpty( $levels[1], 'No emergency level was found.' );
		foreach ( $levels[1] as $level ) {
			$block = CssPalette::block( $admin, ".wc-emergency-level.is-level-{$level}, .wc-alerts-screen.is-level-{$level}" );
			self::assertArrayHasKey( '--wc-level-ink', $block, "The {$level} level declares no ink." );
			self::assertArrayHasKey( '--wc-level-bg', $block, "The {$level} level declares no ground." );
		}
	}

	public function test_a_pair_below_aa_fails_in_either_theme(): void {
		$css = ':root { --wc-ink: #777777; --wc-ground: #888888; } .a { color: var(--wc-ink); background: var(--wc-ground); }';
		list( $count, $failing ) = self::measure( $css, CssPalette::palette( $css ) );
		self::assertSame( 1, $count );
		self::assertCount( 1, $failing, 'A light pair below 4.5:1 must fail.' );

		$ok = ':root { --wc-ink: #000000; --wc-ground: #ffffff; } .a { color: var(--wc-ink); background: var(--wc-ground); }';
		list( , $failing ) = self::measure( $ok, CssPalette::palette( $ok ) );
		self::assertSame( array(), $failing );

		$dark = $ok . ' :root.d { --wc-ink: #eeeeee; }';
		list( , $failing ) = self::measure( $ok, CssPalette::palette( $ok, CssPalette::block( $dark, ':root.d' ) ) );
		self::assertCount( 1, $failing, 'A dark pair below 4.5:1 must fail.' );

		$levels = '.l.is-x { --wc-level-bg: #ffd400; --wc-level-ink: #fff; }';
		list( , $failing ) = self::measure( $levels, array() );
		self::assertCount( 1, $failing, 'A token pair below 4.5:1 must fail.' );
	}

	/**
	 * A dark rule that recolours bare elements (`p`, `li`, `td`) weighs no
	 * class of ours: its theme part sits inside `:where()`. Otherwise it
	 * outweighs every class that sets its own colour token, and the dark
	 * theme repaints a muted note, an error or a status line in the body ink
	 * (#607).
	 */
	public function test_a_dark_rule_on_bare_elements_weighs_no_class(): void {
		$css     = CssPalette::css( 'admin.css' );
		$checked = 0;
		$heavy   = array();
		foreach ( CssSelectors::rules( $css ) as $rule ) {
			if ( false === strpos( $rule['selector'], 'wc-admin-dark' ) || ! self::paintsText( $rule['body'] ) ) {
				continue;
			}
			foreach ( CssSelectors::split_list( $rule['selector'] ) as $selector ) {
				if ( ! self::bareSubject( $selector ) ) {
					continue;
				}
				++$checked;
				if ( ! self::weightless( $selector ) ) {
					$heavy[] = $selector;
				}
			}
		}
		self::assertGreaterThan( 0, $checked, 'The scan found no dark rule on bare elements; the repaint moved or the scan broke.' );
		self::assertSame( array(), $heavy, 'A dark rule on bare elements outweighs the classes that set their own colour.' );

		self::assertFalse( self::weightless( ':root.wc-admin-dark .waitcast-admin p' ), 'A class-weighted repaint must fail.' );
		self::assertTrue( self::weightless( ':where(:root.wc-admin-dark .waitcast-admin) :is(p, li)' ) );
		self::assertTrue( self::bareSubject( ':root.wc-admin-dark .waitcast-admin :is(p, li)' ) );
		self::assertFalse( self::bareSubject( ':root.wc-admin-dark .waitcast-admin .description' ) );
	}

	/**
	 * Whether a rule body declares `color`.
	 *
	 * @param string $body A rule's body.
	 */
	private static function paintsText( string $body ): bool {
		foreach ( CssSelectors::declarations( $body ) as $declaration ) {
			if ( 'color' === $declaration[0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a selector's subject is text element names alone: `p`, or `:is(p, li)`.
	 *
	 * @param string $selector One selector.
	 */
	private static function bareSubject( string $selector ): bool {
		$subject = (string) preg_replace( '/^.*[\s>+~](?![^(]*\))/', '', trim( $selector ) );
		$tag     = '(?:' . implode( '|', self::TEXT_TAGS ) . ')';
		return 1 === preg_match( '/^(?:' . $tag . '|:is\(\s*' . $tag . '(?:\s*,\s*' . $tag . ')*\s*\))$/', $subject );
	}

	/**
	 * Whether everything before the subject sits inside `:where()`.
	 *
	 * @param string $selector One selector.
	 */
	private static function weightless( string $selector ): bool {
		return 1 === preg_match( '/^:where\([^()]*(?:\([^()]*\)[^()]*)*\)\s+[^.#\[]*$/', trim( $selector ) );
	}
}
