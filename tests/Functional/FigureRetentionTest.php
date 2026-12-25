<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Queue\DailyJob;
use WaitCast\Reports\FigureRetention;
use WaitCast\Reports\Report;
use WP_UnitTestCase;

/**
 * The report figures and the survey scores are kept for the days the
 * report screen reads, and the daily job deletes the rest (#656).
 *
 * @covers \WaitCast\Reports\FigureRetention
 * @covers \WaitCast\Queue\DailyJob
 */
final class FigureRetentionTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	/**
	 * 366 days before 2026-12-07: the oldest day kept.
	 */
	private const OLDEST = '2025-12-06';

	/**
	 * The day before it, the first to go.
	 */
	private const GONE = '2025-12-05';

	/**
	 * One row of a day in each table of figures.
	 *
	 * @param string $day      The day.
	 * @param int    $location The location's id, which keeps rows of one day apart.
	 */
	private function figures( string $day, int $location = 1 ): void {
		global $wpdb;
		$keys = array(
			'day'         => $day,
			'location_id' => $location,
		);
		$wpdb->insert( Schema::table( Schema::DAILY_STATS ), $keys + array( 'service_id' => 1 ) );
		$wpdb->insert( Schema::table( Schema::HOURLY_STATS ), $keys + array( 'service_id' => 1, 'hour' => 9 ) );
		$wpdb->insert( Schema::table( Schema::OPERATOR_STATS ), $keys + array( 'user_id' => 1, 'desk_id' => 1, 'service_id' => 1 ) );
		$wpdb->insert( Schema::table( Schema::PAUSE_STATS ), $keys + array( 'user_id' => 1, 'desk_id' => 1, 'reason' => 'break' ) );
		$wpdb->insert( Schema::table( Schema::FORWARD_STATS ), $keys + array( 'from_service_id' => 1, 'service_id' => 2, 'reason' => 'doc' ) );
		$wpdb->insert(
			Schema::table( Schema::RATINGS ),
			$keys + array(
				'ticket_id'         => $location * 100000 + (int) str_replace( '-', '', substr( $day, 2 ) ),
				'service_id'        => 1,
				'score'             => 5,
				'comment_encrypted' => '',
				'created_at'        => self::NOW,
			)
		);
		$wpdb->insert( Schema::table( Schema::PLAYS ), $keys + array( 'device_id' => 1, 'kind' => 'image', 'ref' => '1', 'first_at' => self::NOW, 'last_at' => self::NOW ) );
	}

	/**
	 * How many rows of a day each table holds.
	 *
	 * @param string $day The day.
	 * @return array<string, int>
	 */
	private function rows( string $day ): array {
		global $wpdb;
		$counts = array();
		foreach ( FigureRetention::TABLES as $table ) {
			$counts[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE day = %s', Schema::table( $table ), $day ) );
		}
		return $counts;
	}

	public function test_a_day_366_days_old_stays_and_the_day_before_it_goes(): void {
		$this->figures( self::OLDEST );
		$this->figures( self::GONE );

		self::assertSame( count( FigureRetention::TABLES ), DailyJob::run( self::NOW )['figures_deleted'] );
		self::assertSame( array_fill_keys( FigureRetention::TABLES, 1 ), $this->rows( self::OLDEST ), 'The oldest day the screen reads.' );
		self::assertSame( array_fill_keys( FigureRetention::TABLES, 0 ), $this->rows( self::GONE ) );
	}

	public function test_a_missed_run_deletes_everything_due_in_batches(): void {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= 1001; $i++ ) {
			$values[] = $wpdb->prepare( "('2024-03-01', %d, 1)", $i );
		}
		$wpdb->query( 'INSERT INTO ' . Schema::table( Schema::DAILY_STATS ) . ' (day, location_id, service_id) VALUES ' . implode( ',', $values ) );
		$this->figures( '2023-01-10' );
		$this->figures( self::OLDEST );

		self::assertSame( 1001 + count( FigureRetention::TABLES ), FigureRetention::purge( '2026-12-07' ) );
		self::assertSame( 0, $this->rows( '2024-03-01' )[ Schema::DAILY_STATS ] );
		self::assertSame( array_fill_keys( FigureRetention::TABLES, 0 ), $this->rows( '2023-01-10' ) );
		self::assertSame( array_fill_keys( FigureRetention::TABLES, 1 ), $this->rows( self::OLDEST ) );
		self::assertSame( 0, FigureRetention::purge( '2026-12-07' ), 'Nothing is due twice.' );
	}

	public function test_the_report_reads_exactly_the_days_kept(): void {
		self::assertSame( FigureRetention::DAYS, Report::MAX_DAYS );
		self::assertSame( self::OLDEST, FigureRetention::oldest( '2026-12-07' ) );
		self::assertSame( self::OLDEST, Report::filter( array( 'from' => '2000-01-01' ), self::NOW )['from'], 'The longest report ending yesterday starts on the oldest day kept.' );
		// A leap year counts its 29 February.
		self::assertSame( '2027-03-01', FigureRetention::oldest( '2028-03-01' ) );
	}
}
