<?php
/**
 * Two sheets declaring the same class must agree on which one wins.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Tests\Support\CssPalette;
use WaitCast\Tests\Support\CssSelectors;

/**
 * Component-ownership guard (#772), Free Form Certificate's
 * `StylesheetOwnershipTest` under this plugin's prefix.
 *
 * When two sheets declare `.wc-x` **bare** (no ancestor, no second class) and
 * both load on one page, the winner is the order WordPress prints the
 * `<link>` tags in. That order is deterministic only when one sheet names the
 * other as a `wp_enqueue_style()` dependency; without the edge it is the
 * order the hooks happen to run in, and the result is a merge of both rules.
 *
 * The guard fails on a class declared bare in two sheets with no edge between
 * them, in either direction, direct or transitive. The fix is a name of the
 * module's own (#772 renamed the admin's `wc-console-actions` and
 * `wc-printer-actions`, which shared a name with the console's and the
 * issuer's and nothing else), or the edge when the two really are one
 * component (`device.css` is the base `issuer.css` and `panel.css` build on).
 * A pair that cannot coexist goes in `ALLOWED` with the reason, because that
 * impossibility lives in the enqueue gates, which this scan does not read.
 *
 * A copy scoped under each page's root (`.waitcast-console .wc-btn`,
 * `.waitcast-admin .wc-btn`) is not bare and is not counted: the root already
 * says which page it is for.
 *
 * @coversNothing Its subject is the agreement between `assets/css` and the
 * `wp_enqueue_style()` calls under `src/`, not one class.
 */
final class StylesheetOwnershipTest extends TestCase {

	/**
	 * Pairs that stay, because they cannot load on one page.
	 *
	 * Key: `class|sheetA|sheetB`, the sheets in alphabetical order.
	 *
	 * @var array<string, string>
	 */
	private const ALLOWED = array();

	/**
	 * Handle => sheet, and handle => declared dependencies.
	 *
	 * One handle can be enqueued with different lists at different sites;
	 * the lists are unioned, because what matters is whether the edge is
	 * declared anywhere.
	 *
	 * @return array{files: array<string, string>, deps: array<string, list<string>>}
	 */
	private function graph(): array {
		$files = array();
		$deps  = array();

		foreach ( $this->php_sources() as $source ) {
			preg_match_all( "/const\s+([A-Z_][A-Z0-9_]*)\s*=\s*'([^']+)'/", $source, $cm, PREG_SET_ORDER );
			$consts = array();
			foreach ( $cm as $c ) {
				$consts[ $c[1] ] = $c[2];
			}

			$offset = 0;
			while ( 1 === preg_match( '/wp_(?:enqueue|register)_style\s*\(/', $source, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
				$open   = $m[0][1] + strlen( $m[0][0] ) - 1;
				$args   = $this->arguments( $source, $open );
				$offset = $m[0][1] + 1;

				if ( count( $args ) < 2 || 1 !== preg_match( '#css/([a-z0-9-]+)\.css#', $args[1], $sm ) ) {
					continue;
				}

				$handle = null;
				if ( 1 === preg_match( "/^\s*'([^']+)'\s*$/", $args[0], $hm ) ) {
					$handle = $hm[1];
				} elseif ( 1 === preg_match( '/self::([A-Z_][A-Z0-9_]*)/', $args[0], $cn ) ) {
					$handle = $consts[ $cn[1] ] ?? null;
				}
				self::assertNotNull( $handle, 'A stylesheet call whose handle the scan cannot read: ' . trim( $args[0] ) );

				$files[ $handle ] = $sm[1] . '.css';
				$deps[ $handle ]  = $deps[ $handle ] ?? array();
				if ( isset( $args[2] ) ) {
					preg_match_all( "/'([^']+)'/", $args[2], $dm );
					$deps[ $handle ] = array_values( array_unique( array_merge( $deps[ $handle ], $dm[1] ) ) );
				}
			}
		}

		return array(
			'files' => $files,
			'deps'  => $deps,
		);
	}

	/**
	 * A call's top-level arguments, given the index of its `(`.
	 *
	 * @param string $source File contents.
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
					continue;
				}
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$cur  .= $ch;
				continue;
			}
			if ( '(' === $ch ) {
				++$depth;
				if ( 1 === $depth ) {
					continue;
				}
			} elseif ( ')' === $ch ) {
				--$depth;
				if ( 0 === $depth ) {
					$args[] = $cur;
					return $args;
				}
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

	/**
	 * Every `.php` file under `src/`.
	 *
	 * @return list<string>
	 */
	private function php_sources(): array {
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$files[] = (string) file_get_contents( $file->getPathname() );
			}
		}

