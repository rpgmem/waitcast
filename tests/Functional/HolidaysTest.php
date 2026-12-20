<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WP_Error;
use WP_UnitTestCase;

/**
 * The holidays (#200): the plugin's own list, Free Form Certificate's when it
 * is active, and the opening hours that skip them.
 *
 * @covers \WaitCast\Model\Holidays
 * @covers \WaitCast\Model\OpeningHours
 */
final class HolidaysTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		delete_option( Holidays::OPTION );
		delete_option( 'ffc_global_holidays' );
		// Free Form Certificate is absent unless a test says otherwise.
		remove_all_filters( 'waitcast_ffc_active' );
		add_filter( 'waitcast_ffc_active', '__return_false' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		// Monday to Friday, 08:00 to 17:00, the last issue at 16:30.
		for ( $day = 1; $day <= 5; $day++ ) {
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'weekday'     => $day,
					'opens'       => '08:00',
					'last_issue'  => '16:30',
					'closes'      => '17:00',
				)
			);
		}
	}

	/**
	 * A moment on the site's clock.
	 *
	 * @param string $local `Y-m-d H:i:s` in the site's timezone.
	 */
	private function local( string $local ): int {
		return ( new \DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
	}

	public function test_the_own_list_is_kept_by_date_with_its_kind_and_name(): void {
		self::assertFalse( Holidays::fromFfc() );
		self::assertTrue( Holidays::add( '2027-12-25', Holidays::KIND_HOLIDAY, 'Christmas' ) );
		self::assertTrue( Holidays::add( '2027-02-09', Holidays::KIND_OPTIONAL, 'Carnival' ) );
		self::assertTrue( Holidays::add( '2027-01-01', Holidays::KIND_HOLIDAY, '' ) );

		self::assertSame(
			array(
				array(
					'day'   => '2027-01-01',
					'kind'  => 'holiday',
					'label' => '',
				),
				array(
					'day'   => '2027-02-09',
					'kind'  => 'optional',
					'label' => 'Carnival',
				),
				array(
					'day'   => '2027-12-25',
					'kind'  => 'holiday',
					'label' => 'Christmas',
				),
			),
			Holidays::all()
		);
		self::assertSame( array( '2027-02-09', '2027-12-25' ), array_column( Holidays::from( '2027-01-02' ), 'day' ) );
		self::assertTrue( Holidays::closes( '2027-02-09' ), 'An optional holiday closes the day too.' );
		self::assertFalse( Holidays::closes( '2027-02-10' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading how WordPress stored the option.
		$autoload = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, Holidays::OPTION ) );
		self::assertContains( $autoload, array( 'no', 'off' ), 'The list is read where it is needed, never on every request.' );

		self::assertTrue( Holidays::remove( '2027-02-09' ) );
		self::assertFalse( Holidays::remove( '2027-02-09' ), 'A day not listed is nothing to remove.' );
		self::assertSame( array( '2027-01-01', '2027-12-25' ), array_column( Holidays::all(), 'day' ) );
	}

	public function test_a_holiday_is_refused_naming_its_field(): void {
		Holidays::add( '2027-12-25', Holidays::KIND_HOLIDAY, '' );
		$cases = array(
			'day'   => array( '2027-02-30', Holidays::KIND_HOLIDAY, '' ),
			'day '  => array( '25/12/2027', Holidays::KIND_HOLIDAY, '' ),
			'taken' => array( '2027-12-25', Holidays::KIND_OPTIONAL, '' ),
			'kind'  => array( '2027-12-24', 'bank', '' ),
			'label' => array( '2027-12-24', Holidays::KIND_HOLIDAY, str_repeat( 'á', Holidays::LABEL_MAX + 1 ) ),
		);
		$fields = array(
			'day'   => 'day',
			'day '  => 'day',
			'taken' => 'day',
			'kind'  => 'kind',
			'label' => 'label',
		);
		foreach ( $cases as $case => $args ) {
			$error = Holidays::add( ...$args );
			self::assertInstanceOf( WP_Error::class, $error, $case );
			self::assertSame(
				array(
					'status' => 'taken' === $case ? 409 : 400,
					'field'  => $fields[ $case ],
				),
				$error->get_error_data(),
				$case
			);
		}
		self::assertTrue( Holidays::add( '2027-12-24', Holidays::KIND_HOLIDAY, str_repeat( 'á', Holidays::LABEL_MAX ) ), 'The limit counts characters.' );
		self::assertCount( 2, Holidays::own() );
	}

	public function test_a_stored_list_is_read_leniently(): void {
		update_option(
			Holidays::OPTION,
			array(
				'junk',
				array( 'day' => 'not a date' ),
				array(
					'day'   => '2027-05-01',
					'kind'  => 'bank',
					'label' => '<b>Labour</b> day',
				),
				array(
					'day'  => '2027-05-01',
					'kind' => 'optional',
				),
				array( 'day' => '2027-04-21' ),
			)
		);
		self::assertSame(
			array(
				array(
					'day'   => '2027-04-21',
					'kind'  => 'holiday',
					'label' => '',
				),
				array(
					'day'   => '2027-05-01',
					'kind'  => 'holiday',
					'label' => 'Labour day',
				),
			),
			Holidays::all()
		);
		update_option( Holidays::OPTION, 'broken' );
		self::assertSame( array(), Holidays::all() );
	}

	public function test_the_opening_hours_skip_a_holiday_of_either_kind(): void {
		// 2027-12-24 and 2027-12-27 are a Friday and a Monday.
		$friday = $this->local( '2027-12-24 10:00:00' );
		self::assertTrue( OpeningHours::issuing( $this->location, $friday ) );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, $this->local( '2027-12-24 16:45:00' ) ) );

		Holidays::add( '2027-12-24', Holidays::KIND_OPTIONAL, 'Christmas Eve' );
		Holidays::add( '2027-12-27', Holidays::KIND_HOLIDAY, '' );
		self::assertTrue( OpeningHours::closed( $this->location, '2027-12-24' ) );
		self::assertFalse( OpeningHours::issuing( $this->location, $friday ), 'An optional holiday closes the queue.' );
		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $this->local( '2027-12-24 16:45:00' ) ), 'A holiday has no last issue.' );
		self::assertSame( $this->local( '2027-12-28 08:00:00' ), OpeningHours::nextOpening( $this->location, $this->local( '2027-12-23 18:00:00' ) ), 'The next opening skips both kinds.' );

		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		self::assertFalse( OpeningHours::issuing( $other, $friday ), 'A holiday closes a location with no hours too.' );
		self::assertTrue( OpeningHours::issuing( $other, $this->local( '2027-12-23 10:00:00' ) ) );
	}

	public function test_with_free_form_certificate_its_global_holidays_are_the_list(): void {
		Holidays::add( '2027-12-25', Holidays::KIND_HOLIDAY, 'Own Christmas' );
		require_once dirname( __DIR__ ) . '/fixtures/ffc/date-blocking-service.php';
		self::assertFalse( Holidays::fromFfc(), 'The class alone is not FFC being active.' );
		add_filter( 'waitcast_ffc_active', '__return_true', 20 );
		self::assertTrue( Holidays::fromFfc() );

		update_option(
			'ffc_global_holidays',
			array(
				array(
					'date'        => '2027-11-20',
					'description' => 'Black Consciousness Day',
					'kind'        => 'holiday',
				),
				array(
					'date'        => '2027-02-09',
					'description' => 'Carnival',
					'kind'        => 'optional',
				),
				array(
					'date'        => '2027-03-01',
					'description' => 'No kind before FFC 6.43',
				),
			)
		);
		self::assertSame(
			array(
				array(
					'day'   => '2027-02-09',
					'kind'  => 'optional',
					'label' => 'Carnival',
				),
				array(
					'day'   => '2027-03-01',
					'kind'  => 'holiday',
					'label' => 'No kind before FFC 6.43',
				),
				array(
					'day'   => '2027-11-20',
					'kind'  => 'holiday',
					'label' => 'Black Consciousness Day',
				),
			),
			Holidays::all()
		);
		self::assertFalse( Holidays::closes( '2027-12-25' ), 'The own list does not apply while FFC keeps the holidays.' );
		self::assertFalse( OpeningHours::issuing( $this->location, $this->local( '2027-02-09 10:00:00' ) ) );

		$refused = Holidays::add( '2027-12-31', Holidays::KIND_HOLIDAY, '' );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_holidays_ffc', $refused->get_error_code() );
		self::assertFalse( Holidays::remove( '2027-12-25' ) );
		self::assertSame( array( '2027-12-25' ), array_column( Holidays::own(), 'day' ), 'The own list is kept for when FFC is gone.' );
	}
}
