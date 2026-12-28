<?php
/**
 * The bands of waits and the percentiles read off them (#740).
 *
 * @package WaitCast\Tests\Unit
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WaitCast\Reports\WaitHistogram;

/**
 * @covers \WaitCast\Reports\WaitHistogram
 */
final class WaitHistogramTest extends TestCase {

	/**
	 * Bands with the given counts and zero elsewhere.
	 *
	 * @param array<int, int> $counts Band => count.
	 * @return list<int>
	 */
	private static function bands( array $counts ): array {
		$bands = array_fill( 0, count( WaitHistogram::columns() ), 0 );
		foreach ( $counts as $band => $count ) {
			$bands[ $band ] = $count;
		}
		return $bands;
	}

	public function test_the_edges_are_the_decided_bands_and_each_has_a_column(): void {
		self::assertSame( array( 5, 10, 15, 20, 30, 45, 60, 90, 120 ), array_map( static fn( int $edge ): int => intdiv( $edge, 60 ), WaitHistogram::EDGES ), 'The bands are a contract: changing them needs a new version.' );
		self::assertSame( 1, WaitHistogram::VERSION );
		self::assertSame( array( 'wait_h0', 'wait_h1', 'wait_h2', 'wait_h3', 'wait_h4', 'wait_h5', 'wait_h6', 'wait_h7', 'wait_h8', 'wait_h9' ), WaitHistogram::columns(), 'One column per band, the last open-ended.' );
	}

	public function test_a_percentile_is_placed_in_proportion_within_its_band(): void {
		// Ten tickets: four under 5 minutes, four between 5 and 10, two between 10 and 15.
		$bands = self::bands( array( 4, 4, 2 ) );
		self::assertSame( 375, WaitHistogram::percentile( $bands, WaitHistogram::MEDIAN ), 'The 5th of 10 is the first of four in 300-600: 300 + 1/4 of 300.' );
		self::assertSame( 750, WaitHistogram::percentile( $bands, WaitHistogram::P90 ), 'The 9th of 10 is the first of two in 600-900: 600 + 1/2 of 300.' );
		self::assertSame( 600, WaitHistogram::percentile( $bands, 0.8 ), 'A rank on an edge reads the edge.' );
		self::assertSame( 600, WaitHistogram::percentile( self::bands( array( 0 => 4, 1 => 4, 9 => 2 ) ), 0.8 ), 'A rank on an edge stays on it, even when the next band with a ticket is far above.' );
	}

	public function test_empty_bands_are_skipped_and_nothing_counted_reads_null(): void {
		self::assertSame( 1500, WaitHistogram::percentile( self::bands( array( 4 => 2 ) ), WaitHistogram::MEDIAN ), 'Two tickets in 20-30 minutes: the median is the middle of that band.' );
		self::assertNull( WaitHistogram::percentile( self::bands( array() ), WaitHistogram::MEDIAN ) );
		self::assertNull( WaitHistogram::percentile( array(), WaitHistogram::P90 ) );
	}

	public function test_a_percentile_in_the_open_band_reads_its_lower_edge(): void {
		self::assertSame( 7200, WaitHistogram::percentile( self::bands( array( 0 => 1, 9 => 9 ) ), WaitHistogram::P90 ), 'Two hours or more has no upper edge, so it reads as two hours.' );
	}

	public function test_summed_bands_give_the_percentile_of_the_union(): void {
		$monday  = self::bands( array( 8, 2 ) );
		$tuesday = self::bands( array( 0, 2, 4, 4 ) );
		$summed  = array_map( static fn( int $a, int $b ): int => $a + $b, $monday, $tuesday );
		self::assertSame( self::bands( array( 8, 4, 4, 4 ) ), $summed );
		self::assertSame( 1050, WaitHistogram::percentile( $summed, WaitHistogram::P90 ), 'The 18th of 20 is the second of four in 900-1200.' );
		self::assertNotSame( ( WaitHistogram::percentile( $monday, WaitHistogram::P90 ) + WaitHistogram::percentile( $tuesday, WaitHistogram::P90 ) ) / 2, WaitHistogram::percentile( $summed, WaitHistogram::P90 ), 'The mean of the days\' p90s is not the p90 of the period.' );
	}

	public function test_each_band_counts_a_called_ticket_from_its_lower_edge_up_to_its_upper_one(): void {
		$counts = WaitHistogram::counts( 'c', 'w' );
		self::assertCount( count( WaitHistogram::columns() ), $counts );
		self::assertSame( 'SUM(c AND w >= 0 AND w < 300)', $counts[0] );
		self::assertSame( 'SUM(c AND w >= 5400 AND w < 7200)', $counts[8] );
		self::assertSame( 'SUM(c AND w >= 7200)', $counts[9] );
	}
}
