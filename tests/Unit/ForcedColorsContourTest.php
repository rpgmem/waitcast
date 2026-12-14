<?php
/**
 * A control or badge whose only boundary was its background needs a contour in
 * forced-colors mode.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * Free Form Certificate's forced-colors contour guard (#1165 there), under
 * this plugin's prefix.
 *
 * In forced-colors mode the user agent forces `color`, `background-color`
 * and `border-color` to the system colours and discards `box-shadow`. A
 * component whose only boundary was its background stops having one: FFC
 * measured it in Chromium, where five status badges collapsed into one and the
 * primary button became a word with no outline.
 *
 * The guard blocks at zero: every control or badge selector that declares a
 * background and no contour must be covered by an
 * `@media (forced-colors: active)` rule. Exceptions go in `ALLOWED` with the
 * reason. Only controls and badges are held: a decorative ground (a page, a
 * card, a veil) costs nothing when it goes.
 *
 * Three traps FFC's first measurement fell into, kept here: a focus ring is
 * not a contour, a border on one side is one, and the category needs a
 * segment boundary (`stage` is not a `tag`).
 *
 * What it does not see: whether the contour is the right system colour for
 * the role, or how a real Windows machine renders it; it reads declarations.
 *
 * @coversNothing
 */
final class ForcedColorsContourTest extends TestCase {

	/**
	 * Selectors left without a contour rule, each with its reason.
	 *
	 * @var array<string, string>
	 */
	private const ALLOWED = array();

	/**
	 * A category token must be a whole segment, not a fragment.
	 */
	private const CONTROL = '/(?:^|[-.\s])(?:btn|button)(?:[-.\s]|$)/';
	private const BADGE   = '/(?:^|[-.\s])(?:status|badge|pill|tag|chip)(?:[-.\s]|$)/';

	/**
	 * States: what they declare does not describe the component at rest.
	 */
	private const STATE = '/:(hover|focus|focus-visible|focus-within|active|visited|disabled|checked|target)\b/';

	/**
	 * Reduces a selector to the component: no pseudo-element, no state.
	 *
	 * @param string $selector A single selector.
	 * @return string
	 */
	private function component( string $selector ): string {
		$s = (string) preg_replace( '/::[\w-]+(\([^)]*\))?/', '', $selector );
		$s = (string) preg_replace( self::STATE . 'u', '', $s );

		return trim( (string) preg_replace( '/\s+/', ' ', $s ) );
	}

	/**
	 * Scans the sheets: who has a background, who has a contour, who has a
	 * forced-colors rule.
	 *
	 * @return array{background: array<string, true>, contour: array<string, true>, forced: array<string, true>, rules: int}
	 */
	private function scan(): array {
		$background = array();
		$contour    = array();
		$forced     = array();
		$count      = 0;

		foreach ( CssSelectors::sheets() as $path ) {
			$css = (string) file_get_contents( $path );

			// The selectors that live inside a `forced-colors` block.
			foreach ( $this->forced_blocks( $css ) as $block ) {
				foreach ( CssSelectors::of( '@media x {' . $block . '}' ) as $one ) {
					$forced[ $this->component( $one ) ] = true;
				}
			}

			// …and the rest is read WITHOUT those blocks. Without this the guard
			// sabotages itself: the very border it demands starts counting as a
			// contour, the component stops looking like it needs one, and
			// deleting the rule later would no longer fail.
			foreach ( CssSelectors::rules( $this->without_forced_blocks( $css ) ) as $rule ) {
				++$count;
				$declarations = array();
				foreach ( explode( ';', $rule['body'] ) as $declaration ) {
					if ( ! str_contains( $declaration, ':' ) ) {
						continue;
					}
					[ $property, $value ] = explode( ':', $declaration, 2 );
					$declarations[]       = array( strtolower( trim( $property ) ), trim( $value ) );
				}

				foreach ( CssSelectors::split_list( $rule['selector'] ) as $one ) {
					$is_state  = 1 === preg_match( self::STATE, $one );
					$component = $this->component( $one );
					if ( '' === $component || $is_state ) {
						continue;
					}

					foreach ( $declarations as [$property, $value] ) {
						$first = strtok( $value, ' ' ) ?: '';

						if ( in_array( $property, array( 'background', 'background-color' ), true )
							&& ! in_array( $first, array( 'none', 'transparent', 'inherit', 'initial', 'unset' ), true )
							&& ! str_starts_with( $first, 'url(' ) ) {
							$background[ $component ] = true;
						}

						$paints_edge = ( 'border' === $property && 'none' !== $first && '0' !== $first )
							|| ( 1 === preg_match( '/^border-(top|right|bottom|left)(-(width|style))?$/', $property )
								&& ! in_array( $value, array( '0', 'none', '0px' ), true ) )
							|| ( in_array( $property, array( 'border-width', 'border-style' ), true )
								&& ! in_array( $value, array( '0', 'none', '0px' ), true ) );

						if ( $paints_edge ) {
							$contour[ $component ] = true;
						}
					}
				}
			}
		}

		return array(
			'background' => $background,
			'contour'    => $contour,
			'forced'     => $forced,
			'rules'      => $count,
		);
	}

