<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Console\Pauses;
use WP_UnitTestCase;

/**
 * An operator's pauses (#202): one open at a time, ended by the operator or
 * by the daily job at the end of its own day.
 *
 * @covers \WaitCast\Console\Pauses
 */
final class PausesTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC.
	 */
	private const NOW = 1796637600;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', '' );
	}

	public function test_a_new_pause_ends_the_one_left_open(): void {
		Pauses::start( 5, 1, 2, 'break', 'Break', self::NOW );
		Pauses::start( 5, 1, 3, 'lunch', 'Lunch', self::NOW + 60 );
		$open = Pauses::open( 5, self::NOW - 3600 );
		self::assertIsArray( $open );
		self::assertSame( array( 'lunch', 3 ), array( $open['reason'], $open['desk_id'] ) );
		self::assertCount( 1, Pauses::openAt( 1, self::NOW - 3600 ) );
		self::assertSame( array(), Pauses::openAt( 2, self::NOW - 3600 ) );
	}

	public function test_ending_never_goes_before_the_start(): void {
		Pauses::start( 5, 1, 2, 'break', 'Break', self::NOW );
		self::assertTrue( Pauses::end( 5, self::NOW - 600 ) );
		self::assertFalse( Pauses::end( 5, self::NOW + 60 ), 'Nothing left open.' );
		self::assertNull( Pauses::open( 5, self::NOW - 3600 ) );
		self::assertSame( 0, Pauses::endStale( self::NOW + 86400 ), 'An ended pause is not ended again.' );
	}

	public function test_a_pause_of_an_earlier_day_is_not_today_s(): void {
		Pauses::start( 5, 1, 2, 'break', 'Break', self::NOW - 86400 );
		self::assertNull( Pauses::open( 5, self::NOW - 36000 ) );
	}

	public function test_a_stale_pause_ends_at_the_end_of_its_own_day_in_the_site_timezone(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		// 2026-12-06 23:30 in São Paulo (UTC−3) is 2026-12-07 02:30 UTC.
		$start = 1796610600;
		Pauses::start( 5, 1, 2, 'break', 'Break', $start );
		self::assertSame( 1, Pauses::endStale( self::NOW ) );
		self::assertSame( 0, Pauses::purge( $start ) );
		global $wpdb;
		$ended = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ended_at FROM %i WHERE user_id = 5', $wpdb->prefix . 'waitcast_pauses' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the fixture back.
		self::assertSame( '2026-12-06 23:59:59', wp_date( 'Y-m-d H:i:s', $ended ) );
		self::assertSame( 1, Pauses::purge( $start + 1 ) );
	}
}
