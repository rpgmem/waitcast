<?php
/**
 * Error-status guard (#691).
 *
 * WordPress answers a `WP_Error` without a status with a 500, and the issuer
 * shows the site's message only below 500, so a refusal built without one
 * hid its reason. Every `new WP_Error()` under `src/` names its status, and
 * the few that never reach a request are listed here with their reason, in
 * both directions: a listed one that no longer exists fails too.
 *
 * It sees presence, never truth: an error whose status is wrong for what it
 * means passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is every error the plugin builds, not one class.
 */
final class ErrorStatusTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * Errors that never reach a request, by file and code, with the reason.
	 */
	private const NO_STATUS = array(
		'src/database/table-repository.php' => array(
			'null'     => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'int'      => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'range'    => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'ref'      => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'bool'     => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'enum'     => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'time'     => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'date'     => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'datetime' => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
			'string'   => 'A column check inside validate(); it leaves as invalid(), which carries a 400.',
		),
		'src/update/github-updater.php' => array(
			'waitcast_updater_checksum' => 'Returned to the WordPress upgrader, which shows its message; no REST route answers it.',
		),
	);

	public function test_every_error_names_its_status(): void {
		$found = array();
		$seen  = array();
		foreach ( $this->errors() as $error ) {
			if ( $error['status'] ) {
				continue;
			}
			if ( isset( self::NO_STATUS[ $error['file'] ][ $error['code'] ] ) ) {
				$seen[ $error['file'] ][ $error['code'] ] = true;
				continue;
			}
			$found[] = $error['file'] . ':' . $error['line'] . ' ' . $error['code'];
		}
		self::assertSame( array(), $found, "Give the error a status: new WP_Error( \$code, \$message, array( 'status' => 4xx ) ) (#691)." );

		$stale = array();
		foreach ( self::NO_STATUS as $file => $codes ) {
			foreach ( array_keys( $codes ) as $code ) {
				if ( ! isset( $seen[ $file ][ $code ] ) ) {
					$stale[] = $file . ' ' . $code;
				}
			}
		}
		self::assertSame( array(), $stale, 'A listed error without a status no longer exists there; take it off NO_STATUS.' );
	}

	public function test_the_scan_reads_each_shape(): void {
		$read = $this->read(
			'<?php
			$a = new WP_Error( \'a\', \'x\' );
			$b = new \\WP_Error( \'b\', __( \'(y)\', \'d\' ), array( \'status\' => 409 ) );
			$c = new WP_Error(
				self::TAKEN,
				/* translators: %s: x. */
				sprintf( __( \'%s\', \'d\' ), $x ),
				array( \'column\' => \'code\' )
			);
			$d = new WP_Error( \'d\', \'\', array( \'status\' => 400, \'field\' => \'day\' ) );
			$e = new Other( \'e\' );',
			'x.php'
		);
		self::assertSame(
			array( array( 'a', false ), array( 'b', true ), array( 'self::TAKEN', false ), array( 'd', true ) ),
			array_map( static fn( array $e ): array => array( $e['code'], $e['status'] ), $read )
		);
	}

	/**
	 * Every `new WP_Error()` under `src/`.
	 *
	 * @return list<array{file: string, line: int, code: string, status: bool}>
	 */
	private function errors(): array {
		$errors = array();
		$files  = 0;
		$it     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::REPO . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			++$files;
			$name   = substr( $file->getPathname(), strlen( self::REPO ) + 1 );
			$errors = array_merge( $errors, $this->read( (string) file_get_contents( $file->getPathname() ), $name ) );
		}
		// The recount: the same tree read another way, and the errors
		// counted as text rather than as tokens.
		$paths = $this->walk( self::REPO . '/src' );
		self::assertSame( count( $paths ), $files, 'The scan of src lost a file.' );
		$raw = 0;
		foreach ( $paths as $path ) {
			$raw += preg_match_all( '/new\s+\\\\?WP_Error\s*\(/', (string) file_get_contents( $path ) );
		}
		self::assertSame( $raw, count( $errors ), 'The token scan and a text count disagree on how many errors src builds.' );
		self::assertGreaterThan( 0, count( $errors ), 'The scan of src read nothing.' );
		return $errors;
	}

	/**
	 * Every PHP file under a directory, by scandir().
	 *
	 * @param string $dir The directory.
	 * @return list<string>
	 */
	private function walk( string $dir ): array {
		$paths = array();
		foreach ( scandir( $dir ) ?: array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) ) {
				$paths = array_merge( $paths, $this->walk( $path ) );
			} elseif ( str_ends_with( $name, '.php' ) ) {
				$paths[] = $path;
			}
		}
		return $paths;
	}

	/**
	 * The errors one file builds.
	 *
	 * @param string $source The file's text.
	 * @param string $file   Its path, for the report.
	 * @return list<array{file: string, line: int, code: string, status: bool}>
	 */
	private function read( string $source, string $file ): array {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		$found  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_NEW !== $tokens[ $i ][0] ) {
				continue;
			}
			$j = $i + 1;
			while ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
				++$j;
			}
			if ( ! is_array( $tokens[ $j ] ) || 'WP_Error' !== ltrim( $tokens[ $j ][1], '\\' ) ) {
				continue;
			}
			$line  = $tokens[ $i ][2];
			$depth = 0;
			$args  = array( '' );
			for ( $k = $j + 1; $k < $count; $k++ ) {
				$text = is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
				if ( is_array( $tokens[ $k ] ) && in_array( $tokens[ $k ][0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ), true ) ) {
					continue;
				}
				if ( '(' === $text || '[' === $text ) {
					++$depth;
					if ( 1 === $depth ) {
						continue;
					}
				} elseif ( ')' === $text || ']' === $text ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				} elseif ( ',' === $text && 1 === $depth ) {
					$args[] = '';
					continue;
				}
				$args[ count( $args ) - 1 ] .= $text;
			}
			$found[] = array(
				'file'   => $file,
				'line'   => $line,
				'code'   => trim( $args[0], "'\"" ),
				'status' => isset( $args[2] ) && str_contains( $args[2], "'status'" ),
			);
		}
		return $found;
	}
}