	/**
	 * The sheet with the `forced-colors` blocks removed.
	 *
	 * @param string $css Sheet contents.
	 * @return string
	 */
	private function without_forced_blocks( string $css ): string {
		$clean = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		while ( preg_match( '/@media[^{]*forced-colors[^{]*\{/', $clean, $m, PREG_OFFSET_CAPTURE ) ) {
			$start = (int) $m[0][1];
			$i     = $start + strlen( $m[0][0] );
			$depth = 1;
			$len   = strlen( $clean );
			while ( $i < $len && $depth > 0 ) {
				if ( '{' === $clean[ $i ] ) {
					++$depth;
				} elseif ( '}' === $clean[ $i ] ) {
					--$depth;
				}
				++$i;
			}
			$clean = substr( $clean, 0, $start ) . substr( $clean, $i );
		}

		return $clean;
	}

	/**
	 * Bodies of a sheet's `@media (forced-colors: active)` blocks.
	 *
	 * @param string $css Sheet contents.
	 * @return array<int, string>
	 */
	private function forced_blocks( string $css ): array {
		$css   = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$found = array();
		$at    = 0;

		while ( preg_match( '/@media[^{]*forced-colors[^{]*\{/', $css, $m, PREG_OFFSET_CAPTURE, $at ) ) {
			$open  = (int) $m[0][1] + strlen( $m[0][0] );
			$depth = 1;
			$i     = $open;
			$len   = strlen( $css );
			while ( $i < $len && $depth > 0 ) {
				if ( '{' === $css[ $i ] ) {
					++$depth;
				} elseif ( '}' === $css[ $i ] ) {
					--$depth;
				}
				++$i;
			}
			$found[] = substr( $css, $open, $i - $open - 1 );
			$at      = $i;
		}

		return $found;
	}

	/**
	 * Every control and badge without a contour has a forced-colors rule.
	 *
	 * @return void
	 */
	public function test_every_control_and_badge_without_a_contour_has_a_forced_colors_rule(): void {
		$scan    = $this->scan();
		$missing = array();

		foreach ( array_keys( $scan['background'] ) as $component ) {
			if ( isset( $scan['contour'][ $component ] ) || isset( self::ALLOWED[ $component ] ) ) {
				continue;
			}
			$is_target = 1 === preg_match( self::CONTROL, $component )
				|| 1 === preg_match( self::BADGE, $component );
			if ( $is_target && ! isset( $scan['forced'][ $component ] ) ) {
				$missing[] = $component;
			}
		}

		sort( $missing );

		$this->assertSame(
			array(),
			$missing,
			"Control or badge that declares a background, declares no contour and has no "
				. "`@media (forced-colors: active)` rule. In forced-colors mode it loses its "
				. "boundary and stops being a component. Add the rule to the same sheet "
				. "(`ButtonText` for what is clicked, `CanvasText` for what is read), or "
				. "record it in ALLOWED with the reason:\n" . implode( "\n", $missing )
		);
	}

