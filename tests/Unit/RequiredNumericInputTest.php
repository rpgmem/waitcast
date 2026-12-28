<?php
/**
 * Every admin number input demands a value, or says why it does not.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guard over `<input type="number">` in `src/` and `templates/` (#783),
 * Free Form Certificate's `RequiredNumericInputTest` under this plugin's
 * paths.
 *
 * A number input without `required` posts the empty string when cleared,
 * and `absint( '' )` is 0. What that 0 then means is up to whoever reads it:
 * in Free Form Certificate it barred every submission from every address
 * (rpgmem/ffcertificate#1114). The attribute is the cheap half; the save
 * handler still treats empty as "not supplied".
 *
 * An input stays without `required` only for a reason that makes the
 * attribute a bug, listed in KNOWN_OPTIONAL:
 *
 *  1. empty is a documented value ("leave it empty for the usual one");
 *  2. a script sets `required` when the block it sits in shows, because a
 *     required field in a hidden block blocks its form.
 *
 * The list is compared both ways: an exception that gained `required` or
 * left the tree fails, so it cannot outlive what it excuses.
 *
 * @coversNothing Its subject is the markup under `src/` and `templates/`.
 */
final class RequiredNumericInputTest extends TestCase {

	/**
	 * Inputs that must not carry `required` in the markup, each with its
	 * reason. Keyed `path::name`.
	 */
	private const KNOWN_OPTIONAL = array(
		'templates/admin/issuer.php::print_codepage_number' => 'empty is the usual table for the code page; IssuerSettings reads "" as not supplied',
		'templates/admin/content.php::duration'             => 'empty is the kind\'s own time (or the file\'s length); the REST controller reads "" as null',
		'templates/admin/panel.php::chime_volume'           => 'empty follows the site\'s chime volume (#1019); Config::save() reads "" as null',
		'templates/admin/panel.php::content_volume'         => 'empty follows the site\'s content volume (#1019); Config::save() reads "" as null',
		'templates/admin/panel.php::stream_volume'          => 'empty follows the site\'s streams volume (#1019); Config::save() reads "" as null',
		'templates/admin/alerts.php::minutes_custom'        => 'admin-alerts.js sets required while "Other…" is picked and disables the field otherwise, so a hidden block never blocks the form',
	);

	/**
	 * Every number input, `path::name` => whether it carries `required`.
	 *
	 * A PHP block is blanked before the tag is read: an `<?php echo … ?>`
	 * inside an attribute carries a `>` that would cut the tag short. A
	 * printed name keeps its literal parts, so `name="<?php echo esc_attr(
	 * Printing::CODEPAGE_NUMBER ); ?>"` is read through the constant.
	 *
	 * @return array<string, bool>
	 */
	private static function scan(): array {
		$found = array();
		foreach ( self::files() as $path => $source ) {
			$source = (string) preg_replace_callback(
				'/<\?php.*?\?>/s',
				static fn ( array $m ): string => self::printed( $m[0] ),
				$source
			);
			preg_match_all( '/<input\b[^>]*>/s', $source, $tags );
			$index = 0;
			foreach ( $tags[0] as $tag ) {
				$tag = (string) preg_replace( '/\s+/', ' ', $tag );
				if ( ! str_contains( $tag, 'type="number"' ) || '<input type="number">' === $tag ) {
					continue;
				}
				++$index;
				$name = 1 === preg_match( '/\bname="([^"]*)"/', $tag, $m ) || 1 === preg_match( '/\bid="([^"]*)"/', $tag, $m ) ? trim( $m[1] ) : '';
				$key  = $path . '::' . ( '' !== $name ? $name : '#' . $index );
				self::assertArrayNotHasKey( $key, $found, "Two number inputs read as {$key}: give one a name or an id." );
				$found[ $key ] = 1 === preg_match( '/\brequired\b/', $tag );
			}
		}
		return $found;
	}

	/**
	 * What a PHP block prints where the scan can read it: the value of a
	 * `Printing::CODEPAGE_NUMBER`-style constant, else blanks of its length.
	 *
	 * @param string $block The `<?php … ?>` block.
	 */
	private static function printed( string $block ): string {
		if ( 1 === preg_match( '/^<\?php\s+echo\s+esc_attr\(\s*(\w+)::([A-Z_][A-Z0-9_]*)\s*\);\s*\?>$/', $block, $m ) ) {
			$value = self::constants()[ $m[1] ][ $m[2] ] ?? null;
			if ( null !== $value ) {
				return $value;
			}
		}
		return str_repeat( ' ', strlen( $block ) );
	}

	/**
	 * Class short name => its string constants, across `src/`.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function constants(): array {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( self::files() as $path => $source ) {
			if ( ! str_starts_with( $path, 'src/' ) || 1 !== preg_match( '/\bclass\s+(\w+)/', $source, $cm ) ) {
				continue;
			}
			preg_match_all( "/const\s+([A-Z_][A-Z0-9_]*)\s*=\s*'([^']*)'/", $source, $m, PREG_SET_ORDER );
			foreach ( $m as $c ) {
				$out[ $cm[1] ][ $c[1] ] = $c[2];
			}
		}
		return $out;
	}

	/**
	 * Every `.php` file under `src/` and `templates/`, relative path =>
	 * contents.
	 *
	 * @return array<string, string>
	 */
	private static function files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array();
		foreach ( array( 'src', 'templates' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
					$files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = (string) file_get_contents( $file->getPathname() );
				}
			}
		}
		ksort( $files );
		return $files;
	}

	public function test_every_number_input_requires_a_value_or_is_listed(): void {
		$unlisted = array();
		foreach ( self::scan() as $key => $required ) {
			if ( ! $required && ! isset( self::KNOWN_OPTIONAL[ $key ] ) ) {
				$unlisted[] = $key;
			}
		}
		self::assertSame( array(), $unlisted, "A number input accepts an empty value. Add `required`, or list it in KNOWN_OPTIONAL with its reason:\n" . implode( "\n", $unlisted ) );
	}

	public function test_the_exception_list_does_not_outlive_what_it_excuses(): void {
		$found = self::scan();
		$stale = array();
		foreach ( array_keys( self::KNOWN_OPTIONAL ) as $key ) {
			if ( ! isset( $found[ $key ] ) ) {
				$stale[] = $key . ' (gone)';
			} elseif ( $found[ $key ] ) {
				$stale[] = $key . ' (now required)';
			}
		}
		self::assertSame( array(), $stale, "An exception no longer describes the markup: drop it from KNOWN_OPTIONAL:\n" . implode( "\n", $stale ) );
	}

	/**
	 * The scan read every number input there is: its count equals a second
	 * reading, a plain count of `type="number"` over the same files.
	 */
	public function test_the_scan_sees_every_number_input(): void {
		$recount = 0;
		foreach ( self::files() as $source ) {
			$recount += substr_count( $source, 'type="number"' ) - substr_count( $source, '<input type="number">' );
		}
		self::assertGreaterThan( 0, $recount );
		self::assertCount( $recount, self::scan() );
	}

	/**
	 * A name printed through a constant is read through it.
	 */
	public function test_a_name_printed_through_a_constant_is_read(): void {
		self::assertArrayHasKey( 'templates/admin/issuer.php::print_codepage_number', self::scan() );
	}
}
