<?php
/**
 * One file, one handle; one handle, one declaring class.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Asset-handle guard (#774), Free Form Certificate's
 * `AssetHandleUniquenessTest` under this plugin's prefix.
 *
 * WordPress de-duplicates by handle, never by file, and keeps the first
 * registration of a handle:
 *
 *  - **one file under two handles** loads twice on a page that reaches both,
 *    and a script loaded twice runs twice;
 *  - **one handle declared in two classes** answers with whichever ran first,
 *    so the path and the dependencies written at the second site are
 *    ignored in silence. The voice had that shape: the panel declared it
 *    after the panel script, the Settings screen without it, and a test
 *    that loaded both read the panel's on the Settings screen (#643).
 *
 * A script more than one screen uses is declared once, by the class that
 * owns it (`Format::registerScript()`, `Voice::registerScripts()`,
 * `Toggle::registerScript()`), and every screen enqueues it by its handle.
 *
 * A declaration is a `wp_enqueue_*()` or `wp_register_*()` call that names a
 * file; a call with a handle only enqueues what is declared elsewhere. A call
 * whose handle the scan cannot read fails rather than being skipped.
 *
 * @coversNothing Its subject is the asset calls under `src/`, not one class.
 */
final class AssetHandleUniquenessTest extends TestCase {

	private const CALL = '/\bwp_(?:enqueue|register)_(script|style)\s*\(/';

	/**
	 * The calls that build their handle at run time, `path|handle expression`
	 * => why. Each names a file that is not the plugin's, so neither rule
	 * can collide with it; an entry no call matches fails.
	 */
	private const RUNTIME = array(
		'src/panel/layouts.php|self::STYLE_PREFIX . $id' => 'a layout\'s own stylesheet (#777): the address is the extension\'s, one handle per layout id, which the layout filter keeps unique',
	);

	/**
	 * The RUNTIME entries the scan met.
	 *
	 * @var array<string, true>
	 */
	private array $met = array();

	/**
	 * Every `.php` file under `src/`, relative path => contents.
	 *
	 * @return array<string, string>
	 */
	private function sources(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
		ksort( $files );
		return $files;
	}

	/**
	 * Class short name => its string constants, across `src/`.
	 *
	 * @param array<string, string> $sources The sources.
	 * @return array<string, array<string, string>>
	 */
	private function constants( array $sources ): array {
		$out = array();
		foreach ( $sources as $source ) {
			$source = $this->code( $source );
			if ( 1 !== preg_match( '/\b(?:final\s+|abstract\s+)?class\s+(\w+)/', $source, $cm ) ) {
				continue;
			}
			preg_match_all( "/const\s+([A-Z_][A-Z0-9_]*)\s*=\s*'([^']+)'/", $source, $m, PREG_SET_ORDER );
			foreach ( $m as $c ) {
				$out[ $cm[1] ][ $c[1] ] = $c[2];
			}
		}
		return $out;
	}

	/**
	 * Every asset call: kind, handle, the file it names ('' for none) and
	 * where it is.
	 *
	 * @return list<array{kind: string, handle: string, file: string, at: string}>
	 */
	private function calls(): array {
		$sources = $this->sources();
		$consts  = $this->constants( $sources );
		$calls   = array();

		foreach ( $sources as $path => $source ) {
			$code  = $this->code( $source );
			$own   = 1 === preg_match( '/\b(?:final\s+|abstract\s+)?class\s+(\w+)/', $code, $cm ) ? $cm[1] : '';
			$count = preg_match_all( self::CALL, $code, $m, PREG_OFFSET_CAPTURE );
			for ( $i = 0; $i < $count; $i++ ) {
				$open = $m[0][ $i ][1] + strlen( $m[0][ $i ][0] ) - 1;
				$args = $this->arguments( $code, $open );
				$raw  = trim( $args[0] ?? '' );

				$handle = null;
				if ( 1 === preg_match( "/^'([^']+)'$/", $raw, $hm ) ) {
					$handle = $hm[1];
				} elseif ( 1 === preg_match( '/^(self|\w+)::([A-Z_][A-Z0-9_]*)$/', $raw, $hm ) ) {
					$handle = $consts[ 'self' === $hm[1] ? $own : $hm[1] ][ $hm[2] ] ?? null;
				}
				if ( null === $handle && isset( self::RUNTIME[ $path . '|' . $raw ] ) ) {
					$this->met[ $path . '|' . $raw ] = true;
					$handle                          = 'runtime:' . $raw;
				}
				self::assertNotNull( $handle, "{$path}: an asset call whose handle the scan cannot read: {$raw}" );

				$file = '';
				if ( isset( $args[1] ) && 1 === preg_match( "/'((?:js|css|libs)\/[^']+)'/", $args[1], $fm ) ) {
					$file = $m[1][ $i ][0] . ':' . $fm[1];
				}

				$calls[] = array(
					'kind'   => $m[1][ $i ][0],
					'handle' => $handle,
					'file'   => $file,
					'at'     => $path,
				);
			}
		}

		return $calls;
	}