	/**
	 * Every ALLOWED entry still exists and carries a reason.
	 *
	 * @return void
	 */
	public function test_every_allowed_selector_still_exists_and_carries_a_reason(): void {
		$scan     = $this->scan();
		$problems = array();

		foreach ( self::ALLOWED as $component => $reason ) {
			if ( strlen( trim( $reason ) ) < 15 ) {
				$problems[] = "{$component}: no written reason.";
			}
			if ( ! isset( $scan['background'][ $component ] ) ) {
				$problems[] = "{$component}: no longer declares a background — drop it from ALLOWED.";
			}
		}

		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	/**
	 * A focus ring does not count as a permanent contour: the admin's
	 * primary button has a ground, an outline on focus and no border of its
	 * own at rest, and that is why it needs the forced-colors rule.
	 *
	 * @return void
	 */
	public function test_a_focus_ring_is_not_a_permanent_contour(): void {
		$scan = $this->scan();

		$this->assertArrayHasKey( '.waitcast-admin .wc-btn-primary', $scan['background'] );
		$this->assertArrayNotHasKey( '.waitcast-admin .wc-btn-primary', $scan['contour'] );
		$this->assertArrayHasKey( '.waitcast-admin .wc-btn-primary', $scan['forced'] );
	}

	/**
	 * A border on one side only is a contour.
	 *
	 * @return void
	 */
	public function test_a_single_side_border_counts_as_a_contour(): void {
		$scan = $this->scan();

		$this->assertArrayHasKey( '.wc-sound-notice', $scan['background'] );
		$this->assertArrayHasKey( '.wc-sound-notice', $scan['contour'], '`border-left` is a contour.' );
	}

	/**
	 * The scan did not collapse: the rules it read are recounted by their
	 * braces, outside the forced-colors blocks and the keyframes, and every
	 * forced-colors block is read.
	 *
	 * @return void
	 */
	public function test_the_scan_still_reads_the_stylesheets(): void {
		$scan   = $this->scan();
		$count  = 0;
		$blocks = 0;

		foreach ( CssSelectors::sheets() as $path ) {
			$raw  = (string) file_get_contents( $path );
			$css  = $this->without_forced_blocks( $raw );
			$css  = (string) preg_replace( '/@keyframes[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/', '', $css );
			$count += substr_count( $css, '{' ) - (int) preg_match_all( '/@[\w-]+[^{;]*\{/', $css );
			$blocks += (int) preg_match_all( '/@media[^{]*forced-colors/', (string) preg_replace( '#/\*.*?\*/#s', '', $raw ) );
		}

		$this->assertGreaterThan( 0, $count, 'No rule was found.' );
		$this->assertSame( $count, $scan['rules'], 'The scan lost rules.' );
		$this->assertGreaterThan( 0, $blocks, 'No forced-colors block was found.' );
		$this->assertNotEmpty( $scan['forced'], 'The scan lost the forced-colors blocks.' );
	}

	/**
	 * The forced-colors blocks are read apart and kept out of the rest, on
	 * synthetic CSS, so the guard's own fix cannot count as a contour.
	 *
	 * @return void
	 */
	public function test_forced_blocks_are_read_apart(): void {
		$css = '.wc-x-badge { background: var(--wc-a); } /* @media (forced-colors: active) { .wc-z {} } */ @media (forced-colors: active) { .wc-y-btn { border: 1px solid ButtonText; } }';

		$this->assertStringNotContainsString( 'wc-y-btn', $this->without_forced_blocks( $css ) );
		$this->assertStringContainsString( 'wc-x-badge', $this->without_forced_blocks( $css ) );
		$this->assertCount( 1, $this->forced_blocks( $css ), 'A commented block is not a block.' );
		$this->assertStringContainsString( 'wc-y-btn', $this->forced_blocks( $css )[0] );
	}

	/**
	 * The category matches a segment, not a fragment of a word.
	 *
	 * @return void
	 */
	public function test_the_category_matches_a_whole_segment(): void {
		$this->assertSame( 1, preg_match( self::BADGE, '.wc-console-badge.is-free' ) );
		$this->assertSame( 1, preg_match( self::BADGE, '.wc-issuer-chip.is-priority' ) );
		$this->assertSame( 1, preg_match( self::CONTROL, '.waitcast-console .wc-btn-primary' ) );

		// "s-tag-e" is not a tag, and "debutante" is not a button.
		$this->assertSame( 0, preg_match( self::BADGE, '.wc-panel-stage' ) );
		$this->assertSame( 0, preg_match( self::CONTROL, '.wc-debutante' ) );
	}
}
