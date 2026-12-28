<?php
/**
 * CPF/RF rule guard (#795).
 *
 * The site checks a CPF or RF in `WaitCast\Access\Capture::kind()`, and the
 * screens check it before sending in `assets/js/document.js`
 * (`WaitCast.document`), so this guard holds three things:
 *
 *  - the two sides give the same answers on `tests/fixtures/document-cases.json`,
 *    which the Vitest suite reads too;
 *  - no other file under `src/` or `assets/js/` writes the check-digit sum;
 *  - a script reads `document.js` exactly when it is enqueued with
 *    `Document::SCRIPT`.
 *
 * It sees presence, never truth: a CPF checked some other way passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Access\Capture;

/**
 * @covers \WaitCast\Access\Capture::kind
 */
final class DocumentRuleTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * The check-digit sum, as either side writes it.
	 */
	private const COPY = '/%\s*11\s*\)\s*%\s*10/';

	/**
	 * How a script reads the shared helper.
	 */
	private const READS = "require( './document.js' )";

	public function test_the_site_gives_the_answers_of_the_shared_fixture(): void {
		$fixture = json_decode( (string) file_get_contents( self::REPO . '/tests/fixtures/document-cases.json' ), true );
		self::assertIsArray( $fixture );
		$kinds = array_values( array_unique( array_column( $fixture, 1 ) ) );
		sort( $kinds );
		self::assertSame( array( '', 'cpf', 'rf' ), $kinds, 'The fixture holds a CPF, an RF and a refusal.' );
		foreach ( $fixture as list( $value, $kind ) ) {
			self::assertSame( $kind, Capture::kind( $value ), $value );
		}
	}

	public function test_no_other_file_copies_the_rule(): void {
		$found = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( 'src/access/capture.php' === $name || 'assets/js/document.js' === $name ) {
				continue;
			}
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( 1 === preg_match( self::COPY, $line ) ) {
					$found[] = $name . ':' . ( $number + 1 ) . ' ' . trim( $line );
				}
			}
		}
		self::assertSame( array(), $found, 'Check a CPF or RF with Capture::kind() / WaitCast.document (assets/js/document.js), never a sum of its own (#795).' );
		self::assertSame( 1, preg_match( self::COPY, (string) file_get_contents( self::REPO . '/src/access/capture.php' ) ), 'The pattern no longer sees the rule where it lives.' );
		self::assertSame( 1, preg_match( self::COPY, (string) file_get_contents( self::REPO . '/assets/js/document.js' ) ), 'The pattern no longer sees the rule where it lives.' );
	}

	public function test_a_script_reads_the_helper_exactly_when_it_is_enqueued_with_it(): void {
		$reading = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( str_starts_with( $name, 'assets/js/' ) && str_contains( $source, self::READS ) ) {
				$reading[] = basename( $name );
			}
		}
		self::assertNotSame( array(), $reading, 'No script reads document.js: the scan read nothing.' );

		$enqueued = array();
		foreach ( $this->sources() as $name => $source ) {
			if ( ! str_starts_with( $name, 'src/' ) ) {
				continue;
			}
			preg_match_all( '/wp_(?:enqueue|register)_script\(([^;]*);/s', $source, $calls );
			foreach ( $calls[1] as $call ) {
				if ( str_contains( $call, 'Document::SCRIPT' ) && 1 === preg_match( "/'js\/([a-z0-9-]+\.js)'/", $call, $file ) ) {
					$enqueued[] = $file[1];
				}
			}
		}
		sort( $reading );
		$enqueued = array_values( array_unique( $enqueued ) );
		sort( $enqueued );
		self::assertSame( $reading, $enqueued, 'A script that reads document.js names Document::SCRIPT as a dependency, and only such a script does.' );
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
		self::assertArrayHasKey( 'src/access/capture.php', $files, 'The scan of src lost the capture class.' );
		return $files;
	}
}
