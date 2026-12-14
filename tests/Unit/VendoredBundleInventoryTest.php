<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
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
 */
final class VendoredBundleInventoryTest extends TestCase {

	/**
	 * Every file in `libs/js/`, with its SHA-256. The encoder is Free
	 * Form Certificate's copy, byte for byte: Nayuki's `qrcodegen.ts` at tag
	 * v1.8.0 compiled with `tsc --target es2015` and left unchanged, as its
	 * licence file records, so the two plugins audit one file.
	 */
	private const FILES = array(
		'qrcodegen-1.8.0.js'          => '3aa8abbf00917b15de7577e5474bef316c1d5b0e46f5ccf2bb679fd65a738338',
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
				self::assertArrayHasKey( substr( $file, 0, -3 ) . '.LICENSE.txt', self::FILES, "{$file} ships without its licence." );
			}
		}
		self::assertFileExists( self::dir() . '/qrcodegen-' . Qr::QRCODEGEN_VERSION . '.js', 'A bumped version needs the renamed file.' );
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/follow/qr.php' );
		self::assertStringContainsString( "'libs/js/qrcodegen-' . self::QRCODEGEN_VERSION . '.js'", $source, 'The path is built from the constant, never a literal.' );
		$distignore = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.distignore' );
		self::assertDoesNotMatchRegularExpression( '#^/?libs#m', $distignore, 'The bundles ship in the zip.' );
	}
}
