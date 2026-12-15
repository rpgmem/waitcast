<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * What the release zip carries at its root, held to a list (#463).
 *
 * `bin/build-release-zip.sh` rsyncs the tag with `--exclude-from=.distignore`,
 * so the zip is "everything except" a list, and whatever lands at the root
 * ships unless someone remembers to exclude it. Free Form Certificate shipped
 * nine screenshots for a year that way (rpgmem/ffcertificate#3264).
 *
 * So the root entries that survive `.distignore` are compared exactly with
 * `SHIPPED`, both ways: a new root file fails until it is either listed here
 * (it ships) or excluded there (it does not). Entries `.gitignore` keeps out
 * of a clean checkout cannot reach the zip, which is built from a worktree of
 * the tag, so they are not read. It sees the root only: a stray file inside
 * `assets/` or `src/` still ships.
 *
 * @coversNothing
 */
final class DistributionRootTest extends TestCase {

	/**
	 * Every root entry the zip carries.
	 */
	private const SHIPPED = array(
		'LICENSE',
		'assets',
		'languages',
		'libs',
		'readme.txt',
		'src',
		'templates',
		'uninstall.php',
		'waitcast.php',
	);

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * The patterns of an rsync-style exclude file, comments and blanks dropped.
	 *
	 * @return list<string>
	 */
	private static function rules( string $file ): array {
		$lines = file( self::root() . '/' . $file, FILE_IGNORE_NEW_LINES );

		return array_values(
			array_filter(
				array_map( 'trim', false === $lines ? array() : $lines ),
				static fn ( string $line ): bool => '' !== $line && '#' !== $line[0]
			)
		);
	}

	/**
	 * Whether a root entry is excluded, read the way rsync reads the patterns:
	 * a leading slash anchors to the root, a pattern without a slash matches
	 * the name anywhere, a trailing slash is dropped.
	 *
	 * @param list<string> $rules Patterns.
	 */
	private static function excluded( string $name, array $rules ): bool {
		foreach ( $rules as $rule ) {
			$pattern = rtrim( $rule, '/' );
			if ( str_starts_with( $pattern, '/' ) ) {
				$pattern = substr( $pattern, 1 );
			} elseif ( str_contains( $pattern, '/' ) ) {
				continue;
			}
			if ( fnmatch( $pattern, $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The root entries a release zip carries.
	 *
	 * @return list<string>
	 */
	private static function shipped(): array {
		$distignore = self::rules( '.distignore' );
		$gitignore  = self::rules( '.gitignore' );
		$entries    = scandir( self::root() );
		$found      = array();

		foreach ( false === $entries ? array() : $entries as $name ) {
			if ( in_array( $name, array( '.', '..', '.git' ), true ) ) {
				continue;
			}
			if ( self::excluded( $name, $gitignore ) || self::excluded( $name, $distignore ) ) {
				continue;
			}
			$found[] = $name;
		}
		sort( $found );

		return $found;
	}

	public function test_the_zip_root_holds_exactly_the_listed_entries(): void {
		$expected = self::SHIPPED;
		sort( $expected );

		self::assertSame(
			$expected,
			self::shipped(),
			'A root entry ships that is not listed, or a listed one is gone. List it in SHIPPED if it belongs in the plugin, or exclude it in .distignore.'
		);
	}

	public function test_the_zip_is_staged_outside_the_checkout(): void {
		$script = (string) file_get_contents( self::root() . '/bin/build-release-zip.sh' );

		self::assertSame( 1, preg_match( '/^work="\$\(mktemp -d\)"$/m', $script ), 'The build no longer makes its work directory with mktemp.' );
		self::assertSame( 1, preg_match( '/rsync -a --exclude-from="\$root\/\.distignore" "\$work\/src\/" "\$work\/stage\/\$slug\/"/', $script ), 'The zip is staged somewhere this test cannot read. Inside the checkout, .distignore must exclude it, or the zip carries a copy of its own tree.' );
	}

	public function test_the_pattern_reader_on_synthetic_rules(): void {
		$rules = array( '/vendor', '/CLAUDE.md', '*.swp', '.DS_Store', 'assets/x.css', '/build/' );

		self::assertTrue( self::excluded( 'vendor', $rules ) );
		self::assertTrue( self::excluded( 'CLAUDE.md', $rules ) );
		self::assertTrue( self::excluded( 'notes.swp', $rules ), 'An unanchored glob matches at the root.' );
		self::assertTrue( self::excluded( '.DS_Store', $rules ) );
		self::assertTrue( self::excluded( 'build', $rules ), 'A trailing slash still matches the directory.' );
		self::assertFalse( self::excluded( 'assets', $rules ), 'A pattern with an inner slash does not reach the root entry.' );
		self::assertFalse( self::excluded( 'vendor2', $rules ) );
		self::assertFalse( self::excluded( 'screenshot.png', $rules ) );
	}
}
