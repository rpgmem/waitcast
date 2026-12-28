<?php
/**
 * File-naming guard (#754), Free Form Certificate's under the same name.
 *
 * `AutoloaderTest` holds a class to the file the inline autoloader computes
 * from its name: `WaitCast\Content\PageCapture` in
 * `src/content/page-capture.php`. What it reads is the first declaration of
 * each file, by a pattern. This holds the rest, from PHP's own tokens:
 *
 *  - **one declaration per file** under `src/`: a second class in a file is
 *    found only when the first one has loaded it, so it fatals elsewhere;
 *  - **no short name twice**: two `Page` classes in two namespaces make every
 *    `use` line, stack trace and reader check which one is meant;
 *  - **no `require` or `include` of a `src/` file** from `src/`: the
 *    autoloader loads each one, and a hand-written load hides a misnamed
 *    file from it.
 *
 * Every rule blocks at zero. The scan's own count is checked against a
 * second traversal, so a scan that reads nothing never passes as clean.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is the layout of `src/`, not one class.
 */
final class FileNamingTest extends TestCase {

	private const SRC = __DIR__ . '/../../src';

	/**
	 * Every PHP file under `src/`, by a recursive iterator.
	 *
	 * @return list<string>
	 */
	private static function files(): array {
		$out   = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( (string) realpath( self::SRC ), \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$out[] = $file->getPathname();
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * The names a file declares (class, interface, trait, enum), from its
	 * tokens.
	 *
	 * @param string $file The file.
	 * @return list<string>
	 */
	public static function declared( string $file ): array {
		$tokens = token_get_all( (string) file_get_contents( $file ) );
		$names  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || ! in_array( $tokens[ $i ][0], array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
				continue;
			}
			// `Foo::class` and `new class` declare nothing.
			$before = $i - 1;
			while ( $before >= 0 && is_array( $tokens[ $before ] ) && T_WHITESPACE === $tokens[ $before ][0] ) {
				--$before;
			}
			if ( $before >= 0 && ( ( is_array( $tokens[ $before ] ) && in_array( $tokens[ $before ][0], array( T_DOUBLE_COLON, T_NEW ), true ) ) ) ) {
				continue;
			}
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
					$names[] = $tokens[ $j ][1];
					break;
				}
				if ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
					continue;
				}
				break;
			}
		}
		return $names;
	}

	public function test_the_scan_reads_every_file(): void {
		$globbed = array_merge( (array) glob( self::SRC . '/*.php' ), (array) glob( self::SRC . '/*/*.php' ) );
		$globbed = array_map( 'realpath', $globbed );
		sort( $globbed );
		self::assertNotSame( array(), self::files(), 'The scan found no file under src/.' );
		self::assertSame( $globbed, self::files(), 'Two traversals disagree on the files under src/.' );
	}

	public function test_each_file_declares_one_name(): void {
		$wrong = array();
		foreach ( self::files() as $file ) {
			$names = self::declared( $file );
			if ( 1 !== count( $names ) ) {
				$wrong[] = basename( dirname( $file ) ) . '/' . basename( $file ) . ': ' . implode( ', ', $names );
			}
		}
		self::assertSame( array(), $wrong, 'One declaration per file under src/.' );
	}

	public function test_no_short_name_is_declared_twice(): void {
		$seen = array();
		foreach ( self::files() as $file ) {
			foreach ( self::declared( $file ) as $name ) {
				$seen[ $name ][] = substr( $file, strlen( (string) realpath( self::SRC ) ) + 1 );
			}
		}
		$twice = array_filter( $seen, static fn( array $where ): bool => count( $where ) > 1 );
		self::assertGreaterThan( 50, count( $seen ), 'The scan read too few names to judge.' );
		self::assertSame( array(), $twice, 'A short class name names one class: say what each one is.' );
	}

	public function test_no_src_file_is_loaded_by_hand(): void {
		$loads = array();
		foreach ( self::files() as $file ) {
			foreach ( token_get_all( (string) file_get_contents( $file ) ) as $index => $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
					continue;
				}
				$line = explode( "\n", (string) file_get_contents( $file ) )[ $token[2] - 1 ];
				if ( 1 === preg_match( '#src/|__DIR__\s*\.\s*\'/[a-z-]+\.php#', $line ) ) {
					$loads[] = basename( $file ) . ':' . $token[2];
				}
			}
		}
		self::assertSame( array(), $loads, 'The autoloader loads every src/ file.' );
	}

	public function test_the_reader_sees_what_it_must_and_skips_what_it_must(): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'wc' );
		file_put_contents( $file, "<?php\nnamespace X;\nfinal class One { public function a() { return Two::class; } }\ninterface Three {}\n\$o = new class() {};\n" );
		try {
			self::assertSame( array( 'One', 'Three' ), self::declared( $file ) );
		} finally {
			unlink( $file );
		}
	}
}
