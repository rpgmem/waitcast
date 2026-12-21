<?php
/**
 * Colour-rule guard (#693).
 *
 * The plugin stores a colour as `#rrggbb` in lowercase and draws text on it
 * in black or white, whichever contrasts more. Both rules live in
 * `WaitCast\Color` and `assets/js/color.js` (`WaitCast.color`), so this guard
 * holds three things:
 *
 *  - the two sides give the same answers on `tests/fixtures/colors.json`,
 *    which the Vitest suite reads too;
 *  - no other file under `src/` or `assets/js/` writes a hex colour pattern
 *    or the WCAG luminance weights;
 *  - a script reads `color.js` exactly when it is enqueued with
 *    `Color::SCRIPT`.
 *
 * It sees presence, never truth: a colour checked some other way passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Color;

/**
 * @covers \WaitCast\Color
 */
final class ColorRuleTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * A hex colour pattern (`#[0-9a-f]{6}`, `#[0-9a-fA-F]{3,8}`, …) written in
	 * a regular expression.
	 */
	private const COPY = '/#\[0-9a-f(?:A-F)?\]\{|0\.2126/i';

	/**
	 * How a script reads the shared helper.
	 */
	private const READS = "require( './color.js' )";

	public function test_the_site_gives_the_answers_of_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( self::REPO . '/tests/fixtures/colors.json' ), true );
		self::assertIsArray( $fixture );
		self::assertGreaterThan( 10, count( $fixture['ink'] ) );
		$inks = array_values( array_unique( $fixture['ink'] ) );
		sort( $inks );
		self::assertSame( array( '#000000', '#ffffff' ), $inks, 'The fixture names both inks.' );
		foreach ( $fixture['ink'] as $value => $ink ) {
			self::assertSame( $ink, Color::ink( (string) $value ), (string) $value );
		}
		foreach ( $fixture['hex'] as $value => $stored ) {
			self::assertSame( $stored, Color::hex( (string) $value ) ?? '', (string) $value );
		}
		self::assertNotEmpty( $fixture['contrast'] );
		foreach ( $fixture['contrast'] as list( $a, $b, $ratio ) ) {
			self::assertEqualsWithDelta( $ratio, Color::contrast( $a, $b ), 0.0001, $a . ' on ' . $b );
		}
		self::assertNull( Color::hex( null ) );
		self::assertNull( Color::hex( 0x1d4ed8 ) );
	}

	public function test_contrast_runs_from_one_to_twenty_one(): void {
		self::assertEqualsWithDelta( 21.0, Color::contrast( '#000000', '#ffffff' ), 0.001 );
		self::assertEqualsWithDelta( 21.0, Color::contrast( '#ffffff', '#000000' ), 0.001 );
		self::assertEqualsWithDelta( 1.0, Color::contrast( '#f5b942', '#f5b942' ), 0.001 );
		self::assertSame( 1, preg_match( Color::PATTERN, '#1d4ed8' ) );
		self::assertSame( 0, preg_match( Color::PATTERN, '' ) );
		self::assertSame( 1, preg_match( Color::PATTERN_OR_EMPTY, '' ) );
		self::assertSame( 0, preg_match( Color::PATTERN_OR_EMPTY, '#1D4ED8' ) );
	}

	public function test_no_other_file_copies_the_rule(): void {
		$found = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( 'src/color.php' === $name || 'assets/js/color.js' === $name ) {
				continue;
			}
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( 1 === preg_match( self::COPY, $line ) ) {
					$found[] = $name . ':' . ( $number + 1 ) . ' ' . trim( $line );
				}
			}
		}
		self::assertSame( array(), $found, 'Check a colour with WaitCast\Color / WaitCast.color (assets/js/color.js), never a pattern of its own (#693).' );
	}

	public function test_the_pattern_sees_each_copy(): void {
		foreach ( array( "'/^#[0-9a-f]{6}$/'", '/^#[0-9a-f]{3,8}$/i', '/^#[0-9a-fA-F]{6}$/', '0.2126 * r' ) as $shape ) {
			self::assertSame( 1, preg_match( self::COPY, $shape ), $shape );
		}
		foreach ( array( "'/^[0-9a-f]{64}$/'", "'/^[a-f0-9]{6,20}$/'", 'Colors.hex( value )' ) as $shape ) {
			self::assertSame( 0, preg_match( self::COPY, $shape ), $shape );
		}
		self::assertSame( 1, preg_match( self::COPY, (string) file_get_contents( self::REPO . '/src/color.php' ) ), 'The pattern no longer sees the rule where it lives.' );
		self::assertSame( 1, preg_match( self::COPY, (string) file_get_contents( self::REPO . '/assets/js/color.js' ) ), 'The pattern no longer sees the rule where it lives.' );
	}

	public function test_a_script_reads_the_helper_exactly_when_it_is_enqueued_with_it(): void {
		$reading = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( str_starts_with( $name, 'assets/js/' ) && str_contains( $source, self::READS ) ) {
				$reading[] = basename( $name );
			}
		}
		self::assertNotSame( array(), $reading, 'No script reads color.js: the scan read nothing.' );

		$enqueued = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( ! str_starts_with( $name, 'src/' ) ) {
				continue;
			}
			preg_match_all( '/wp_(?:enqueue|register)_script\(([^;]*);/s', $source, $calls );
			foreach ( $calls[1] as $call ) {
				if ( str_contains( $call, 'Color::SCRIPT' ) && 1 === preg_match( "/'js\/([a-z0-9-]+\.js)'/", $call, $file ) ) {
					$enqueued[] = $file[1];
				}
			}
		}
		sort( $reading );
		$enqueued = array_values( array_unique( $enqueued ) );
		sort( $enqueued );
		self::assertSame( $reading, $enqueued, 'A script that reads color.js names Color::SCRIPT as a dependency, and only such a script does.' );
	}

	/**
	 * Every PHP file under `src/` and every script under `assets/js/`
	 * (without the minified builds), by path from the repository.
	 *
	 * @return array<string, string>
	 */
	private function sources(): array {
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::REPO . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[ 'src/' . substr( $file->getPathname(), strlen( self::REPO . '/src/' ) ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
		$php = count( $files );
		foreach ( glob( self::REPO . '/assets/js/*.js' ) ?: array() as $path ) {
			if ( ! str_ends_with( $path, '.min.js' ) ) {
				$files[ 'assets/js/' . basename( $path ) ] = (string) file_get_contents( $path );
			}
		}
		// The recount: the scripts read another way, and src never empty.
		$scripts = array_filter( scandir( self::REPO . '/assets/js' ) ?: array(), static fn( string $name ): bool => str_ends_with( $name, '.js' ) && ! str_ends_with( $name, '.min.js' ) );
		self::assertCount( count( $scripts ), array_slice( $files, $php ), 'The scan of assets/js lost a script.' );
		self::assertGreaterThan( 0, $php, 'The scan of src read nothing.' );
		self::assertArrayHasKey( 'src/color.php', $files, 'The scan of src lost the colour class.' );
		return $files;
	}
}
