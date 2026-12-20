<?php
/**
 * Admin REST guard (#690).
 *
 * Every admin screen asks `waitcast/v1` through `WaitCast.adminRest`
 * (`assets/js/admin-rest.js`), which carries the nonce, `Accept:
 * application/json` and `_locale=user` (#654) and reads a refusal the same
 * way on every screen. This guard holds two things:
 *
 *  - no admin script calls `fetch()` itself;
 *  - an admin script that reads `admin-rest.js` is enqueued with
 *    `AdminRest::SCRIPT`, and one enqueued with it reads it.
 *
 * It sees presence, never truth: a request through a variable holding
 * `fetch` passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is how every admin script asks a route, not one
 * class.
 */
final class AdminRestTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * A call to fetch(), bare or through an object.
	 */
	private const CALL = '/(?<![\w$])(?:[\w$]+\.)*fetch\s*\(/';

	/**
	 * How a script reads the shared helper.
	 */
	private const READS = "require( './admin-rest.js' )";

	public function test_no_admin_script_calls_fetch_itself(): void {
		$found = array();
		foreach ( $this->scripts() as $name => $source ) {
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( 1 === preg_match( '/^\s*(?:\*|\/\/|\/\*)/', $line ) ) {
					continue;
				}
				if ( 1 === preg_match( self::CALL, $line ) ) {
					$found[] = $name . ':' . ( $number + 1 ) . ' ' . trim( $line );
				}
			}
		}
		self::assertSame( array(), $found, 'Ask a route through WaitCast.adminRest.request() (assets/js/admin-rest.js), never fetch() itself (#690).' );
	}

	public function test_the_pattern_sees_each_call_shape(): void {
		foreach ( array( 'fetch( url )', 'win.fetch( url, init )', 'env.fetch(url)', 'return window.fetch ( u )', 'x = root.fetch( u );' ) as $shape ) {
			self::assertSame( 1, preg_match( self::CALL, $shape ), $shape );
		}
		foreach ( array( "typeof win.fetch !== 'function'", 'fetch: root.fetch.bind( root )', 'prefetch( u )', 'opts.fetch || other' ) as $shape ) {
			self::assertSame( 0, preg_match( self::CALL, $shape ), $shape );
		}
	}

	public function test_a_script_reads_the_helper_exactly_when_it_is_enqueued_with_it(): void {
		$reading = array();
		foreach ( $this->scripts() as $name => $source ) {
			if ( str_contains( $source, self::READS ) ) {
				$reading[] = $name;
			}
		}
		self::assertNotSame( array(), $reading, 'No admin script reads admin-rest.js: the scan read nothing.' );

		$enqueued = array();
		foreach ( $this->php() as $source ) {
			preg_match_all( '/wp_(?:enqueue|register)_script\(([^;]*);/s', $source, $calls );
			foreach ( $calls[1] as $call ) {
				if ( str_contains( $call, 'AdminRest::SCRIPT' ) && 1 === preg_match( "/'js\/([a-z0-9-]+\.js)'/", $call, $file ) ) {
					$enqueued[] = $file[1];
				}
			}
		}
		sort( $reading );
		sort( $enqueued );
		self::assertSame( $reading, array_values( array_unique( $enqueued ) ), 'A script that reads admin-rest.js names AdminRest::SCRIPT as a dependency, and only such a script does.' );
	}

	/**
	 * The admin scripts, by file name, without the minified builds and the
	 * helper itself.
	 *
	 * @return array<string, string>
	 */
	private function scripts(): array {
		$dir   = self::REPO . '/assets/js';
		$files = array();
		foreach ( glob( $dir . '/admin*.js' ) ?: array() as $path ) {
			$name = basename( $path );
			if ( str_ends_with( $name, '.min.js' ) || 'admin-rest.js' === $name ) {
				continue;
			}
			$files[ $name ] = (string) file_get_contents( $path );
		}
		// The recount: the same directory read another way.
		$recount = array_filter(
			scandir( $dir ) ?: array(),
			static fn( string $name ): bool => str_starts_with( $name, 'admin' ) && str_ends_with( $name, '.js' ) && ! str_ends_with( $name, '.min.js' ) && 'admin-rest.js' !== $name
		);
		self::assertCount( count( $recount ), $files, 'The scan of assets/js lost an admin script.' );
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
