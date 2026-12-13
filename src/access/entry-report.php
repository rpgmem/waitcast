<?php
/**
 * Access entries per issuer and day.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Admin\ReportsPage;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;

/**
 * The access report (#380): how many entries each issuer recorded on each
 * day, and how many people they were. It counts and never names: no visitor
 * is decrypted, and a row is a day, a location and a station. The entries
 * are read live, because nothing consolidates them, so today counts too.
 *
 * A day is the site's calendar day, never a location's working day: an entry
 * to a building belongs to the date it happened.
 *
 * @phpstan-type Filter array{from: string, to: string, location: int}
 * @phpstan-type Row array{day: string, location_id: int, location: string, issuer_id: int, station: string, entries: int, visitors: int}
 */
final class EntryReport {

	/**
	 * The default period, in days, ending today.
	 */
	public const DEFAULT_DAYS = 30;

	/**
	 * The longest period, in days: no record is kept longer.
	 */
	public const MAX_DAYS = Retention::MAX;

	/**
	 * The action written to Free Form Certificate's log by a download.
	 */
	public const LOG_EXPORTED = 'access_exported';

	/**
	 * A filter from untrusted input: a date that is not a real `Y-m-d` takes
	 * its default, the period is put in order and cut to {@see MAX_DAYS}
	 * from its end.
	 *
	 * @param array<string, mixed> $input The request's values.
	 * @param int                  $now   The moment, Unix UTC seconds.
	 * @return Filter
	 */
	public static function filter( array $input, int $now ): array {
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$to    = self::date( $input['to'] ?? null ) ?? $today;
		$from  = self::date( $input['from'] ?? null ) ?? $to->sub( new DateInterval( 'P' . ( self::DEFAULT_DAYS - 1 ) . 'D' ) );
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		$earliest = $to->sub( new DateInterval( 'P' . ( self::MAX_DAYS - 1 ) . 'D' ) );
		if ( $from < $earliest ) {
			$from = $earliest;
		}
		$location = $input['location'] ?? null;
		return array(
			'from'     => $from->format( 'Y-m-d' ),
			'to'       => $to->format( 'Y-m-d' ),
			'location' => is_scalar( $location ) ? absint( $location ) : 0,
		);
	}

	/**
	 * The rows of a filter, by day, location and station; a location or an
	 * issuer deleted since is named by its id.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<Row>
	 */
	public static function rows( array $filter ): array {
		$days   = self::days( $filter );
		$starts = array();
		foreach ( $days as $day ) {
			$starts[] = $day->getTimestamp();
		}
		if ( array() === $days ) {
			return array();
		}
		$starts[] = $days[ count( $days ) - 1 ]->add( new DateInterval( 'P1D' ) )->getTimestamp();

		$rows = array();
		foreach ( Records::entriesPerDay( $starts, $filter['location'] ) as $row ) {
			if ( ! isset( $days[ $row['day'] ] ) ) {
				continue;
			}
			$location = Locations::find( $row['location_id'] );
			$issuer   = Devices::find( $row['issuer_id'] );
			$rows[]   = array(
				'day'         => $days[ $row['day'] ]->format( 'Y-m-d' ),
				'location_id' => $row['location_id'],
				'location'    => ReportsPage::name( null === $location ? '' : (string) $location['name'], $row['location_id'] ),
				'issuer_id'   => $row['issuer_id'],
				'station'     => ReportsPage::name( null === $issuer ? '' : (string) $issuer['label'], $row['issuer_id'] ),
				'entries'     => $row['entries'],
				'visitors'    => $row['visitors'],
			);
		}
		return $rows;
	}

	/**
	 * Write the CSV of a filter, `;`-separated after a byte-order mark as the
	 * other reports, every cell neutralised by {@see ReportsPage::cell()},
	 * since station and location names are typed by people.
	 *
	 * @param resource             $out    An open stream.
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return int How many rows were written.
	 */
	public static function csv( $out, array $filter ): int {
		$rows = self::rows( $filter );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream handed in, php://output in use.
		self::line( $out, array( __( 'Day', 'waitcast' ), __( 'Location', 'waitcast' ), __( 'Station', 'waitcast' ), __( 'Entries', 'waitcast' ), __( 'People', 'waitcast' ) ) );
		foreach ( $rows as $row ) {
			self::line( $out, array( $row['day'], $row['location'], $row['station'], (string) $row['entries'], (string) $row['visitors'] ) );
		}
		return count( $rows );
	}

	/**
	 * Write the download to Free Form Certificate's activity log: the period,
	 * the location and how many rows, nothing else.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @param int                  $rows   How many rows the file holds.
	 */
	public static function log( array $filter, int $rows ): void {
		do_action(
			'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
			Capture::LOG_SOURCE,
			self::LOG_EXPORTED,
			array(
				'from'     => $filter['from'],
				'to'       => $filter['to'],
				'location' => $filter['location'],
				'rows'     => $rows,
			),
			get_current_user_id()
		);
	}

	/**
	 * The download's file name, from the period.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 */
	public static function filename( array $filter ): string {
		return 'waitcast-access-' . $filter['from'] . '-' . $filter['to'] . '.csv';
	}

	/**
	 * The midnight each day of the period starts at, on the site's clock.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return list<DateTimeImmutable>
	 */
	private static function days( array $filter ): array {
		$day  = self::date( $filter['from'] );
		$last = self::date( $filter['to'] );
		$out  = array();
		$left = self::MAX_DAYS;
		while ( null !== $day && null !== $last && $day <= $last && $left-- > 0 ) {
			$out[] = $day;
			$day   = $day->add( new DateInterval( 'P1D' ) );
		}
		return $out;
	}

	/**
	 * A real `Y-m-d` date at midnight on the site's clock, or null.
	 *
	 * @param mixed $value A value from the request.
	 */
	private static function date( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return false !== $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * Write one CSV line with every cell neutralised.
	 *
	 * @param resource           $out   An open stream.
	 * @param array<int, string> $cells The cells.
	 * @phpstan-param list<string> $cells
	 */
	private static function line( $out, array $cells ): void {
		fputcsv( $out, array_map( array( ReportsPage::class, 'cell' ), $cells ), ReportsPage::CSV_SEPARATOR, '"', '' );
	}
}
