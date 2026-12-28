<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Content\Streams;
use WaitCast\Follow\Qr;

/**
 * The code the plugin ships from someone else (#40) lives in `libs/js/`,
 * named `<library>-<version>.<ext>` with its licence beside it, and nothing
 * Dependabot can see: a vulnerability there is noticed by a person, so what
 * is shipped has to be readable off the tree. This freezes the directory and
 * the bytes, so a bundle cannot change without somebody saying so; it cannot
 * see a published vulnerability.
 *
 * @covers \WaitCast\Follow\Qr
 * @covers \WaitCast\Content\Streams
 */
final class VendoredBundleInventoryTest extends TestCase {

	/**
	 * Every file in `libs/js/`, with its SHA-256. The encoder is Free
	 * Form Certificate's copy, byte for byte: Nayuki's `qrcodegen.ts` at tag
	 * v1.8.0 compiled with `tsc --target es2015` (SHA-256
	 * 3aa8abbf00917b15de7577e5474bef316c1d5b0e46f5ccf2bb679fd65a738338) and
	 * minified with `npx terser --compress --mangle` (terser 5.51.4, #804),
	 * so the two plugins audit one file. hls.js (#652)
	 * is `dist/hls.light.min.js` of the npm package `hls.js` 1.7.5, byte for
	 * byte, its licence the package's `LICENSE`.
	 */
	private const FILES = array(
		'hls-light-1.7.5.min.js'      => 'f7e2119b620b9e46b765e9fb85c4ef8a6295b07cf29b87907425103d76518a7f',
		'hls-light-1.7.5.LICENSE.txt' => 'ca8773cf798c7ed997d4dd7c8e23c348699f8d5b7462636694cc14de6cda12db',
		'qrcodegen-1.8.0.min.js'      => '48615cac46c5d97bee0175066a166b8a360eefaeee542c96af643944b0da49ef',
		'qrcodegen-1.8.0.LICENSE.txt' => '6e8893b0624b7023cd920236465349bb8cf075f9c8eb71130c24dbe764867fff',
	);

	private static function dir(): string {
		return dirname( __DIR__, 2 ) . '/libs/js';
	}

	public function test_the_directory_holds_exactly_the_listed_files_with_their_bytes(): void {
		$found = array_values( array_diff( (array) scandir( self::dir() ), array( '.', '..' ) ) );
		sort( $found );
		$listed = array_keys( self::FILES );
		sort( $listed );
		self::assertSame( $listed, $found, 'A file joined or left libs/js without this list.' );
		self::assertCount( count( self::FILES ), (array) glob( self::dir() . '/*' ), 'A second count by another route agrees.' );
		foreach ( self::FILES as $file => $hash ) {
			self::assertSame( $hash, hash_file( 'sha256', self::dir() . '/' . $file ), "{$file} is no longer the audited copy." );
		}
	}

	public function test_every_bundle_carries_its_licence_and_the_path_follows_the_constant(): void {
		foreach ( array_keys( self::FILES ) as $file ) {
			if ( str_ends_with( $file, '.js' ) ) {
				self::assertArrayHasKey( preg_replace( '/(\\.min)?\\.js$/', '', $file ) . '.LICENSE.txt', self::FILES, "{$file} ships without its licence." );
			}
		}
		self::assertFileExists( self::dir() . '/qrcodegen-' . Qr::QRCODEGEN_VERSION . '.min.js', 'A bumped version needs the renamed file.' );
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/follow/qr.php' );
		self::assertStringContainsString( "'libs/js/qrcodegen-' . self::QRCODEGEN_VERSION . '.min.js'", $source, 'The path is built from the constant, never a literal.' );
		self::assertFileExists( self::dir() . '/hls-light-' . Streams::HLS_VERSION . '.min.js', 'A bumped hls.js needs the renamed file.' );
		$streams = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/content/streams.php' );
		self::assertStringContainsString( "'libs/js/hls-light-' . self::HLS_VERSION . '.min.js'", $streams, 'The path is built from the constant, never a literal.' );
		$distignore = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.distignore' );
		self::assertDoesNotMatchRegularExpression( '#^/?libs#m', $distignore, 'The bundles ship in the zip.' );
	}

	public function test_the_main_plugin_file_declares_every_bundle_s_version(): void {
		$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/waitcast.php' );
		$seen = 0;
		foreach ( array_keys( self::FILES ) as $file ) {
			if ( 1 !== preg_match( '/^([a-z0-9-]+)-(\d+(?:\.\d+)+)(?:\.min)?\.js$/', $file, $m ) ) {
				continue;
			}
			++$seen;
			$constant = 'WAITCAST_' . strtoupper( str_replace( '-', '_', $m[1] ) ) . '_VERSION';
			self::assertMatchesRegularExpression( "/^define\\( '{$constant}', '" . preg_quote( $m[2], '/' ) . "' \\); \\/\\/ .+ - https:\\/\\/\\S+ \\(.+\\)/m", $main, "{$file} has no version constant, with its upstream and licence, in the main plugin file (#805)." );
		}
		self::assertSame( count( preg_grep( '/\.js$/', array_keys( self::FILES ) ) ), $seen, 'Every bundle was read.' );
		self::assertSame( \WAITCAST_HLS_LIGHT_VERSION, Streams::HLS_VERSION, 'The class reads the main file\'s constant.' );
		self::assertSame( \WAITCAST_QRCODEGEN_VERSION, Qr::QRCODEGEN_VERSION, 'The class reads the main file\'s constant.' );
	}
}
