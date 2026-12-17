<?php
/**
 * An element a template prints `hidden` stays hidden until a script shows it.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * The browser hides `[hidden]` with its own `display: none`, the weakest rule
 * on the page, so a class that sets `display` shows the element anyway. The
 * copy card's replace warning was a `.wc-admin-state`, whose `display: flex`
 * kept it on screen with its Replace and Cancel buttons, and Cancel, which
 * only set `hidden`, did nothing (#558).
 *
 * Each page the plugin draws carries one rule that hides `[hidden]` with
 * `!important` under its root class (`SCOPES`), so the fix is never one class
 * at a time. A template outside those roots is a document of its own; there,
 * every element printed `hidden` whose class sets `display` needs a
 * `[hidden]` rule naming that class or one of its `data-wc-*` attributes.
 *
 * What it does not see: a class a script adds, an element a script builds,
 * and a `display` set through a descendant selector of another class.
 *
 * @coversNothing
 */
final class HiddenDisplayTest extends TestCase {

	/**
	 * Template path prefix => the rule that hides `[hidden]` under its page's
	 * root class. The admin's sections and the documentation render inside
	 * `templates/admin/menu.php`'s `.waitcast-admin`; the issuer and the
	 * panel inside the device page's body.
	 */
	private const SCOPES = array(
		'templates/admin/'     => '.waitcast-admin [hidden]',
		'templates/docs/'      => '.waitcast-admin [hidden]',
		'templates/console.php' => '.waitcast-console [hidden]',
		'templates/follow.php' => '.waitcast-follow [hidden]',
		'templates/device.php' => '.waitcast-device [hidden]',
		'templates/issuer.php' => '.waitcast-device [hidden]',
		'templates/panel/'     => '.waitcast-device [hidden]',
	);

	/**
	 * Templates that are documents of their own, outside every root above.
	 */
	private const OWN_DOCUMENT = array(
		'templates/admin/manual-sheet.php',
	);

	/**
	 * The rule that hides `[hidden]` for a template, or '' outside every root.
	 *
	 * @param string $file Template path from the plugin root.
	 */
	private static function scope( string $file ): string {
		if ( in_array( $file, self::OWN_DOCUMENT, true ) ) {
			return '';
		}
		foreach ( self::SCOPES as $prefix => $rule ) {
			if ( str_starts_with( $file, $prefix ) ) {
				return $rule;
			}
		}

		return '';
	}

	public function test_each_page_root_hides_hidden_elements(): void {
		$rules = self::displayRules();
		foreach ( array_unique( self::SCOPES ) as $selector ) {
			$found = array_filter( $rules, static fn( array $r ): bool => $selector === $r['selector'] && 'none' === $r['display'] && $r['important'] );
			self::assertNotEmpty( $found, $selector . ' { display: none !important; } is missing.' );
		}
	}

	public function test_every_template_has_a_root(): void {
		$root  = dirname( __DIR__, 2 );
		$files = glob( $root . '/templates/{,*/,*/*/}*.php', GLOB_BRACE ) ?: array();
		self::assertGreaterThan( 30, count( $files ), 'The template scan no longer reads the templates.' );
		foreach ( $files as $path ) {
			$file = substr( $path, strlen( $root ) + 1 );
			self::assertTrue( in_array( $file, self::OWN_DOCUMENT, true ) || '' !== self::scope( $file ), $file . ' renders under which page root? Add it to SCOPES or OWN_DOCUMENT.' );
		}
	}