		return $files;
	}

	/**
	 * Does `$from` reach `$to` through the dependency chain?
	 *
	 * @param string                       $from Source handle.
	 * @param string                       $to   Target handle.
	 * @param array<string, list<string>>  $deps The graph.
	 * @param array<string, bool>          $seen Already visited.
	 */
	private function reaches( string $from, string $to, array $deps, array &$seen ): bool {
		if ( isset( $seen[ $from ] ) ) {
			return false;
		}
		$seen[ $from ] = true;

		foreach ( $deps[ $from ] ?? array() as $dep ) {
			if ( $dep === $to || $this->reaches( $dep, $to, $deps, $seen ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is there an edge between two sheets, in either direction?
	 *
	 * @param string                      $a     Sheet A.
	 * @param string                      $b     Sheet B.
	 * @param array<string, string>       $files Handle => sheet.
	 * @param array<string, list<string>> $deps  The graph.
	 */
	private function linked( string $a, string $b, array $files, array $deps ): bool {
		foreach ( array_keys( $files, $a, true ) as $x ) {
			foreach ( array_keys( $files, $b, true ) as $y ) {
				$seen = array();
				if ( $this->reaches( $x, $y, $deps, $seen ) ) {
					return true;
				}
				$seen = array();
				if ( $this->reaches( $y, $x, $deps, $seen ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Class => the sheets that declare it bare.
	 *
	 * @return array<string, list<string>>
	 */
	private function bare(): array {
		$bare = array();
		foreach ( CssSelectors::sheets() as $path ) {
			foreach ( CssSelectors::of( (string) file_get_contents( $path ) ) as $selector ) {
				$class = CssSelectors::bare_class( $selector );
				if ( null !== $class ) {
					$bare[ $class ][ basename( $path ) ] = true;
				}
			}
		}

		$out = array();
		foreach ( $bare as $class => $sheets ) {
			$names = array_keys( $sheets );
			sort( $names );
			$out[ $class ] = $names;
		}

		return $out;
	}

	/**
	 * (class, sheetA, sheetB) declared bare with no edge.
	 *
	 * @return list<string> Keys of the form `class|sheetA|sheetB`.
	 */
	private function unlinked_pairs(): array {
		$graph = $this->graph();
		$pairs = array();

		foreach ( $this->bare() as $class => $names ) {
			$count = count( $names );
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					if ( ! $this->linked( $names[ $i ], $names[ $j ], $graph['files'], $graph['deps'] ) ) {
						$pairs[] = "{$class}|{$names[ $i ]}|{$names[ $j ]}";
					}
				}
			}
		}

		sort( $pairs );
		return $pairs;
	}

	public function test_no_class_is_declared_bare_in_two_unlinked_sheets(): void {
		$new = array_values( array_diff( $this->unlinked_pairs(), array_keys( self::ALLOWED ) ) );

		self::assertSame(
			array(),
			$new,
			"Class declared bare in two sheets with no dependency edge between them: the winner is enqueue order. Give the component its own name, declare the dependency in `wp_enqueue_style()` when they are one component, or record the pair in ALLOWED with the reason the two never load together:\n" . implode( "\n", $new )
		);
	}

	public function test_an_allowed_pair_that_was_resolved_leaves_the_list(): void {
		self::assertSame( array(), array_values( array_diff( array_keys( self::ALLOWED ), $this->unlinked_pairs() ) ) );
	}

	/**
	 * The graph the scan reads is the one `CssPalette` declares, sheet by
	 * sheet: two readings of the same thing, one from the calls and one
	 * written by hand, so a scan that loses a sheet or an edge fails here.
	 */
	public function test_the_graph_matches_the_declared_sheets(): void {
		$graph = $this->graph();
		$read  = array();
		foreach ( $graph['files'] as $handle => $sheet ) {
			$read[ $sheet ] = array();
			foreach ( $graph['deps'][ $handle ] as $dep ) {
				self::assertArrayHasKey( $dep, $graph['files'], "{$handle} depends on {$dep}, which no call registers." );
				$read[ $sheet ][] = $graph['files'][ $dep ];
			}
			sort( $read[ $sheet ] );
		}
		ksort( $read );

		$declared = CssPalette::SHEETS;
		ksort( $declared );
		self::assertSame( $declared, $read, 'Every sheet has a handle, and its dependencies are the ones `CssPalette::SHEETS` lists.' );

		$on_disk = array_map( 'basename', CssSelectors::sheets() );
		sort( $on_disk );
		self::assertSame( array_keys( $declared ), $on_disk );
	}

	public function test_a_transitive_edge_counts_as_linked(): void {
		$files = array(
			'a' => 'a.css',
			'b' => 'b.css',
			'c' => 'c.css',
			'd' => 'd.css',
		);
		$deps  = array(
			'c' => array( 'b' ),
			'b' => array( 'a' ),
		);

		self::assertTrue( $this->linked( 'a.css', 'c.css', $files, $deps ) );
		self::assertTrue( $this->linked( 'c.css', 'a.css', $files, $deps ) );
		self::assertFalse( $this->linked( 'a.css', 'd.css', $files, $deps ) );
	}

	public function test_only_a_bare_declaration_counts(): void {
		self::assertSame( 'wc-x', CssSelectors::bare_class( '.wc-x' ) );
		self::assertSame( 'wc-x', CssSelectors::bare_class( '.wc-x:hover' ) );
		self::assertSame( 'wc-x', CssSelectors::bare_class( '.wc-x::after' ) );

		self::assertNull( CssSelectors::bare_class( '.wc-y .wc-x' ) );
		self::assertNull( CssSelectors::bare_class( '.wc-x.is-open' ) );
		self::assertNull( CssSelectors::bare_class( 'a.wc-x' ) );
	}

	/**
	 * The scan reads the shared base: `device.css` declares `.wc-btn` bare,
	 * and `issuer.css` builds on it through its dependency.
	 */
	public function test_the_scan_sees_the_shared_base(): void {
		$bare = $this->bare();
		self::assertContains( 'device.css', $bare['wc-btn'] ?? array() );
		self::assertTrue( $this->linked( 'device.css', 'issuer.css', $this->graph()['files'], $this->graph()['deps'] ) );
	}
}