	/**
	 * A file's code without its comments, the offsets kept close enough for
	 * the argument reader.
	 *
	 * @param string $source PHP source.
	 */
	private function code( string $source ): string {
		$out = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) ) {
				$out .= in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : $token[1];
			} else {
				$out .= $token;
			}
		}
		return $out;
	}

	/**
	 * A call's top-level arguments, given the index of its `(`.
	 *
	 * @param string $source Code.
	 * @param int    $open   Index of the opening parenthesis.
	 * @return list<string>
	 */
	private function arguments( string $source, int $open ): array {
		$args  = array();
		$cur   = '';
		$depth = 0;
		$quote = '';
		$len   = strlen( $source );

		for ( $i = $open; $i < $len; $i++ ) {
			$ch = $source[ $i ];
			if ( '' !== $quote ) {
				$cur .= $ch;
				if ( '\\' === $ch && $i + 1 < $len ) {
					$cur .= $source[ ++$i ];
				} elseif ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$cur  .= $ch;
				continue;
			}
			if ( '(' === $ch && 0 === $depth++ ) {
				continue;
			}
			if ( ')' === $ch && 0 === --$depth ) {
				$args[] = $cur;
				return $args;
			}
			if ( ',' === $ch && 1 === $depth ) {
				$args[] = $cur;
				$cur    = '';
				continue;
			}
			$cur .= $ch;
		}

		return $args;
	}

	public function test_one_file_has_one_handle(): void {
		$handles = array();
		foreach ( $this->calls() as $call ) {
			if ( '' !== $call['file'] ) {
				$handles[ $call['file'] ][ $call['handle'] ] = true;
			}
		}

		$twice = array();
		foreach ( $handles as $file => $names ) {
			if ( count( $names ) > 1 ) {
				$twice[] = "{$file}: " . implode( ', ', array_keys( $names ) );
			}
		}

		self::assertSame( array(), $twice, "A file declared under two handles loads twice on a page that reaches both:\n" . implode( "\n", $twice ) );
	}

	public function test_one_handle_is_declared_in_one_class(): void {
		$sites = array();
		foreach ( $this->calls() as $call ) {
			if ( '' !== $call['file'] ) {
				$sites[ $call['kind'] . ':' . $call['handle'] ][ $call['at'] ] = true;
			}
		}

		$shared = array();
		foreach ( $sites as $handle => $files ) {
			if ( count( $files ) > 1 ) {
				$shared[] = "{$handle}: " . implode( ', ', array_keys( $files ) );
			}
		}

		self::assertSame(
			array(),
			$shared,
			"A handle declared in two classes answers with whichever registers first. Declare it once in the class that owns it (a `registerScript()` beside its handle constant) and enqueue it by handle elsewhere:\n" . implode( "\n", $shared )
		);
	}

	public function test_every_runtime_handle_is_still_built(): void {
		$this->calls();
		self::assertSame( array_keys( self::RUNTIME ), array_keys( $this->met ), 'A RUNTIME entry no call matches: drop it.' );
	}

	/**
	 * The scan read every call there is: its count equals a second reading,
	 * a plain count over the comment-free code of every file.
	 */
	public function test_the_scan_reads_every_call(): void {
		$recount = 0;
		foreach ( array_keys( $this->sources() ) as $path ) {
			$recount += (int) preg_match_all( self::CALL, php_strip_whitespace( dirname( __DIR__, 2 ) . '/' . $path ) );
		}

		self::assertGreaterThan( 0, $recount );
		self::assertCount( $recount, $this->calls() );
	}

	/**
	 * The shapes the scan must resolve: a literal, `self::` and another
	 * class's constant, and a declaration that is not under `assets/`.
	 */
	public function test_the_scan_resolves_each_shape(): void {
		$declared = array();
		foreach ( $this->calls() as $call ) {
			if ( '' !== $call['file'] ) {
				$declared[ $call['handle'] ] = $call['at'];
			}
		}

		self::assertSame( 'src/panel/voice.php', $declared['waitcast-panel-voice'] ?? null, 'self:: resolved' );
		self::assertSame( 'src/admin/toggle.php', $declared['waitcast-admin-toggle'] ?? null );
		self::assertSame( 'src/follow/qr.php', $declared['waitcast-qrcodegen'] ?? null, 'a vendored bundle under libs/' );
		self::assertSame( 'src/devices/device-page.php', $declared['waitcast-panel'] ?? null, 'a literal' );

		$enqueued = array_column(
			array_filter( $this->calls(), static fn ( array $call ): bool => '' === $call['file'] ),
			'handle'
		);
		self::assertContains( 'waitcast-alert-tones', $enqueued, 'Voice::TONES, another class\'s constant, enqueued by handle' );
	}
}
