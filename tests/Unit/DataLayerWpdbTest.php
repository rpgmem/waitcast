<?php
/**
 * Direct `$wpdb` use outside the data layer only shrinks (#784).
 *
 * The data layer is `src/model/` and `src/database/`: the repositories and the
 * schema and its migrations. A service that sends its own SQL mixes the rule
 * with the storage and is testable only through a `$wpdb` double. Some do it
 * for a reason, and nothing stopped the rest from spreading, so every file
 * under `src/` outside the data layer that uses `$wpdb` is listed in
 * `REGISTER` with why it stays, compared exactly both ways: a new one fails,
 * and one that stopped asks to be removed. Ported from Free Form
 * Certificate's `DataLayerWpdbTest`.
 *
 * EVERY ENTRY SAYS WHY IT STAYS, opening with one of the kinds in `KINDS`, so
 * the register reads as a list of decisions rather than a list of debt. A new
 * query belongs in the module's repository under `src/model/`.
 *
 * A use is the `$wpdb` variable followed by `->` in code, interpolation
 * included, so a comment or a single-quoted string that names it is not one;
 * a canary pins both sides. It sees presence, never truth: a listed file that
 * later reaches a second table passes.
 *
 * SELF-CHECK: the register is non-empty and compared exactly, so a scan that
 * reads half the tree loses entries and fails; an independent recount over
 * `scandir()` must find the same PHP files the iterator read.
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @coversNothing Its subject is every file under src/, not one class.
 */