	/**
	 * Elements printed `hidden`, with their classes and `data-wc-*` names.
	 *
	 * @return array<int, array{file: string, classes: array<int, string>, data: array<int, string>}>
	 */
	private static function hiddenElements(): array {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/templates', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			// A PHP block inside a tag would end the tag at its closing marker.
			$source = (string) preg_replace( '/<\?php.*?\?>/s', 'X', $source );
			preg_match_all( '/<[a-z][a-z0-9]*\s[^>]*>/i', $source, $tags );
			foreach ( $tags[0] as $tag ) {
				if ( ! preg_match( '/\shidden(?=[\s>\/])/', $tag ) || ! preg_match( '/\sclass="([^"]*)"/', $tag, $class ) ) {
					continue;
				}
				preg_match_all( '/\s(data-wc-[a-z0-9-]+)/', $tag, $data );
				$found[] = array(
					'file'    => substr( $file->getPathname(), strlen( $root ) + 1 ),
					'classes' => array_values( array_filter( preg_split( '/\s+/', $class[1] ) ?: array(), static fn( string $name ): bool => (bool) preg_match( '/^[a-z][a-z0-9_-]*$/i', $name ) ) ),
					'data'    => $data[1],
				);
			}
		}

		return $found;
	}

	/**
	 * Every selector entry of every sheet, with its `display` value.
	 *
	 * @return array<int, array{selector: string, display: string, important: bool}>
	 */
	private static function displayRules(): array {
		$out = array();
		foreach ( CssSelectors::sheets() as $sheet ) {
			foreach ( CssSelectors::rules( (string) file_get_contents( $sheet ) ) as $rule ) {
				$display   = '';
				$important = false;
				foreach ( CssSelectors::declarations( $rule['body'] ) as $declaration ) {
					if ( 'display' === $declaration[0] ) {
						$important = str_contains( $declaration[1], '!important' );
						$display   = trim( str_replace( '!important', '', $declaration[1] ) );
					}
				}
				if ( '' === $display ) {
					continue;
				}
				foreach ( CssSelectors::split_list( $rule['selector'] ) as $one ) {
					$out[] = array(
						'selector'  => trim( $one ),
						'display'   => $display,
						'important' => $important,
					);
				}
			}
		}

		return $out;
	}

	public function test_a_hidden_element_is_not_shown_by_its_class(): void {
		$elements = self::hiddenElements();
		$rules    = self::displayRules();

		// The scan reads something: the copy card's warning is one of them.
		$warnings = array_filter( $elements, static fn( array $e ): bool => in_array( 'data-wc-copy-confirm', $e['data'], true ) );
		self::assertCount( 1, $warnings, 'The template scan no longer finds the copy warning.' );
		self::assertNotEmpty( array_filter( $rules, static fn( array $r ): bool => '.wc-admin-state' === $r['selector'] ), 'The sheet scan no longer finds .wc-admin-state.' );

		$shown = array();
		foreach ( $elements as $element ) {
			$scope = self::scope( $element['file'] );
			if ( '' !== $scope && array() !== array_filter( $rules, static fn( array $r ): bool => $scope === $r['selector'] && 'none' === $r['display'] && $r['important'] ) ) {
				continue;
			}
			foreach ( $element['classes'] as $class ) {
				$sets = array_filter(
					$rules,
					static fn( array $r ): bool => 'none' !== $r['display'] && (bool) preg_match( '/(^|[\s>+~])\.' . preg_quote( $class, '/' ) . '$/', $r['selector'] )
				);
				if ( array() === $sets ) {
					continue;
				}
				$names = array_merge( array( '.' . $class ), array_map( static fn( string $d ): string => '[' . $d . ']', $element['data'] ) );
				$hides = array_filter(
					$rules,
					static function ( array $r ) use ( $names ): bool {
						if ( 'none' !== $r['display'] || ! str_ends_with( $r['selector'], '[hidden]' ) ) {
							return false;
						}
						foreach ( $names as $name ) {
							if ( str_contains( $r['selector'], $name . '[hidden]' ) ) {
								return true;
							}
						}
						return false;
					}
				);
				if ( array() === $hides ) {
					$shown[] = $element['file'] . ': .' . $class . ' sets display ' . reset( $sets )['display'];
				}
			}
		}

		self::assertSame( array(), array_values( array_unique( $shown ) ), 'Add a `[hidden] { display: none; }` rule for these classes.' );
	}
}
