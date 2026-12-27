<?php
/**
 * The daily job at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Console\Pauses;
use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the daily job (#971) answers at its edges: scheduled once even when
 * an earlier schedule stands at another time; a close past its Undo window
 * settled; every booking's no-show told, past one another run already told;
 * and the pauses kept from the site's midnight thirty days back, or from a
 * late location's own start of that day.
 *
 * @covers \WaitCast\Queue\DailyJob
 */
final class DailyJobRulesTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07 10:00 UTC.
	 */
	private const NOW = 1796637600;

	/**
	 * 2026-11-07 00:00 UTC, the site's midnight thirty days back.
	 */
	private const CUTOFF = 1794009600;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'UTC' );
	}

	public function tear_down(): void {
		DailyJob::unschedule();
		remove_all_filters( 'query' );
		parent::tear_down();
	}

	public function test_an_earlier_schedule_is_kept_alone(): void {
		DailyJob::unschedule();
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', DailyJob::HOOK );
		DailyJob::schedule();
		self::assertCount( 1, array_filter( _get_cron_array(), static fn( array $hooks ): bool => isset( $hooks[ DailyJob::HOOK ] ) ) );
	}

	public function test_a_close_past_its_undo_window_is_settled(): void {
		global $wpdb;
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$wpdb->update(
			Schema::table( Schema::LOCATIONS ),
			array(
				'closed_day'   => '2026-12-07',
				'closing_at'   => self::NOW - DayClose::UNDO_SECONDS - 10,
				'closing_mode' => Locations::LEFTOVER_DISCARD,
			),
			array( 'id' => $location )
		);
		wp_cache_flush();
		DailyJob::run( self::NOW );
		self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT closing_at FROM %i WHERE id = %d', Schema::table( Schema::LOCATIONS ), $location ) ) );
	}

	public function test_every_no_show_is_told_past_one_another_run_told(): void {
		global $wpdb;
		$table = Schema::table( Schema::TICKETS );
		foreach ( array( 'fake-ref-a', 'fake-ref-b' ) as $i => $ref ) {
			self::assertGreaterThan(
				0,
				Tickets::insert(
					array(
						'location_id'    => 1,
						'queue_id'       => 1,
						'service_id'     => 1,
						'day'            => '2026-12-06',
						'number'         => $i + 1,
						'code'           => 'B' . ( $i + 1 ),
						'type'           => TicketService::TYPE_GENERAL,
						'status'         => TicketService::STATUS_ABSENT,
						'name_encrypted' => '',
						'source'         => TicketService::SOURCE_BOOKING,
						'source_ref'     => $ref,
						'token_hash'     => hash( 'sha256', 'fake-token-' . $ref ),
						'issued_at'      => 1000,
					)
				)
			);
		}
		// Another run tells the first booking between the read and the claim.
		$told = false;
		add_filter(
			'query',
			static function ( string $sql ) use ( &$told, $wpdb, $table ): string {
				if ( ! $told && str_contains( $sql, 'noshow_sent' ) && str_starts_with( ltrim( $sql ), 'UPDATE' ) && str_contains( $sql, 'fake-ref-a' ) ) {
					$told = true;
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET noshow_sent = 1 WHERE source_ref = %s', $table, 'fake-ref-a' ) );
				}
				return $sql;
			}
		);
		self::assertSame( 1, DailyJob::run( self::NOW )['noshows'] );
		self::assertTrue( $told );
	}

	public function test_pauses_are_kept_from_midnight_thirty_days_back_or_a_late_location_s_start(): void {
		global $wpdb;
		$here = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$late = (int) Locations::insert(
			array(
				'name'         => 'Night shift',
				'day_turnover' => '04:00:00',
			)
		);
		Pauses::start( 7, $here, 1, 'lunch', 'Lunch', self::CUTOFF - 30 );
		Pauses::start( 8, $here, 1, 'lunch', 'Lunch', self::CUTOFF + 30 );
		Pauses::start( 9, $late, 2, 'lunch', 'Lunch', self::CUTOFF + 1800 );
		DailyJob::run( self::NOW );
		$left = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i ORDER BY user_id', Schema::table( Schema::PAUSES ) ) ) );
		self::assertSame( array( 8 ), $left );
	}
}
