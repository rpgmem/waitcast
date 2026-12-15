<?php
/**
 * Every place the plugin writes CSS outside a stylesheet.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Support;

/**
 * The scan `InlineStyleTest` freezes, after Free Form Certificate's
 * `Tests\Support\InlineStyles`.
 *
 * An inline declaration is invisible to every stylesheet guard and beats the
 * tokenized class on specificity, so it does not follow the dark theme.
 *
 * WHAT COUNTS, on code with its comments removed (a docblock that mentions
 * `style=` is prose):
 *
 *  - a `style=` attribute, in PHP markup, a PHP string or a JS string,
 *    lower case as HTML is written here, so a constant named `STYLE` is not
 *    one; the look-behind refuses `data-wc-style=`, a data attribute ending
 *    in the word;
 *  - a `<style` element, and `wp_add_inline_style()`;
 *  - a DOM `.style.<prop> =` assignment, `.style.setProperty()` and
 *    `.style.cssText =`.
 *
 * WHAT DOES NOT: a script toggling `display`, which is `hidden` spelled by
 * hand, state rather than styling.
 */
final class InlineStyles {

	/**
	 * The PHP the scan reads: the plugin's code, its uninstaller and the
	 * build scripts, which write the standalone HTML.
	 */
	private const PHP_ROOTS = array( 'src', 'bin', 'templates', 'waitcast.php', 'uninstall.php' );

	private const JS_ROOT = 'assets/js';

	/**
	 * Kind => pattern. The match up to the first quote or line end is the
	 * key the register freezes, so two different declarations in one file
	 * are two entries.
	 */
	private const PHP_PATTERNS = array(
		'style='              => '/(?<![\w-])style\s*=\s*\\\\?["\']([^"\'\n\\\\]{0,70})/',
		'<style>'             => '/<style\b[^>\n]{0,40}/i',
		'wp_add_inline_style' => '/\bwp_add_inline_style\s*\(\s*([^,\n]{0,40})/',
	);

	private const JS_PATTERNS = array(
		'style='              => '/(?<![\w-])style\s*=\s*\\\\?["\']([^"\'\n\\\\]{0,70})/',
		'<style>'             => '/<style\b[^>\n]{0,40}/i',
		'.style.x ='          => '/\.style\.((?!display\b)[a-zA-Z]+)\s*=(?!=)\s*([^;\n]{0,50})/',
		'.style.setProperty'  => '/\.style\.setProperty\(\s*([^)\n]{0,50})/',
	);

	public static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Every PHP file the scan reads, repository-relative and sorted.
	 *
	 * @return array<int, string>
	 */
	public static function phpFiles(): array {
		$out = array();
		foreach ( self::PHP_ROOTS as $root ) {
			$path = self::root() . '/' . $root;
			if ( is_file( $path ) ) {
				$out[] = $root;
				continue;
			}
			$walk = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $walk as $file ) {
				if ( str_ends_with( $file->getPathname(), '.php' ) ) {
					$out[] = substr( $file->getPathname(), strlen( self::root() ) + 1 );
				}
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Every non-minified script of the plugin's own, repository-relative and
	 * sorted. The vendored libraries are someone else's code.
	 *
	 * @return array<int, string>
	 */
	public static function jsFiles(): array {
		$out = array();
		foreach ( (array) glob( self::root() . '/' . self::JS_ROOT . '/*.js' ) as $path ) {
			if ( ! str_ends_with( (string) $path, '.min.js' ) ) {
				$out[] = self::JS_ROOT . '/' . basename( (string) $path );
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Every occurrence, per file.
	 *
	 * @return array<string, array<string, int>> File => `kind: text` => count.
	 */
	public static function found(): array {
		$out = array();
		foreach ( self::phpFiles() as $file ) {
			foreach ( self::inCode( self::phpCode( (string) file_get_contents( self::root() . '/' . $file ) ), true ) as $key => $count ) {
				$out[ $file ][ $key ] = $count;
			}
		}
		foreach ( self::jsFiles() as $file ) {
			foreach ( self::inCode( self::jsCode( (string) file_get_contents( self::root() . '/' . $file ) ), false ) as $key => $count ) {
				$out[ $file ][ $key ] = $count;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Occurrences of each kind in a piece of code without comments.
	 *
	 * @return array<string, int> `kind: text` => count.
	 */
	public static function inCode( string $code, bool $is_php ): array {
		$out = array();
		foreach ( $is_php ? self::PHP_PATTERNS : self::JS_PATTERNS as $kind => $pattern ) {
			preg_match_all( $pattern, $code, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$key         = $kind . ': ' . trim( (string) preg_replace( '/\s+/', ' ', $match[0] ) );
				$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * PHP source without its comments.
	 */
	public static function phpCode( string $source ): string {
		$code = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code .= is_array( $token ) ? $token[1] : $token;
		}
		return $code;
	}

	/**
	 * JavaScript source without its comments, strings and template literals
	 * left whole.
	 */
	public static function jsCode( string $source ): string {
		$out   = '';
		$len   = strlen( $source );
		$quote = '';
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $source[ $i ];
			if ( '' !== $quote ) {
				$out .= $ch;
				if ( '\\' === $ch && $i + 1 < $len ) {
					$out .= $source[ ++$i ];
				} elseif ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch || '`' === $ch ) {
				$quote = $ch;
				$out  .= $ch;
				continue;
			}
			$next = $source[ $i + 1 ] ?? '';
			if ( '/' === $ch && '/' === $next ) {
				$end = strpos( $source, "\n", $i );
				$i   = false === $end ? $len : $end - 1;
				continue;
			}
			if ( '/' === $ch && '*' === $next ) {
				$end = strpos( $source, '*/', $i + 2 );
				$i   = false === $end ? $len : $end + 1;
				continue;
			}
			$out .= $ch;
		}
		return $out;
	}
}
