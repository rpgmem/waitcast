<?php
/**
 * Device-clock guard (#707).
 *
 * A device follows the site's clock (#266): a time of day, a date or a
 * countdown on a device reads `WaitCast.device.now()`, and is written in the
 * site's time zone, because the tablet's or the phone's clock may be off and
 * its zone may not be the site's. This guard refuses, in every script, the
 * two shapes that read the device instead:
 *
 *  - `new Date()` with no argument, or `new Date( Date.now() )`, the
 *    device's moment where a time is shown;
 *  - `toLocaleString()`, `toLocaleDateString()` and `toLocaleTimeString()`,
 *    which write a moment in the device's zone.
 *
 * `Date.now()` alone stays allowed: it measures elapsed time, which any
 * clock does. A line that must keep a shape is listed with its reason, both
 * ways. It sees presence, never truth: a site instant compared with
 * `Date.now()` passes, which is what the follow page did before #707.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is how every script reads the time, not one
 * class.
 */
final class DeviceClockTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * The device's moment, or a moment in the device's zone.
	 */
	private const DEVICE_TIME = '/new\s+Date\(\s*(?:Date\.now\(\s*\)\s*)?\)|\.toLocale(?:Date|Time)?String\(/';

	/**
	 * Lines that keep a shape, `file => [ part of the line => reason ]`.
	 */
	private const ALLOWED = array(
		'panel-diagnostic.js' => array(
			'return new Date( now ).toLocaleTimeString();' => 'The fallback where the browser does not know the site\'s zone; `now` is already the site\'s clock.',
		),
	);

	public function test_no_script_reads_the_time_of_day_from_the_device(): void {
		$found = array();
		$used  = array();
		foreach ( $this->scripts() as $name => $source ) {
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( 1 === preg_match( '/^\s*(?:\*|\/\/)/', $line ) || 1 !== preg_match( self::DEVICE_TIME, $line ) ) {
					continue;
				}
				$allowed = false;
				foreach ( self::ALLOWED[ $name ] ?? array() as $part => $reason ) {
					if ( str_contains( $line, $part ) ) {
						$allowed               = true;
						$used[ $name . $part ] = $reason;
					}
				}
				if ( ! $allowed ) {
					$found[] = $name . ':' . ( $number + 1 ) . ' ' . trim( $line );
				}
			}
		}
		self::assertSame( array(), $found, 'Show a time on the site\'s clock (WaitCast.device.now()) in the site\'s zone, never the device\'s (#266, #707).' );

		$listed = array();
		foreach ( self::ALLOWED as $name => $parts ) {
			foreach ( $parts as $part => $reason ) {
				$listed[] = $name . $part;
			}
		}
		self::assertSame( $listed, array_keys( $used ), 'An allowed line no longer exists: take it off the list.' );
	}

	public function test_the_pattern_sees_each_shape(): void {
		foreach ( array( 'format( new Date() )', 'new Date( Date.now() )', 'd.toLocaleTimeString()', 'd.toLocaleDateString( "pt-BR" )', 'd.toLocaleString()' ) as $shape ) {
			self::assertSame( 1, preg_match( self::DEVICE_TIME, $shape ), $shape );
		}
		foreach ( array( 'new Date( now )', 'new Date( siteNow() )', 'Date.now() - started', 'n.toLocaleUpperCase()', 'new Date( Date.now() + offset )' ) as $shape ) {
			self::assertSame( 0, preg_match( self::DEVICE_TIME, $shape ), $shape );
		}
	}

	/**
	 * The plugin's own scripts, by file name, without the minified builds.
	 *
	 * @return array<string, string>
	 */
	private function scripts(): array {
		$dir   = self::REPO . '/assets/js';
		$files = array();
		foreach ( glob( $dir . '/*.js' ) ?: array() as $path ) {
			$name = basename( $path );
			if ( ! str_ends_with( $name, '.min.js' ) ) {
				$files[ $name ] = (string) file_get_contents( $path );
			}
		}
		// The recount: the same directory read another way.
		$recount = array_filter(
			scandir( $dir ) ?: array(),
			static fn( string $name ): bool => str_ends_with( $name, '.js' ) && ! str_ends_with( $name, '.min.js' )
		);
		self::assertCount( count( $recount ), $files, 'The scan of assets/js lost a script.' );
		self::assertArrayHasKey( 'issuer.js', $files, 'The scan of assets/js missed the issuer.' );
		return $files;
	}
}
