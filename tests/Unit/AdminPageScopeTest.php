<?php
/**
 * Every admin screen the plugin draws says so in its markup.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The page-scope anchor (#771), Free Form Certificate's `AdminPageScopeTest`
 * under this plugin's prefix.
 *
 * Every management screen is a section of one page, so one `div.wrap` serves
 * them all (`templates/admin/menu.php`), and `admin.css` reaches every one.
 * The wrap carries two classes:
 *
 *  - **`wc-admin-page`**: every screen of ours, the anchor for a rule that
 *    holds on all of them;
 *  - **`wc-page-<section>`**: the open section, tab included, the anchor for
 *    a rule that belongs to one screen.
 *
 * Where Free Form Certificate freezes a map of screen classes, the section
 * here is a run-time value, so this guard reads the shape of the markup and
 * `MenuTest` renders every section and finds its class.
 *
 * It proves the anchor is in the markup, never that a rule reads it.
 *
 * @coversNothing Its subject is the admin markup, not one class.
 */
final class AdminPageScopeTest extends TestCase {

	/**
	 * The generic class, on every admin screen of ours.
	 */
	private const GENERIC = 'wc-admin-page';

	/**
	 * The screen class, as the wrap prints it.
	 */
	private const SCREEN = 'wc-page-<?php echo esc_attr( $section ); ?>';

	/**
	 * Directories scanned, relative to the repository root.
	 *
	 * @var list<string>
	 */
	private const ROOTS = array( 'src', 'templates' );

	/**
	 * Every `class="wrap…"` emitted, with its file and line.
	 *
	 * @return list<array{file: string, line: int, classes: string}>
	 */
	private function wraps(): array {
		$root  = dirname( __DIR__, 2 );
		$found = array();

		foreach ( self::ROOTS as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( "{$root}/{$dir}", \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
					continue;
				}
				$rel = substr( $file->getPathname(), strlen( $root ) + 1 );
				foreach ( explode( "\n", (string) file_get_contents( $file->getPathname() ) ) as $i => $line ) {
					if ( 1 === preg_match( '/class="(wrap(?:\s[^"]*)?)"/', $line, $m ) ) {
						$found[] = array(
							'file'    => $rel,
							'line'    => $i + 1,
							'classes' => $m[1],
						);
					}
				}
			}
		}

		return $found;
	}

	/**
	 * The scan must not pass by being empty: it finds the one wrap there is.
	 *
	 * With a single wrap in the plugin, the member it can least afford to
	 * miss is that one; when the page moves, this asks to be re-pointed.
	 */
	public function test_the_scan_finds_the_admin_page(): void {
		self::assertContains(
			'templates/admin/menu.php',
			array_column( $this->wraps(), 'file' ),
			'The `class="wrap"` scan collapsed. An empty result is not "clean".'
		);
	}

	/**
	 * Every `div.wrap` carries the generic anchor and the open section's.
	 */
	public function test_every_admin_wrap_declares_its_page_scope(): void {
		$missing = array();

		foreach ( $this->wraps() as $wrap ) {
			$where   = "{$wrap['file']}:{$wrap['line']}";
			$classes = preg_split( '/\s+/', $wrap['classes'] );
			$classes = false === $classes ? array() : $classes;

			if ( ! in_array( self::GENERIC, $classes, true ) ) {
				$missing[] = "{$where}: missing `" . self::GENERIC . '`.';
			}
			if ( 1 !== substr_count( $wrap['classes'], self::SCREEN ) ) {
				$missing[] = "{$where}: expected the screen class `" . self::SCREEN . '` once.';
			}
		}

		self::assertSame(
			array(),
			$missing,
			"Admin screen with no page-scope anchor. Print `wc-admin-page wc-page-<section>` on the `div.wrap`:\n" . implode( "\n", $missing )
		);
	}
}
