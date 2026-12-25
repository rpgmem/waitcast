<?php
/**
 * Once-mark guard (#709).
 *
 * A ticket carries flags that say something was sent once: `near_sent` for
 * the "near" push (#68), `noshow_sent` for a booking's no-show report (#488),
 * and `near_sent` / `called_sent` on the follow page's push alerts (#746).
 * Setting one is the claim that decides who sends, so it has to be decided in
 * one statement: the write names the flag `= 0` in its condition, and the
 * caller acts only when the write changed a row (Free Form Certificate's
 * "Concurrency and single-use keys" rule). A mark written without that
 * condition still reads 0 affected rows on MySQL's default connection, which
 * is how `markNoShowSent()` looked right while its caller ignored the answer
 * and two overlapping daily runs could both tell the source.
 *
 * So every write under `src/` that sets a `*_sent` column to 1 names that
 * column `= 0` in the same write, and returns a comparison of what it changed.
 * Its self-check finds a write for every `*_sent` column the schema declares,
 * so a scan that reads nothing fails.
 *
 * It sees presence, never truth: a write that passes can still have a caller
 * that ignores the answer; the functional tests prove the callers.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @coversNothing Its subject is every once-mark the plugin writes, not one class.
 */
final class OnceMarkTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	public function test_every_once_mark_is_a_claim(): void {
		$problems = array();
		foreach ( $this->marks() as $mark ) {
			$problems = array_merge( $problems, $this->problems( $mark ) );
		}
		self::assertSame( array(), $problems, 'A once-mark is a claim: name the flag = 0 in the write, and act only on a write that changed a row.' );
	}

	public function test_the_scan_finds_a_write_for_every_flag_the_schema_declares(): void {
		preg_match_all( '/^\s*(\w+_sent)\s+tinyint/m', (string) file_get_contents( self::REPO . '/src/database/schema.php' ), $declared );
		$flags = array_values( array_unique( $declared[1] ) );
		self::assertNotSame( array(), $flags, 'The schema declares once-marks.' );

		$found = array_values( array_unique( array_column( $this->marks(), 'flag' ) ) );
		sort( $flags );
		sort( $found );
		self::assertSame( $flags, $found, 'Every once-mark the schema declares is written somewhere the scan reads, and nothing else.' );
	}

	public function test_the_checks_tell_a_claim_from_a_blind_write(): void {
		$claim = array(
			'path'   => 'x.php',
			'flag'   => 'near_sent',
			'call'   => "\$wpdb->update( t, array( 'near_sent' => 1 ), array( 'id' => \$id, 'near_sent' => 0 ) )",
			'before' => "\n\t\treturn 1 === ",
		);
		self::assertSame( array(), $this->problems( $claim ) );

		$blind = array( 'call' => "\$wpdb->update( t, array( 'near_sent' => 1 ), array( 'id' => \$id ) )" ) + $claim;
		self::assertCount( 1, $this->problems( $blind ) );

		$ignored = array( 'before' => "\n\t\t" ) + $claim;
		self::assertCount( 1, $this->problems( $ignored ) );

		$sql = array(
			'call'   => "\"UPDATE %i SET noshow_sent = 1 WHERE day = %s AND noshow_sent = 0\"",
			'flag'   => 'noshow_sent',
			'before' => "\n\t\treturn 0 < (int) \$wpdb->query( \$wpdb->prepare( ",
		) + $claim;
		self::assertSame( array(), $this->problems( $sql ) );
	}

	/**
	 * What is wrong with one mark.
	 *
	 * @param array{path: string, flag: string, call: string, before: string} $mark The mark.
	 * @return list<string>
	 */
	private function problems( array $mark ): array {
		$problems = array();
		$flag     = preg_quote( $mark['flag'], '/' );
		if ( 1 !== preg_match( "/'" . $flag . "'\s*=>\s*0\b|\b" . $flag . '\s*=\s*0\b/', $mark['call'] ) ) {
			$problems[] = $mark['path'] . ': ' . $mark['flag'] . ' is set without ' . $mark['flag'] . ' = 0 in its condition.';
		}
		if ( 1 !== preg_match( '/\breturn\b[^;]*(?:===|!==|<|>)/', $mark['before'] ) ) {
			$problems[] = $mark['path'] . ': the write that sets ' . $mark['flag'] . ' does not return whether it changed a row.';
		}
		return $problems;
	}

	/**
	 * Every write under src/ that sets a `*_sent` column to 1: an `update()`
	 * whose data sets it, or an SQL string that sets it.
	 *
	 * @return list<array{path: string, flag: string, call: string, before: string}>
	 */
	private function marks(): array {
		$marks = array();
		foreach ( $this->sources() as $path ) {
			$code = (string) file_get_contents( self::REPO . '/' . $path );
			$at   = 0;
			while ( false !== ( $start = strpos( $code, '$wpdb->update(', $at ) ) ) {
				$call = $this->call( $code, $start );
				$at   = $start + strlen( $call );
				if ( preg_match_all( "/'(\w+_sent)'\s*=>\s*1\b/", $call, $set ) ) {
					foreach ( $set[1] as $flag ) {
						$marks[] = $this->mark( $path, $flag, $call, $code, $start );
					}
				}
			}
			preg_match_all( '/"[^"]*\bSET\b[^"]*?\b(\w+_sent)\s*=\s*1\b[^"]*"/i', $code, $sql, PREG_OFFSET_CAPTURE );
			foreach ( $sql[0] as $i => $match ) {
				$marks[] = $this->mark( $path, $sql[1][ $i ][0], $match[0], $code, $match[1] );
			}
		}
		return $marks;
	}

	/**
	 * One mark, with the statement text before it.
	 *
	 * @param string $path  The file.
	 * @param string $flag  The column.
	 * @param string $call  The write.
	 * @param string $code  The file's code.
	 * @param int    $start Where the write starts.
	 * @return array{path: string, flag: string, call: string, before: string}
	 */
	private function mark( string $path, string $flag, string $call, string $code, int $start ): array {
		$head  = substr( $code, 0, $start );
		$begin = max( (int) strrpos( $head, ';' ), (int) strrpos( $head, '{' ), (int) strrpos( $head, '}' ) );
		return array(
			'path'   => $path,
			'flag'   => $flag,
			'call'   => $call,
			'before' => substr( $head, $begin + 1 ),
		);
	}

	/**
	 * The text of a call, from its name to its closing parenthesis.
	 *
	 * @param string $code  The file's code.
	 * @param int    $start Where the call's name starts.
	 */
	private function call( string $code, int $start ): string {
		$depth = 0;
		$len   = strlen( $code );
		for ( $i = strpos( $code, '(', $start ); $i < $len; $i++ ) {
			$depth += '(' === $code[ $i ] ? 1 : ( ')' === $code[ $i ] ? -1 : 0 );
			if ( 0 === $depth ) {
				return substr( $code, $start, $i - $start + 1 );
			}
		}
		return substr( $code, $start );
	}

	/**
	 * The PHP files under src/, relative to the repository.
	 *
	 * @return list<string>
	 */
	private function sources(): array {
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::REPO . '/src', RecursiveDirectoryIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = 'src/' . substr( str_replace( '\\', '/', $file->getPathname() ), strlen( self::REPO . '/src/' ) );
			}
		}
		sort( $files );
		return $files;
	}
}