final class DataLayerWpdbTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/** The directories that are the data layer. */
	private const DATA_LAYER = array( 'src/model/', 'src/database/' );

	/**
	 * Why a file outside the data layer may still use `$wpdb`, by kind.
	 *
	 * @var array<string, string>
	 */
	public const KINDS = array(
		'table-owner'     => 'the class is the only reader and writer of its module\'s table, so a repository beside it would only forward',
		'cross-table'     => 'one operation reads or writes several tables at once (a join, a sweep, a consolidation), which no single repository owns',
		'wordpress-table' => 'a WordPress core table, or its meta keys, with no API for the job',
	);

	/**
	 * Files outside the data layer that use `$wpdb`, with why each stays.
	 */
	private const REGISTER = array(
		'src/access/records.php'           => 'table-owner: the access log owns its entries and visitors tables, and nothing else writes them.',
		'src/console/pauses.php'           => 'table-owner: the desk pauses table is written and read only by this class.',
		'src/content/subtitles.php'        => 'wordpress-table: joins posts and postmeta to find an attachment by mime type and meta value in one indexed query.',
		'src/follow/survey.php'            => 'table-owner: the survey ratings table is written and read only by this class.',
		'src/push/ticket-alerts.php'       => 'cross-table: joins the push alerts to the tickets they follow, in one statement.',
		'src/queue/absent-tickets.php'     => 'table-owner: reads tickets by an absence state no repository query covers, on the queue module\'s own table.',
		'src/queue/daily-job.php'          => 'cross-table: the daily reset sweeps the sequences and the tickets together.',
		'src/queue/estimate.php'           => 'table-owner: reads the daily statistics row the estimate is built from, on the queue module\'s own table.',
		'src/queue/ticket-figures.php'     => 'cross-table: aggregates tickets by service, joining the services table.',
		'src/queue/ticket-notices.php'     => 'table-owner: claims a ticket notice with a conditional UPDATE, on the queue module\'s own table.',
		'src/queue/ticket-search.php'      => 'table-owner: the paged ticket search and its count, on the queue module\'s own table.',
		'src/queue/tickets.php'            => 'table-owner: the ticket lifecycle claims rows with conditional UPDATEs, on the queue module\'s own table.',
		'src/reports/consolidation.php'    => 'cross-table: consolidates the day\'s tickets into every statistics table.',
		'src/reports/figure-retention.php' => 'cross-table: deletes expired rows from every statistics table in batches.',
		'src/reports/plays.php'            => 'table-owner: the media plays table is written and read only by this class.',
		'src/reports/report.php'           => 'cross-table: a report reads several statistics tables and the tickets together.',
		'src/security/rate-window.php'     => 'table-owner: the rate windows table is a single-statement counter only this class touches.',
	);

	/**
	 * Whether a source uses `$wpdb` in code.
	 *
	 * @param string $source PHP source.
	 * @return bool
	 */
	public static function uses_wpdb( string $source ): bool {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_VARIABLE !== $tokens[ $i ][0] || '$wpdb' !== $tokens[ $i ][1] ) {
				continue;
			}
			$next = $i + 1;
			while ( $next < $count && is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) {
				++$next;
			}
			if ( $next < $count && is_array( $tokens[ $next ] ) && T_OBJECT_OPERATOR === $tokens[ $next ][0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every PHP file under `src/`, repository-relative, sorted.
	 *
	 * @return list<string>
	 */
	private static function sources(): array {
		$root  = realpath( self::REPO );
		$found = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', RecursiveDirectoryIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}
		sort( $found );
		return $found;
	}

	/**
	 * Files outside the data layer that use `$wpdb`.
	 *
	 * @return list<string>
	 */
	public static function outside_users(): array {
		$found = array();
		foreach ( self::sources() as $relative ) {
			foreach ( self::DATA_LAYER as $dir ) {
				if ( 0 === strpos( $relative, $dir ) ) {
					continue 2;
				}
			}
			if ( self::uses_wpdb( (string) file_get_contents( self::REPO . '/' . $relative ) ) ) {
				$found[] = $relative;
			}
		}
		return $found;
	}

	/**
	 * Whether a reason opens with a known kind and says something after it.
	 *
	 * @param string $reason The register's reason.
	 * @return bool
	 */
	public static function is_reason( string $reason ): bool {
		if ( 1 !== preg_match( '/^([a-z-]+): (.+)$/', $reason, $m ) ) {
			return false;
		}
		return isset( self::KINDS[ $m[1] ] ) && strlen( trim( $m[2] ) ) >= 15;
	}

	public function test_no_new_file_outside_the_data_layer_uses_wpdb(): void {
		$current = self::outside_users();
		$listed  = array_keys( self::REGISTER );

		$this->assertSame(
			array(),
			array_values( array_diff( $current, $listed ) ),
			"A file outside the data layer now uses \$wpdb:\n  " . implode( "\n  ", array_diff( $current, $listed ) )
			. "\nMove the query to the module's repository under src/model/, or list it with one of the kinds."
		);
		$this->assertSame(
			array(),
			array_values( array_diff( $listed, $current ) ),
			"A file no longer uses \$wpdb (or moved into the data layer); remove it from REGISTER:\n  "
			. implode( "\n  ", array_diff( $listed, $current ) )
		);
	}

	public function test_every_entry_says_why_it_stays(): void {
		$this->assertNotEmpty( self::REGISTER );
		$bad = array();
		foreach ( self::REGISTER as $path => $reason ) {
			if ( ! self::is_reason( $reason ) ) {
				$bad[] = $path;
			}
		}
		$this->assertSame(
			array(),
			$bad,
			'These entries have no reason of a known kind (' . implode( ', ', array_keys( self::KINDS ) ) . "):\n  " . implode( "\n  ", $bad )
		);
	}

	public function test_a_reason_opens_with_a_known_kind(): void {
		$this->assertTrue( self::is_reason( 'cross-table: one join across the tickets and the services.' ) );
		$this->assertFalse( self::is_reason( 'debt: to be moved later, nobody knows when.' ), 'An unknown kind is not a reason.' );
		$this->assertFalse( self::is_reason( 'table-owner: ok' ), 'A kind needs a sentence after it.' );
		$this->assertFalse( self::is_reason( 'The query reads the posts table by meta.' ), 'A sentence needs its kind.' );
	}

	public function test_a_use_is_the_variable_followed_by_an_arrow_in_code(): void {
		$this->assertTrue( self::uses_wpdb( '<?php $wpdb->get_var( "x" );' ) );
		$this->assertTrue( self::uses_wpdb( "<?php \$wpdb\n\t->query( 'COMMIT' );" ) );
		$this->assertFalse( self::uses_wpdb( '<?php // $wpdb->query() runs elsewhere.' ) );
		$this->assertFalse( self::uses_wpdb( '<?php /** Uses {@see $wpdb->prepare()}. */ $x = 1;' ) );
		$this->assertFalse( self::uses_wpdb( "<?php \$sql = '\$wpdb->prefix is a literal here';" ) );
		$this->assertTrue( self::uses_wpdb( '<?php $table = "{$wpdb->prefix}wc_x";' ), 'Interpolation reads the connection, so it counts.' );
		$this->assertFalse( self::uses_wpdb( '<?php global $wpdb; $db = $wpdb;' ), 'Holding the connection is not using it here.' );
	}

	/**
	 * The iterator and a `scandir()` walk find the same files.
	 */
	public function test_the_scan_reads_every_source_file(): void {
		$recount = array();
		$walk    = static function ( string $dir ) use ( &$walk, &$recount ): void {
			foreach ( scandir( self::REPO . '/' . $dir ) as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( is_dir( self::REPO . '/' . $path ) ) {
					$walk( $path );
				} elseif ( '.php' === substr( $entry, -4 ) ) {
					$recount[] = $path;
				}
			}
		};
		$walk( 'src' );
		sort( $recount );

		$this->assertGreaterThan( 0, count( $recount ) );
		$this->assertSame( $recount, self::sources() );
	}
}
