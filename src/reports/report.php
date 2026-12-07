<?php
/**
 * The consolidated figures.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Database\Schema;

/**
 * Reads `waitcast_daily_stats`, which {@see \WaitCast\Queue\DailyJob} fills
 * once a day is closed (#42): counts and seconds per day, location and
 * service, and never a name.
 *
 * A filter is checked here, whatever sent it: a period of
 * {@see MAX_DAYS} at most, ending yesterday by default, one location and one
 * service or none, and one of the {@see GROUPS}. The means are weighted, the
 * summed seconds over the summed count, never a mean of the days' means. A
 * location or a service deleted since keeps its rows, named by its id.
 *
 * @phpstan-type Filter array{from: string, to: string, location: int, service: int, group: string}
 * @phpstan-type Row array{day: string, location_id: int, location: string, service_id: int, service: string, issued: int, served: int, absent: int, unattended: int, wait: int|null, service_time: int|null}
 * @phpstan-type Totals array{issued: int, served: int, absent: int, unattended: int, wait: int|null, service_time: int|null}
 */
final class Report {

	/**
	 * The longest period one report reads.
	 */
	public const MAX_DAYS = 366;

	/**
	 * The default period, in days, ending yesterday.
	 */
	public const DEFAULT_DAYS = 30;

	public const GROUP_DAY     = 'day';
	public const GROUP_SERVICE = 'service';
	public const GROUP_BOTH    = 'both';
	public const GROUPS        = array( self::GROUP_DAY, self::GROUP_SERVICE, self::GROUP_BOTH );

	/**
	 * A filter from untrusted input: a date that is not a real `Y-m-d` takes
	 * its default, the period is put in order and cut to {@see MAX_DAYS}
	 * from its end, and an unknown grouping is by day.
	 *
	 * @param array<string, mixed> $input The request's values.
	 * @param int                  $now   The moment, Unix UTC seconds.
	 * @return Filter
	 */
	public static function filter( array $input, int $now ): array {
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$to    = self::date( $input['to'] ?? null ) ?? $today->sub( new DateInterval( 'P1D' ) );
		$from  = self::date( $input['from'] ?? null ) ?? $to->sub( new DateInterval( 'P' . ( self::DEFAULT_DAYS - 1 ) . 'D' ) );
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$earliest = $to->sub( new DateInterval( 'P' . ( self::MAX_DAYS - 1 ) . 'D' ) );
		if ( $from < $earliest ) {
			$from = $earliest;
		}
		$group = is_string( $input['group'] ?? null ) && in_array( $input['group'], self::GROUPS, true ) ? $input['group'] : self::GROUP_DAY;
		return array(
			'from'     => $from->format( 'Y-m-d' ),
			'to'       => $to->format( 'Y-m-d' ),
			'location' => self::id( $input['location'] ?? null ),
			'service'  => self::id( $input['service'] ?? null ),
			'group'    => $group,
		);
	}

	/**
	 * The rows of a filter, in order of day, location and service. Grouped by
	 * service, `day` is empty; grouped by day, `service_id` is 0 and
	 * `service` empty.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<Row>
	 */
	public static function rows( array $filter ): array {
		$by_day     = self::GROUP_SERVICE !== $filter['group'];
		$by_service = self::GROUP_DAY !== $filter['group'];
		$columns    = array_merge( $by_day ? array( 's.day' ) : array(), array( 's.location_id' ), $by_service ? array( 's.service_id' ) : array() );
		$select     = array(
			$by_day ? 's.day' : "'' AS day",
			's.location_id',
			"COALESCE(l.name, '') AS location",
			$by_service ? 's.service_id' : '0 AS service_id',
			$by_service ? "COALESCE(v.name, '') AS service" : "'' AS service",
		);

		$rows = array();
		foreach ( self::query( $filter, $select, $columns ) as $row ) {
			$rows[] = array_merge(
				array(
					'day'         => (string) $row['day'],
					'location_id' => (int) $row['location_id'],
					'location'    => (string) $row['location'],
					'service_id'  => (int) $row['service_id'],
					'service'     => (string) $row['service'],
				),
				self::figures( $row )
			);
		}
		return $rows;
	}

