<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Queue\PriorityTiers;

/**
 * A service's card colour (#345): the swatches the Services tab offers are
 * the ones admin.css paints, and the text a panel puts on any card colour,
 * black or white by `Config::ink()`, always reads at 4.5:1 or more.
 *
 * @covers \WaitCast\Panel\Config
 */
final class CardColourTest extends TestCase {

	private const MIN_RATIO = 4.5;

	public function test_every_swatch_is_painted_by_the_admin_sheet_and_nothing_else(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin.css' );
		preg_match_all( '/\.wc-card-swatch\.is-card-([a-z]+)\s*\{\s*--wc-card-swatch:\s*(#[0-9a-f]{6});\s*\}/', $css, $m );
		self::assertNotEmpty( $m[1], 'The scan reads the swatches.' );
		self::assertSame( Services::CARD_COLORS, array_combine( $m[1], $m[2] ) );
	}

	public function test_every_priority_level_swatch_is_painted_in_its_own_colour(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin.css' );
		preg_match_all( '/\.wc-card-swatch\.is-tier-([a-z]+)\s*\{\s*--wc-card-swatch:\s*(#[0-9a-f]{6});\s*\}/', $css, $m );
		self::assertNotEmpty( $m[1], 'The scan reads the level swatches.' );
		self::assertSame( PriorityTiers::COLORS, array_combine( $m[1], $m[2] ), 'The Priorities screen paints each level colour as the panel does (#575).' );
	}

	public function test_every_swatch_is_a_valid_card_colour_with_readable_text(): void {
		foreach ( Services::CARD_COLORS as $slug => $color ) {
			self::assertMatchesRegularExpression( '/^#[0-9a-f]{6}$/', $color, $slug );
			self::assertGreaterThanOrEqual( self::MIN_RATIO, Config::contrast( $color, Config::ink( $color ) ), $slug );
		}
	}

	/**
	 * Black or white always reaches 4.5:1: the worst colour is the one whose
	 * luminance L contrasts equally with both, (L + 0.05)² = 1.05 × 0.05,
	 * where either reads at √(1.05 / 0.05) ≈ 4.58:1. The sweep measures it.
	 */
	public function test_black_or_white_text_reads_on_any_colour(): void {
		$worst   = 21.0;
		$counted = 0;
		for ( $r = 0; $r < 256; $r += 5 ) {
			for ( $g = 0; $g < 256; $g += 5 ) {
				for ( $b = 0; $b < 256; $b += 5 ) {
					$color = sprintf( '#%02x%02x%02x', $r, $g, $b );
					$worst = min( $worst, Config::contrast( $color, Config::ink( $color ) ) );
					++$counted;
				}
			}
		}
		self::assertSame( 52 ** 3, $counted, 'The sweep reads every step.' );
		self::assertGreaterThanOrEqual( self::MIN_RATIO, $worst );
		self::assertLessThan( 4.7, $worst, 'The sweep reaches the colours near the worst case.' );
	}
}
