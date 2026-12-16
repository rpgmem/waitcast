<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A test method that verifies nothing still runs, still counts toward
 * coverage and still shows green: it only fails to notice when the code
 * breaks (#540). Free Form Certificate's guard under the same name, which
 * there froze a register of such methods; here none exists, so there is no
 * register and a method that verifies nothing fails at once.
 *
 * A method verifies something when it makes an assertion other than a
 * literal `assertTrue( true )`, or declares an expectation PHPUnit checks for
 * it (an expected exception or output, a mock's `expects()`).
 *
 * WHAT IT CANNOT SEE. It reads assertion presence, never strength: a test
 * that asserts the wrong thing, or asserts against the value its own mock
 * supplies, passes. Presence is the cheap floor, not the ceiling. An
 * assertion made in a helper the method calls is not seen either; such a
 * method names what it checks with an assertion of its own.
 *
 * It reads source text only, so it needs no WordPress.
 *
 * @coversNothing
 */
final class AssertionCoverageTest extends TestCase {

	private const ROOT = __DIR__ . '/..';

	/**
	 * What makes a method verify something, besides an assertion.
	 */
	private const EXPECTATIONS = array(
		'expectException',
		'expectOutput',
		'->expects(',
		'setExpectedIncorrectUsage',
		'setExpectedDeprecated',
	);

	/**
	 * Every test file, by path.
	 *
	 * @return list<string>
	 */
	private static function files(): array {
		$files = array();
		$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( str_ends_with( $file->getPathname(), 'Test.php' ) ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );
		return $files;
	}

	/**
	 * The test methods of a file with their bodies, read from PHP's own
	 * tokens: a body ends at the brace that closes it, whatever braces its
	 * strings, comments and closures hold.
	 *
	 * @param string $path The file.
	 * @return array<string, string> Body by method name.
	 */
	private static function methods( string $path ): array {
		$tokens  = token_get_all( (string) file_get_contents( $path ) );
		$count   = count( $tokens );
		$methods = array();
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				++$j;
			}
			if ( ! is_array( $tokens[ $j ] ) || T_STRING !== $tokens[ $j ][0] || ! str_starts_with( $tokens[ $j ][1], 'test' ) ) {
				continue;
			}
			$name = $tokens[ $j ][1];
			while ( $j < $count && '{' !== $tokens[ $j ] && ';' !== $tokens[ $j ] ) {
				++$j;
			}
			if ( $j >= $count || ';' === $tokens[ $j ] ) {
				continue;
			}
			$depth = 0;
			$body  = '';
			for ( ; $j < $count; $j++ ) {
				$text = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
				if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$body .= $text;
				if ( '{' === $text || ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
					++$depth;
				} elseif ( '}' === $text ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				}
			}
			$methods[ $name ] = $body;
		}
		return $methods;
	}

	/**
	 * Whether a method's body verifies something.
	 *
	 * @param string $body The body.
	 */
	public static function verifies( string $body ): bool {
		foreach ( self::EXPECTATIONS as $needle ) {
			if ( str_contains( $body, $needle ) ) {
				return true;
			}
		}
		$assertions = preg_match_all( '/(?:\$this->|self::|static::|Assert::)assert[A-Z][A-Za-z]*\s*\(/', $body );
		$trivial    = preg_match_all( '/(?:\$this->|self::|static::|Assert::)assertTrue\s*\(\s*true\s*[,)]/i', $body );
		return $assertions > $trivial;
	}

	public function test_no_test_method_verifies_nothing(): void {
		$vacuous = array();
		foreach ( self::files() as $path ) {
			foreach ( self::methods( $path ) as $name => $body ) {
				if ( ! self::verifies( $body ) ) {
					$vacuous[] = substr( $path, strlen( self::ROOT ) + 1 ) . '::' . $name;
				}
			}
		}
		self::assertSame(
			array(),
			$vacuous,
			"These test methods verify nothing: no assertion, no expectation, or only a literal assertTrue( true ). Assert the behaviour instead; if the call has no observable effect, assert that."
		);
	}

	/**
	 * The scan's own reading, recounted by a different route: a regular
	 * expression over the text against the token walk above. A walk that
	 * stopped seeing methods would report none vacuous and pass forever.
	 */
	public function test_the_scan_sees_every_test_method(): void {
		$walked  = 0;
		$counted = 0;
		foreach ( self::files() as $path ) {
			$walked  += count( self::methods( $path ) );
			$counted += preg_match_all( '/^\s*(?:public\s+)?function\s+test\w*\s*\(/m', (string) file_get_contents( $path ) );
		}
		self::assertGreaterThan( 0, $counted, 'No test method found: the files were not read.' );
		self::assertSame( $counted, $walked, 'The token walk and the text count disagree on how many test methods there are.' );
	}

	/**
	 * The rule itself, on bodies written for it.
	 */
	public function test_the_rule_tells_a_real_check_from_none(): void {
		self::assertFalse( self::verifies( '{ $x = 1; }' ) );
		self::assertFalse( self::verifies( '{ self::assertTrue( true ); }' ) );
		self::assertFalse( self::verifies( '{ $this->assertTrue( TRUE, "ran" ); }' ) );
		self::assertTrue( self::verifies( '{ self::assertSame( 1, $x ); }' ) );
		self::assertTrue( self::verifies( '{ $this->assertTrue( $ok ); }' ) );
		self::assertTrue( self::verifies( '{ $this->expectException( \Error::class ); f(); }' ) );
		self::assertTrue( self::verifies( '{ $m->expects( $this->once() )->method( "x" ); }' ) );
	}
}
