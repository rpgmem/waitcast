<?php
/**
 * Transient guard (#703).
 *
 * An attempt limit that reads a transient, adds one and writes it back lets
 * parallel requests pass it together, which is how the issue, booking,
 * lookup and pairing limits leaked until `Security\RateWindow` took them.
 * A transient stays right for a value that is read again, a cached answer,
 * never for a count or a single-use key (Free Form Certificate's
 * "Concurrency and single-use keys" rule). So every transient the plugin
 * writes is listed here with what it holds, both ways: a new one fails until
 * it is listed, and a listed one that no longer exists fails too.
 *
 * It sees presence, never truth: a listed file that later writes a counter
 * passes.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @coversNothing Its subject is every transient the plugin writes, not one class.
 */
final class TransientCounterTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * Files that write a transient, with what it holds.
	 */
	private const ALLOWED = array(
		'src/content/agenda.php'        => 'A cached answer: an agenda source\'s events for a day, and the version a panel last saw.',
		'src/update/github-updater.php' => 'A cached answer: the latest release and its ETag.',
		'src/admin/location-transfer.php' => 'A cached answer: a checked location file waiting for its confirmation, read again on that post and claimed by delete_transient(), never a counter.',
	);

	/**
	 * A line that writes a transient, outside a comment.
	 */
	private const PATTERN = '/^(?!\s*(?:\*|\/\/)).*\bset_(?:site_)?transient\s*\(/m';

	public function test_every_transient_holds_a_cached_answer(): void {
		$found = $this->writers();
		$new   = array_diff( $found, array_keys( self::ALLOWED ) );
		self::assertSame( array(), array_values( $new ), 'A transient that counts or is spent once lets parallel requests pass together; count with Security\RateWindow, or list the file here with what it caches.' );
		$gone = array_diff( array_keys( self::ALLOWED ), $found );
		self::assertSame( array(), array_values( $gone ), 'A listed file no longer writes a transient; take it off the list.' );
	}

	public function test_the_scan_reads_the_source(): void {
		$files = $this->sources();
		self::assertContains( 'src/security/rate-window.php', $files, 'The scan reads src/.' );
		$count = 0;
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::REPO . '/src', RecursiveDirectoryIterator::SKIP_DOTS ) ) as $file ) {
			$count += 'php' === $file->getExtension() ? 1 : 0;
		}
		self::assertSame( $count, count( $files ), 'A second count of src/ agrees with the scan.' );
		self::assertSame( 1, preg_match( self::PATTERN, "\tset_transient( \$key, 1 );" ) );
		self::assertSame( 1, preg_match( self::PATTERN, 'set_site_transient( self::KEY, $v );' ) );
		self::assertSame( 0, preg_match( self::PATTERN, 'get_transient( $key );' ) );
		self::assertSame( 0, preg_match( self::PATTERN, '* set_transient( in a comment' ) );
	}

	/**
	 * The files under src/ that write a transient.
	 *
	 * @return list<string>
	 */
	private function writers(): array {
		$found = array();
		foreach ( $this->sources() as $path ) {
			if ( 1 === preg_match( self::PATTERN, (string) file_get_contents( self::REPO . '/' . $path ) ) ) {
				$found[] = $path;
			}
		}
		return $found;
	}

	/**
	 * Every PHP file under src/, relative to the repository.
	 *
	 * @return list<string>
	 */
	private function sources(): array {
		$files = array();
		$walk  = static function ( string $dir ) use ( &$walk, &$files ): void {
			foreach ( (array) scandir( self::REPO . '/' . $dir ) as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $dir . '/' . $name;
				if ( is_dir( self::REPO . '/' . $path ) ) {
					$walk( $path );
				} elseif ( str_ends_with( $name, '.php' ) ) {
					$files[] = $path;
				}
			}
		};
		$walk( 'src' );
		sort( $files );
		return $files;
	}
}
