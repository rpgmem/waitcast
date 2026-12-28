<?php
/**
 * The bands of waits a day keeps, for the median and the 90th percentile.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

/**
 * How many tickets of a day, location and service waited within each band
 * (#740). A mean is a sum over a count, and sums add up across days and
 * services; a percentile does not, so the p90 of a month is not the mean of
 * its days' p90s. Bands of fixed edges do add up, and a percentile read off
 * the summed bands is the same whatever was summed. The tickets themselves
 * leave after {@see \WaitCast\Queue\DailyJob::RETENTION_DAYS}, so the bands
 * are what lets a longer period still have a percentile.
 *
 * The edges are a contract: summing rows counted with other edges would mix
 * bands that do not line up. Each row therefore records the {@see VERSION}
 * that counted it (0 for a row counted before the bands existed), and a
 * percentile is read only where every row that called a ticket carries the
 * current one. Changing the edges means a new version, new columns where the
 * count of bands changes, and the old rows left without a percentile.
 */
final class WaitHistogram {

	/**
	 * The version of {@see EDGES} that counted a row.
	 */
	public const VERSION = 1;

	/**
	 * The upper edge of every band but the last, in seconds: 5, 10, 15, 20,
	 * 30, 45, 60, 90 and 120 minutes. The last band is two hours or more.
	 */
	public const EDGES = array( 300, 600, 900, 1200, 1800, 2700, 3600, 5400, 7200 );

	/**
	 * The column of the version that counted the row.
	 */
	public const VERSION_COLUMN = 'wait_hist';

	/**
	 * The share of the tickets the median and the p90 leave below them.
	 */
	public const MEDIAN = 0.5;
	public const P90    = 0.9;

	/**
	 * The band columns, from the shortest wait to the longest.
	 *
	 * @return list<string>
	 */
	public static function columns(): array {
		return array_map( static fn( int $band ): string => 'wait_h' . $band, range( 0, count( self::EDGES ) ) );
	}

	/**
	 * One SQL count per band, in the order of {@see columns()}, of the
	 * tickets that were called and whose wait falls in the band. The edges
	 * are integers of this class, never input.
	 *
	 * @param string $called A condition true for a ticket that was called.
	 * @param string $wait   The ticket's wait in seconds.
	 * @return list<string>
	 */
	public static function counts( string $called, string $wait ): array {
		$counts = array();
		$lower  = 0;
		foreach ( self::EDGES as $upper ) {
			$counts[] = sprintf( 'SUM(%1$s AND %2$s >= %3$d AND %2$s < %4$d)', $called, $wait, $lower, $upper );
			$lower    = $upper;
		}
		$counts[] = sprintf( 'SUM(%1$s AND %2$s >= %3$d)', $called, $wait, $lower );
		return $counts;
	}

	/**
	 * The wait below which a share of the tickets fall, in whole seconds,
	 * placed in proportion within its band; null when no ticket was counted.
	 * A share that falls in the last band reads as its lower edge, two hours,
	 * since that band has no upper one.
	 *
	 * @param array<int, int> $bands The count of each band, in the order of {@see columns()}.
	 * @param float           $share From 0 to 1.
	 */
	public static function percentile( array $bands, float $share ): ?int {
		$bands = array_values( $bands );
		$total = array_sum( $bands );
		if ( $total <= 0 ) {
			return null;
		}
		$rank  = $share * $total;
		$below = 0;
		$lower = 0;
		foreach ( $bands as $band => $count ) {
			$upper = self::EDGES[ $band ] ?? null;
			if ( $count > 0 && $below + $count >= $rank ) {
				if ( null === $upper ) {
					return $lower;
				}
				return (int) round( $lower + ( $rank - $below ) / $count * ( $upper - $lower ) );
			}
			$below += $count;
			$lower  = $upper ?? $lower;
		}
		return $lower;
	}
}
