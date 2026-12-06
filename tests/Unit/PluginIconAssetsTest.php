<?php
/**
 * Plugin icon guard.
 *
 * `GithubUpdater::icons()` hands WordPress three URLs under the installed copy.
 * A URL whose file is missing, or excluded from the release zip, draws a broken
 * image on Dashboard → Updates, and nothing else would report it: the updater
 * builds the URL from a string and never looks at the disk. So this reads the
 * URLs out of the source and checks each against the tree, the PNG sizes
 * against the keys WordPress picks them by, and `.distignore` against the
 * directory.
 *
 * The SVG is also the source the PNGs are drawn from, so it ships at both
 * sizes; a variant added later (lines, a dark screen) joins VARIANTS.
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class PluginIconAssetsTest extends TestCase {

	private const DIR = 'assets/img/brand/';

	private const VARIANTS = array( 'icon.svg' );

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * The `icons` map as the updater writes it, key => path under the plugin.
	 *
	 * @return array<string, string>
	 */
	private static function updaterIcons(): array {
		$source = (string) file_get_contents( self::root() . '/src/update/github-updater.php' );
		preg_match_all( '#\'(1x|2x|svg)\'\s*=>\s*\$base\s*\.\s*\'([^\']+)\'#', $source, $m, PREG_SET_ORDER );
		preg_match( '#\$base\s*=\s*plugin_dir_url\(\s*self::mainFile\(\)\s*\)\s*\.\s*\'([^\']+)\'#', $source, $base );

		$icons = array();
		foreach ( $m as $row ) {
			$icons[ $row[1] ] = ( $base[1] ?? '' ) . $row[2];
		}
		return $icons;
	}

	public function test_the_scan_reads_all_three_keys(): void {
		self::assertSame( array( '1x', '2x', 'svg' ), array_keys( self::updaterIcons() ), 'The source scan lost the icons map; fix the scan before trusting the checks below.' );
	}

	public function test_every_icon_url_resolves_to_a_file_of_the_promised_size(): void {
		$sizes = array(
			'1x' => 128,
			'2x' => 256,
		);

		foreach ( self::updaterIcons() as $key => $path ) {
			$file = self::root() . '/' . $path;
			self::assertFileExists( $file, "The updater advertises {$path} for '{$key}', and there is no such file." );

			if ( isset( $sizes[ $key ] ) ) {
				$info = getimagesize( $file );
				self::assertIsArray( $info );
				self::assertSame( array( $sizes[ $key ], $sizes[ $key ] ), array( $info[0], $info[1] ), "{$path} is the '{$key}' icon and must be {$sizes[ $key ]}px square." );
			}
		}
	}

	public function test_every_variant_ships_as_svg(): void {
		foreach ( self::VARIANTS as $name ) {
			$file = self::root() . '/' . self::DIR . $name;
			self::assertFileExists( $file );
			self::assertStringStartsWith( '<svg ', (string) file_get_contents( $file ), "{$name} is not an SVG document." );
		}
	}

	public function test_every_variant_ships_as_png_in_both_sizes(): void {
		foreach ( self::VARIANTS as $name ) {
			foreach ( array( 128, 256 ) as $size ) {
				$png  = substr( $name, 0, -4 ) . '-' . $size . '.png';
				$file = self::root() . '/' . self::DIR . $png;
				self::assertFileExists( $file, "{$png} is missing; every SVG variant ships as a 128 px and a 256 px PNG." );
				$info = getimagesize( $file );
				self::assertIsArray( $info );
				self::assertSame( array( $size, $size ), array( $info[0], $info[1] ), "{$png} must be {$size}px square." );
			}
		}
	}

	public function test_the_icons_are_not_excluded_from_the_distribution_zip(): void {
		$rules = array_filter( array_map( 'trim', file( self::root() . '/.distignore' ) ?: array() ) );

		foreach ( $rules as $rule ) {
			if ( '#' === $rule[0] ) {
				continue;
			}
			$pattern = trim( $rule, '/' );
			foreach ( array( 'assets', 'assets/img', rtrim( self::DIR, '/' ) ) as $dir ) {
				self::assertNotSame( $dir, $pattern, ".distignore excludes {$dir}, so the released zip ships without the icon." );
			}
			self::assertFalse( fnmatch( $pattern, 'icon-256.png' ) || fnmatch( $pattern, 'icon.svg' ), ".distignore rule '{$rule}' matches an icon file." );
		}
	}
}
