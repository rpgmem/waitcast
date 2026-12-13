<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The device page's screens fit the viewport whatever its safe-area insets
 * are (#426).
 *
 * `.wc-app` pads itself by at least 24px, more where the device reports a
 * safe-area inset (`viewport-fit=cover`), so a screen inside it that takes
 * `100vh` minus a fixed 48px overflows by whatever the insets add, and the
 * page scrolls a little. A screen fills the app as a flex item instead, and
 * no device sheet subtracts a fixed length from the viewport's height.
 *
 * Reads the sheets as text; no WordPress needed.
 *
 * @coversNothing
 */
final class DeviceViewportTest extends TestCase {

	/** The sheets the device page prints. */
	private const SHEETS = array( 'device.css', 'issuer.css', 'panel.css' );

	public function test_no_device_sheet_subtracts_a_fixed_length_from_the_viewport_height(): void {
		$read = 0;
		foreach ( self::SHEETS as $sheet ) {
			$css = $this->sheet( $sheet );
			$read += strlen( $css );
			$this->assertDoesNotMatchRegularExpression(
				'/calc\(\s*100d?vh\s*-/',
				$css,
				"{$sheet} subtracts a fixed length from the viewport height; fill .wc-app as a flex item instead."
			);
		}
		$this->assertGreaterThan( 0, $read, 'The scan read no sheet.' );
	}

	public function test_the_app_is_a_column_its_screens_fill(): void {
		$this->assertMatchesRegularExpression(
			'/\.wc-app\s*\{[^}]*display:\s*flex;[^}]*flex-direction:\s*column;/',
			$this->sheet( 'device.css' ),
			'.wc-app must be a flex column, so its screens can fill it.'
		);
		$this->assertMatchesRegularExpression( '/\.wc-paired\s*\{[^}]*flex:\s*1 0 auto;/', $this->sheet( 'device.css' ) );
		$this->assertMatchesRegularExpression( '/\.wc-issuer\s*\{[^}]*flex:\s*1 0 auto;/', $this->sheet( 'issuer.css' ) );
	}

	/**
	 * Stacked on a portrait tablet, step 1 holds the two kinds and the
	 * booking card on one screen (#430): measured in Chromium at 600x960 with
	 * the pt_BR texts, it overflowed by 105px with the landscape spacing, and
	 * by 344px with "Book another day" too. The narrow block keeps the tighter
	 * spacing, the smaller notes and the shared row that measurement fits in.
	 */
	public function test_the_stacked_first_step_uses_tighter_spacing(): void {
		$css = $this->sheet( 'issuer.css' );
		$this->assertSame( 1, preg_match( '/@media \(max-width: 760px\)\s*\{(.*)\}\s*$/s', $css, $narrow ), 'The narrow block was not found.' );
		$block = $narrow[1];
		$this->assertMatchesRegularExpression( '/\.wc-issuer-type\s*\{[^}]*padding:\s*20px 24px;/', $block );
		$this->assertMatchesRegularExpression( '/\.wc-issuer,\s*\.wc-issuer-screen,\s*\.wc-issuer-types\s*\{[^}]*gap:\s*16px;/', $block );
		$this->assertMatchesRegularExpression( '/\.wc-issuer-booking-card\s*\{[^}]*padding:\s*16px 20px;/', $block );
		$this->assertMatchesRegularExpression( '/\.wc-issuer-booking-start\s*\{[^}]*min-height:\s*56px;/', $block );
		$this->assertMatchesRegularExpression( '/\.wc-issuer-type-note\s*\{[^}]*font-size:\s*0\.875rem;/', $block );
		$this->assertMatchesRegularExpression(
			'/\.wc-issuer-screen:has\(> \[data-wc-issuer="booking-card"\]:not\(\[hidden\]\)\):has\(> \[data-wc-issuer="book-card"\]:not\(\[hidden\]\)\)\s*\{[^}]*grid-template-columns:\s*repeat\(2,/',
			$block,
			'With both booking cards, they share a row.'
		);
	}

	private function sheet( string $name ): string {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/' . $name );
		$this->assertNotSame( '', $css, "{$name} could not be read." );
		return (string) preg_replace( '#/\*.*?\*/#s', '', $css );
	}
}
