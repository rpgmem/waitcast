<?php
/**
 * Holidays at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Holidays;
use WP_Error;
use WP_UnitTestCase;

/**
 * What the holidays (#876) rely on: FFC's list only while FFC is active,
 * the days from one on, a real date and a stored list kept by date.
 *
 * @covers \WaitCast\Model\Holidays
 */
final class HolidaysRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/fixtures/ffc/date-blocking-service.php';
		remove_all_filters( 'waitcast_ffc_active' );
		delete_option( Holidays::OPTION );
		update_option( 'ffc_global_holidays', array( array( 'date' => '2026-09-07', 'description' => 'FFC day' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'waitcast_ffc_active' );
		delete_option( 'ffc_global_holidays' );
		parent::tear_down();
	}

	public function test_ffc_s_list_is_read_only_while_ffc_is_active(): void {
		add_filter( 'waitcast_ffc_active', '__return_false' );
		self::assertTrue( Holidays::add( '2026-11-02', Holidays::KIND_HOLIDAY, 'Own day' ) );
		self::assertSame( array( '2026-11-02' ), array_column( Holidays::all(), 'day' ), 'FFC present but switched off.' );

		remove_all_filters( 'waitcast_ffc_active' );
		add_filter( 'waitcast_ffc_active', '__return_true' );
		self::assertSame( array( '2026-09-07' ), array_column( Holidays::all(), 'day' ) );
		$refused = Holidays::add( '2026-12-25', Holidays::KIND_HOLIDAY, '' );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame(
			array(
				'status' => 400,
				'field'  => 'form',
			),
			$refused->get_error_data()
		);
	}

	public function test_the_days_from_one_on_include_it_as_a_list(): void {
		add_filter( 'waitcast_ffc_active', '__return_false' );
		foreach ( array( '2026-12-25', '2026-01-01', '2026-06-04' ) as $day ) {
			self::assertTrue( Holidays::add( $day, Holidays::KIND_HOLIDAY, '' ) );
		}
		self::assertSame( array( '2026-01-01', '2026-06-04', '2026-12-25' ), array_column( get_option( Holidays::OPTION ), 'day' ), 'Stored by date.' );
		$from = Holidays::from( '2026-06-04' );
		self::assertSame( array( 0, 1 ), array_keys( $from ) );
		self::assertSame( array( '2026-06-04', '2026-12-25' ), array_column( $from, 'day' ) );
	}

	public function test_a_day_is_a_real_whole_date(): void {
		self::assertTrue( Holidays::isDay( '2028-02-29' ) );
		self::assertFalse( Holidays::isDay( '2026-02-29' ) );
		self::assertFalse( Holidays::isDay( '2026-13-01' ) );
		self::assertFalse( Holidays::isDay( 'x2026-01-01' ) );
		self::assertFalse( Holidays::isDay( '2026-01-01x' ) );
	}

	public function test_a_stored_day_that_is_not_text_is_dropped(): void {
		add_filter( 'waitcast_ffc_active', '__return_false' );
		update_option(
			Holidays::OPTION,
			array(
				array( 'day' => 20260101 ),
				array( 'day' => '2026-01-02' ),
			)
		);
		self::assertSame( array( '2026-01-02' ), array_column( Holidays::own(), 'day' ) );
	}
}
