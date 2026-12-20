<?php
/**
 * Script-placeholder guard (#689).
 *
 * A translated string reaches a script with its placeholders, and a
 * translation may reorder them (`%2$s … %1$s`) or a source string gain one.
 * Every script fills them through `WaitCast.format()` (`assets/js/format.js`),
 * so this guard holds two things:
 *
 *  - no script fills a placeholder by hand: no `.replace()` or `.split()`
 *    whose first argument, a string or a regular expression, holds a `%`
 *    placeholder;
 *  - a script that reads `format.js` is enqueued with `Format::SCRIPT`, and
 *    one enqueued with it reads it, so a page never loads the helper for
 *    nothing or a script without it.
 *
 * It sees presence, never truth: a placeholder filled through a variable
 * holding the `%s` passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is how every script fills a placeholder, not
 * one class.
 */
final class ScriptPlaceholderTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * A `.replace(` or `.split(` whose first argument holds a placeholder.
	 */
	private const BY_HAND = '/\.(?:replace|split)\(\s*(?:([\'"])[^\'"]*%(?:\d+\$)?0?\d*[sd][^\'"]*\1|\/[^\/\n]*%)/';

	/**
	 * How a script reads the shared helper.
	 */
	private const READS = "require( './format.js' )";

	public function test_no_script_fills_a_placeholder_by_hand(): void {
		$found = array();
		foreach ( $this->scripts() as $name => $source ) {
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( 1 === preg_match( '/^\s*(?:\*|\/\/)/', $line ) ) {
					continue;
				}
				if ( 1 === preg_match( self::BY_HAND, $line ) ) {
					$found[] = $name . ':' . ( $number + 1 ) . ' ' . trim( $line );
				}
			}
		}
		self::assertSame( array(), $found, 'Fill a translated placeholder through WaitCast.format() (assets/js/format.js), never by hand (#689).' );
	}

	public function test_the_pattern_sees_each_hand_written_shape(): void {
		foreach ( array(
			"x.replace( '%d', n )",
			"x.replace( '%1\$s', n )",
			'x.replace( "%s of %s", n )',
			"x.split( '%2\$d' )",
			"x.replace( /%[ds]/, n )",
			"x.replace( /%(\\d)\\\$s/g, f )",
			"x.replace( '%02d', n )",
		) as $shape ) {
			self::assertSame( 1, preg_match( self::BY_HAND, $shape ), $shape );
		}
		foreach ( array( "x.replace( '100%', n )", "x.replace( /\\s+/g, ' ' )", "format( text, [ n ] )", "x.split( ',' )" ) as $shape ) {
			self::assertSame( 0, preg_match( self::BY_HAND, $shape ), $shape );
		}
	}

	public function test_a_script_reads_the_helper_exactly_when_it_is_enqueued_with_it(): void {
		$reading = array();
		foreach ( $this->scripts() as $name => $source ) {
			if ( str_contains( $source, self::READS ) ) {
				$reading[] = $name;
			}
		}
		self::assertNotSame( array(), $reading, 'No script reads format.js: the scan read nothing.' );

		$enqueued = array();
		foreach ( $this->php() as $source ) {
			preg_match_all( '/wp_(?:enqueue|register)_script\(([^;]*);/s', $source, $calls );
			foreach ( $calls[1] as $call ) {
				if ( str_contains( $call, 'Format::SCRIPT' ) && 1 === preg_match( "/'js\/([a-z0-9-]+\.js)'/", $call, $file ) ) {
					$enqueued[] = $file[1];
				}
			}
		}
		sort( $reading );
		sort( $enqueued );
		self::assertSame( $reading, array_values( array_unique( $enqueued ) ), 'A script that reads format.js names Format::SCRIPT as a dependency, and only such a script does.' );
	}

	/**
	 * The plugin's own scripts, by file name, without the minified builds
	 * and the helper itself.
	 *
	 * @return array<string, string>
	 */
	private function scripts(): array {
		$dir   = self::REPO . '/assets/js';
		$files = array();
		foreach ( glob( $dir . '/*.js' ) ?: array() as $path ) {
			$name = basename( $path );
			if ( str_ends_with( $name, '.min.js' ) || 'format.js' === $name ) {
				continue;
			}
			$files[ $name ] = (string) file_get_contents( $path );
		}
		// The recount: the same directory read another way.
		$recount = array_filter(
			scandir( $dir ) ?: array(),
			static fn( string $name ): bool => str_ends_with( $name, '.js' ) && ! str_ends_with( $name, '.min.js' ) && 'format.js' !== $name
		);
		self::assertCount( count( $recount ), $files, 'The scan of assets/js lost a script.' );
		self::assertNotSame( array(), $files, 'The scan of assets/js read nothing.' );
		return $files;
	}

	/**
	 * Every PHP file under `src/`.
	 *
	 * @return list<string>
	 */
	private function php(): array {
		$sources = array();
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::REPO . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$sources[] = (string) file_get_contents( $file->getPathname() );
			}
		}
		self::assertNotSame( array(), $sources, 'The scan of src read nothing.' );
		return $sources;
	}
}