	/**
	 * The filter's figures summed over every row.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return Totals
	 */
	public static function totals( array $filter ): array {
		$found = self::query( $filter, array(), array() );
		return self::figures( $found[0] ?? array() );
	}

	/**
	 * A weighted mean in whole seconds, or null when nothing was measured.
	 *
	 * @param int $seconds The summed seconds.
	 * @param int $count   How many were summed.
	 */
	public static function mean( int $seconds, int $count ): ?int {
		return $count > 0 ? (int) round( $seconds / $count ) : null;
	}

	/**
	 * Run the filter's query with the given leading columns and grouping.
	 *
	 * @param array<string, mixed> $filter  A filter from {@see filter()}.
	 * @param array<int, string>   $select  Leading columns, fixed by the caller.
	 * @param array<int, string>   $columns Grouping and order, fixed by the caller.
	 * @phpstan-param Filter $filter
	 * @phpstan-param list<string> $select
	 * @phpstan-param list<string> $columns
	 * @return list<array<string, mixed>>
	 */
	private static function query( array $filter, array $select, array $columns ): array {
		global $wpdb;
		$sums  = array( 'issued', 'served', 'absent', 'unattended', 'wait_seconds', 'wait_count', 'service_seconds', 'service_count' );
		$where = 's.day BETWEEN %s AND %s';
		$args  = array( Schema::table( Schema::DAILY_STATS ), Schema::table( Schema::LOCATIONS ), Schema::table( Schema::SERVICES ), $filter['from'], $filter['to'] );
		if ( $filter['location'] > 0 ) {
			$where .= ' AND s.location_id = %d';
			$args[] = $filter['location'];
		}
		if ( $filter['service'] > 0 ) {
			$where .= ' AND s.service_id = %d';
			$args[] = $filter['service'];
		}
		foreach ( $sums as $sum ) {
			$select[] = 'COALESCE(SUM(s.' . $sum . '), 0) AS ' . $sum;
		}
		$sql = 'SELECT ' . implode( ', ', $select ) . ' FROM %i s LEFT JOIN %i l ON l.id = s.location_id LEFT JOIN %i v ON v.id = s.service_id WHERE ' . $where;
		if ( array() !== $columns ) {
			$sql .= ' GROUP BY ' . implode( ', ', $columns ) . ' ORDER BY ' . implode( ', ', $columns );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, read once per screen; the SQL is built from fixed pieces here and in rows(), and every value is a placeholder.
		$found = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $found ) ? array_values( $found ) : array();
	}

	/**
	 * The counts and the weighted means of one summed row.
	 *
	 * @param array<string, mixed> $row A row of {@see query()}.
	 * @return Totals
	 */
	private static function figures( array $row ): array {
		$int = static fn( string $key ): int => (int) ( $row[ $key ] ?? 0 );
		return array(
			'issued'       => $int( 'issued' ),
			'served'       => $int( 'served' ),
			'absent'       => $int( 'absent' ),
			'unattended'   => $int( 'unattended' ),
			'wait'         => self::mean( $int( 'wait_seconds' ), $int( 'wait_count' ) ),
			'service_time' => self::mean( $int( 'service_seconds' ), $int( 'service_count' ) ),
		);
	}

	/**
	 * A real date in `Y-m-d`, in the site's timezone, or null.
	 *
	 * @param mixed $value The input.
	 */
	private static function date( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * A positive id, or 0 for none.
	 *
	 * @param mixed $value The input.
	 */
	private static function id( mixed $value ): int {
		return is_scalar( $value ) && 1 === preg_match( '/^\d{1,19}$/', (string) $value ) ? (int) $value : 0;
	}
}
