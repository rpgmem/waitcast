<?php
/**
 * Class-naming idiom guard.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Tests\Support\CssSelectors;

/**
 * A class name says what it is by its shape (#773), Free Form Certificate's
 * `ClassNamingIdiomTest` under this plugin's prefix:
 *
 *  - **a state** the interaction turns on and off (open, current, armed) is
 *    unprefixed, as `is-` / `has-`, and only ever appears compounded with a
 *    class of ours;
 *  - **everything else of ours**, a variant the data dictates or an element
 *    of a component, takes `wc-` (or `waitcast-`, the page roots).
 *
 * What a sheet names beyond that is markup somebody else prints (WordPress,
 * Site PWA), each listed with its reason. The list is a ratchet both ways: a
 * new name fails, and a listed one no sheet reads any more fails too.
 *
 * It is about reading, not collision: `CssNamespaceAnchorTest` already
 * requires every selector to name something of ours, so a bare `.open` would
 * sit behind a `wc-` ancestor; what it would not say is whose it is. And a
 * variant built at run time from a bare word is a name no search for `wc-`
 * finds, which is how dead rules hide.
 *
 * It reads the sheets as text; the markup is `CssNamespaceAnchorTest`'s and
 * the emitters' business.
 *
 * @coversNothing Its subject is the class names in `assets/css`, not one class.
 */
final class ClassNamingIdiomTest extends TestCase {

	/**
	 * The shapes of our own names: a state, or the plugin's prefix.
	 */
	private const OURS = '/^(is-|has-|wc-|wc_|waitcast)/';

	/**
	 * Families somebody else prints. Prefix => reason.
	 *
	 * @var array<string, string>
	 */
	private const VENDOR_PREFIXES = array(
		'wp-'       => 'WordPress core (`wp-admin` on the body, `wp-menu-image` in the admin menu)',
		'site-pwa-' => 'Site PWA prints `site-pwa-app` on the app frame; the console reads it to take the app look',
	);

	/**
	 * Single names somebody else prints. Name => reason.
	 *
	 * @var array<string, string>
	 */
	private const VENDOR_CLASSES = array(
		'attachment'         => 'core media library item; the private-media sheet marks the ones that are ours',
		'description'        => 'core field helper text',
		'notice'             => 'core admin notice',
		'regular-text'       => 'core input width modifier',
		'screen-reader-text' => 'core visually hidden text; the console and the device pages declare it themselves, because a theme or a standalone page need not',
		'striped'            => 'core list-table modifier',
		'widefat'            => 'core table modifier',
	);

	/**
	 * Every class a selector names, by sheet.
	 *
	 * Attribute selectors and strings are dropped first, so a value such as
	 * `[src$=".js"]` is not read as a class.
	 *
	 * @param string $selector One selector.
	 * @return list<string>
	 */
	private static function classes( string $selector ): array {
		$selector = (string) preg_replace( '/\[[^\]]*\]|"[^"]*"|\'[^\']*\'/', '', $selector );
		preg_match_all( '/\.(-?[_a-zA-Z][\w-]*)/', $selector, $m );
		return $m[1];
	}

	/**
	 * Name => the sheets that name it, for every name that is not ours.
	 *
	 * @return array<string, list<string>>
	 */
	private function foreign(): array {
		$out = array();
		foreach ( CssSelectors::sheets() as $path ) {
			foreach ( CssSelectors::of( (string) file_get_contents( $path ) ) as $selector ) {
				foreach ( self::classes( $selector ) as $class ) {
					if ( 1 !== preg_match( self::OURS, $class ) ) {
						$out[ $class ][ basename( $path ) ] = true;
					}
				}
			}
		}

		$names = array();
		foreach ( $out as $class => $sheets ) {
			$names[ $class ] = array_keys( $sheets );
		}
		ksort( $names );
		return $names;
	}

	/**
	 * Whether a name is listed as somebody else's.
	 *
	 * @param string $class The class.
	 */
	private static function vendor( string $class ): bool {
		if ( isset( self::VENDOR_CLASSES[ $class ] ) ) {
			return true;
		}
		foreach ( array_keys( self::VENDOR_PREFIXES ) as $prefix ) {
			if ( str_starts_with( $class, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_every_class_is_a_state_ours_or_a_listed_vendor_name(): void {
		$bare = array();
		foreach ( $this->foreign() as $class => $sheets ) {
			if ( ! self::vendor( $class ) ) {
				$bare[] = ".{$class} (" . implode( ', ', $sheets ) . ')';
			}
		}

		self::assertSame(
			array(),
			$bare,
			"A class with no `wc-` prefix and no `is-` / `has-`. Name a state `is-<state>`, give a variant or an element the `wc-` prefix (and rename its emitters), or, when WordPress or another plugin prints it, list it with the reason:\n" . implode( "\n", $bare )
		);
	}

	/**
	 * The vendor list is exactly what the sheets read: a name no sheet reads
	 * any more leaves, and this comparison is also the scan's self-check, since
	 * a scan that read nothing would leave every entry unread.
	 */
	public function test_every_listed_vendor_name_is_still_read(): void {
		$read = array_keys( $this->foreign() );

		self::assertSame( array(), array_values( array_diff( array_keys( self::VENDOR_CLASSES ), $read ) ), 'A listed vendor class no sheet names any more: drop it.' );
		foreach ( array_keys( self::VENDOR_PREFIXES ) as $prefix ) {
			$used = array_filter( $read, static fn ( string $class ): bool => str_starts_with( $class, $prefix ) );
			self::assertNotSame( array(), $used, "No sheet names a `{$prefix}` class any more: drop the prefix." );
		}
	}

	public function test_every_listed_name_carries_a_reason(): void {
		foreach ( array_merge( self::VENDOR_CLASSES, self::VENDOR_PREFIXES ) as $name => $reason ) {
			self::assertGreaterThanOrEqual( 15, strlen( $reason ), $name );
		}
	}

	public function test_the_extraction_reads_classes_and_skips_values(): void {
		self::assertSame( array( 'wc-a', 'is-open', 'fit' ), self::classes( '.wc-a.is-open > .fit::after' ) );
		self::assertSame( array( 'wc-a' ), self::classes( '.wc-a[data-src$=".js"]' ) );
		self::assertSame( array( 'wc-a' ), self::classes( ".wc-a:not([href*='x.css'])" ) );
	}
}
