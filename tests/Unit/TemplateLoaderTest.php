<?php
/**
 * Template-loader guard (#465), Free Form Certificate's under the same name.
 *
 * A file under `templates/` is reached only by a path somebody builds, so a
 * template whose last loader was deleted keeps shipping and nothing reports
 * it. This guard holds the count of such files at zero.
 *
 * The plugin reaches a template in two shapes, and each one is read here:
 *
 *  - **a path literal** — `Plugin::dir() . 'templates/admin/menu.php'` —
 *    whose segments are a suffix of the template's path;
 *  - **a family built at run time**, named in `FAMILIES` with the literal its
 *    builder starts from, which must still exist.
 *
 * It sees presence, never truth: a literal that matches a template's name
 * passes even when no code path reaches it. The matching is loose on purpose
 * — a false "reached" costs nothing a reviewer cannot see, a false "orphan"
 * would be allowlisted into silence.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is the agreement between `templates/` and every
 * place that builds a path into it, not one class.
 */
final class TemplateLoaderTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * Templates named by a builder at run time, as a pattern over their path
	 * relative to `templates/`, with the literal the builder starts from,
	 * written whole, and why the name is not written out.
	 *
	 * @var array<string, array{needle: string, reason: string}>
	 */
	private const FAMILIES = array(
		'#^panel/[a-z]\.php$#' => array(
			'needle' => 'templates/panel/',
			'reason' => 'Layouts::all() builds each built-in layout as templates/panel/<id>.php from Config::BUILTIN_LAYOUTS.',
		),
		'#^panel/partials/[a-z-]+\.php$#' => array(
			'needle' => 'templates/panel/partials/',
			'reason' => 'Layouts::partial() builds templates/panel/partials/<name>.php from the name a layout asks for (#777), and Layouts::CARDS names the cards.',
		),
		'#^docs/#'              => array(
			'needle' => 'templates/docs/',
			'reason' => 'Documentation::file() reads each topic id of Documentation::topics(); DocumentationTest holds the ids to the files.',
		),
	);

	/**
	 * Members the scan can least afford to miss, one per shape, with the shape
	 * that must reach each.
	 *
	 * @var array<string, string>
	 */
	private const CANARIES = array(
		'admin/menu.php'       => 'path',
		'panel/partials/post.php' => 'family',
		'panel/a.php'          => 'family',
		'docs/overview.php'    => 'family',
	);

	public function test_every_template_has_a_loader(): void {
		$orphans = array_keys( array_filter( self::reach(), static fn( ?string $shape ): bool => null === $shape ) );

		$this->assertSame( array(), $orphans, "A template nothing loads is dead weight in every release. Delete it, or name it where it is loaded:\n" . implode( "\n", $orphans ) );
	}

	public function test_every_family_still_has_its_builder(): void {
		$literals = self::literals();
		$files    = array_keys( self::reach() );
		foreach ( self::FAMILIES as $pattern => $family ) {
			// The whole literal, not a substring: `templates/panel/` also starts
			// every part's own path, which would keep the family reached after
			// its builder left.
			$found = in_array( $family['needle'], $literals, true );
			$this->assertTrue( $found, "The builder of {$pattern} ({$family['needle']}) is gone; the family is no longer reached." );
			$this->assertNotEmpty( preg_grep( $pattern, $files ), "{$pattern} matches no template; drop it from FAMILIES." );
		}
	}

	public function test_each_shape_still_reaches_its_canary(): void {
		$reach = self::reach();
		foreach ( self::CANARIES as $file => $shape ) {
			$this->assertArrayHasKey( $file, $reach, "templates/{$file} is no longer in the scan." );
			$this->assertSame( $shape, $reach[ $file ], "templates/{$file} should be reached as a {$shape}." );
		}
	}

	public function test_the_scan_cannot_collapse_in_silence(): void {
		$scanned = array_keys( self::reach() );
		sort( $scanned );

		$recount = self::scandir_recount( self::templates_dir(), '' );
		sort( $recount );

		$this->assertSame( $recount, $scanned, 'The iterator and the scandir recount disagree about which templates exist.' );
	}

	/**
	 * Each template, relative to `templates/`, with the shape that reaches it
	 * or null.
	 *
	 * @return array<string, ?string>
	 */
	private static function reach(): array {
		$literals = self::literals();
		$reach    = array();

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::templates_dir(), \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel           = substr( $file->getPathname(), strlen( self::templates_dir() ) + 1 );
			$reach[ $rel ] = self::shape_for( $rel, $literals );
		}

		return $reach;
	}

	/**
	 * @param list<string> $literals String literals of every loader file.
	 */
	private static function shape_for( string $rel, array $literals ): ?string {
		foreach ( array_keys( self::FAMILIES ) as $pattern ) {
			if ( 1 === preg_match( $pattern, $rel ) ) {
				return 'family';
			}
		}

		$full = '/templates/' . $rel;
		foreach ( $literals as $literal ) {
			if ( false !== strpos( $literal, '/' ) && '' !== trim( $literal, '/' ) && str_ends_with( $full, '/' . ltrim( $literal, '/' ) ) ) {
				return 'path';
			}
		}

		return null;
	}

	/**
	 * Every single-quoted or plain double-quoted string literal in the code
	 * that can load a template: `src/`, `templates/` and the plugin's main
	 * file. Tests are not loaders.
	 *
	 * @return list<string>
	 */
	private static function literals(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$files = array( self::REPO . '/waitcast.php' );
		foreach ( array( 'src', 'templates' ) as $dir ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::REPO . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}

		$out = array();
		foreach ( $files as $path ) {
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
					$out[] = stripcslashes( substr( $token[1], 1, -1 ) );
				}
			}
		}

		$cache = $out;
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private static function scandir_recount( string $dir, string $prefix ): array {
		$out = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				$out = array_merge( $out, self::scandir_recount( $path, $prefix . $entry . '/' ) );
			} else {
				$out[] = $prefix . $entry;
			}
		}
		return $out;
	}

	private static function templates_dir(): string {
		return (string) realpath( self::REPO . '/templates' );
	}
}
