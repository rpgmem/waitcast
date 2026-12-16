<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_Error;
use WP_UnitTestCase;

/**
 * The configuration's repositories write only rows the rest of the plugin can
 * trust, read them back typed, and keep the relations between them.
 *
 * @covers \WaitCast\Database\TableRepository
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Model\Closures
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\Services
 * @covers \WaitCast\Model\Desks
 */
final class ModelTest extends WP_UnitTestCase {

	/**
	 * A location with one queue and one service.
	 *
	 * @return array{location: int, queue: int, service: int}
	 */
	private function reception(): array {
		$location = Locations::insert( array( 'name' => 'Reception' ) );
		self::assertIsInt( $location );
		$queue = Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Main',
			)
		);
		self::assertIsInt( $queue );
		$service = Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		self::assertIsInt( $service );
		return compact( 'location', 'queue', 'service' );
	}

	public function test_a_row_reads_back_typed_with_its_defaults(): void {
		$r       = $this->reception();
		$service = Services::find( $r['service'] );

		self::assertSame(
			array(
				'id'              => $r['service'],
				'location_id'     => $r['location'],
				'queue_id'        => $r['queue'],
				'name'            => 'Enrolment',
				'prefix_general'  => 'A',
				'position'        => 0,
				'active'           => true,
				'booking_calendar' => '',
				'wait_target'      => 0,
				'card_color'       => '',
			),
			$service
		);
		self::assertNull( Locations::find( 999999 ) );
	}

	public function test_a_required_column_left_out_is_refused(): void {
		$error = Queues::insert( array( 'name' => 'No location' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'location_id', $error->get_error_data()['column'] ?? null );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalid_services(): array {
		return array(
			'lowercase prefix'    => array( array( 'prefix_general' => 'a' ), 'prefix_general' ),
			'prefix too long'     => array( array( 'prefix_general' => 'AB' ), 'prefix_general' ),
			'prefix a digit'      => array( array( 'prefix_general' => '1' ), 'prefix_general' ),
			'blank name'          => array( array( 'name' => '   ' ), 'name' ),
			'name too long'       => array( array( 'name' => str_repeat( 'x', 101 ) ), 'name' ),
			'negative position'   => array( array( 'position' => -1 ), 'position' ),
			'position as text'    => array( array( 'position' => 'first' ), 'position' ),
			'active not a bool'   => array( array( 'active' => 'yes' ), 'active' ),
			'name not a string'   => array( array( 'name' => array( 'x' ) ), 'name' ),
			'null where not null' => array( array( 'name' => null ), 'name' ),
			'unknown queue'       => array( array( 'queue_id' => 999999 ), 'queue_id' ),
			'colour by name'      => array( array( 'card_color' => 'red' ), 'card_color' ),
			'short colour'        => array( array( 'card_color' => '#fff' ), 'card_color' ),
			'uppercase colour'    => array( array( 'card_color' => '#1D4ED8' ), 'card_color' ),
			'colour with alpha'   => array( array( 'card_color' => '#1d4ed880' ), 'card_color' ),
			'colour not a string' => array( array( 'card_color' => array( '#1d4ed8' ) ), 'card_color' ),
		);
	}

	/**
	 * @dataProvider invalid_services
	 *
	 * @param array<string, mixed> $change The bad value.
	 * @param string               $column The column it is reported on.
	 */
	public function test_an_invalid_value_is_refused_and_named( array $change, string $column ): void {
		$r     = $this->reception();
		$error = Services::update( $r['service'], $change );

		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'waitcast_invalid', $error->get_error_code() );
		self::assertSame( $column, $error->get_error_data()['column'] ?? null );
		self::assertSame( 'Enrolment', Services::find( $r['service'] )['name'] ?? null, 'A refused update writes nothing.' );
	}

	public function test_an_update_writes_only_what_changed_and_retires_the_cache(): void {
		$r = $this->reception();
		self::assertSame( 'A', Services::find( $r['service'] )['prefix_general'] ?? null );

		self::assertTrue( Services::update( $r['service'], array( 'prefix_general' => 'M', 'position' => '3', 'active' => '0', 'unknown' => 'x' ) ) );

		$service = Services::find( $r['service'] );
		self::assertSame( 'M', $service['prefix_general'] ?? null );
		self::assertSame( 3, $service['position'] ?? null );
		self::assertFalse( $service['active'] ?? null );
		self::assertTrue( Services::update( $r['service'], array() ), 'Nothing to change is not an error.' );
	}

	public function test_a_letter_is_unique_among_the_services_of_one_location_only(): void {
		$r      = $this->reception();
		$clash  = Services::insert( array( 'location_id' => $r['location'], 'queue_id' => $r['queue'], 'name' => 'Records', 'prefix_general' => 'A' ) );
		self::assertInstanceOf( WP_Error::class, $clash );
		self::assertSame( Services::LETTER_TAKEN, $clash->get_error_code() );
		self::assertSame( 'prefix_general', $clash->get_error_data()['column'] ?? null );

		$records = Services::insert( array( 'location_id' => $r['location'], 'queue_id' => $r['queue'], 'name' => 'Records' ) );
		self::assertIsInt( $records );
		self::assertSame( 'B', Services::find( $records )['prefix_general'] ?? null, 'A service added without a letter takes the first free one.' );
		self::assertSame( 'C', Services::freeLetter( $r['location'] ) );
		self::assertInstanceOf( WP_Error::class, Services::update( $records, array( 'prefix_general' => 'A' ) ) );
		self::assertTrue( Services::update( $r['service'], array( 'prefix_general' => 'A' ) ), 'A service keeps its own letter.' );

		$other  = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue  = (int) Queues::insert( array( 'location_id' => $other, 'name' => 'Main' ) );
		self::assertIsInt( Services::insert( array( 'location_id' => $other, 'queue_id' => $queue, 'name' => 'Enrolment', 'prefix_general' => 'A' ) ), 'Another location may use the same letter.' );
		self::assertSame( array(), Services::letterClashes() );
	}

	public function test_a_card_colour_is_a_lowercase_hex_colour_or_empty(): void {
		$r = $this->reception();
		self::assertTrue( Services::update( $r['service'], array( 'card_color' => '#1d4ed8' ) ) );
		self::assertSame( '#1d4ed8', Services::find( $r['service'] )['card_color'] ?? null );
		self::assertTrue( Services::update( $r['service'], array( 'card_color' => '' ) ), 'Empty is the panel\'s own accent.' );
		self::assertSame( '', Services::find( $r['service'] )['card_color'] ?? null );
		foreach ( Services::CARD_COLORS as $slug => $color ) {
			self::assertTrue( Services::update( $r['service'], array( 'card_color' => $color ) ), $slug );
			self::assertNotSame( '', Services::cardColorName( $slug ) );
		}
	}

	public function test_updating_a_missing_row_says_so(): void {
		$error = Locations::update( 999999, array( 'name' => 'x' ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'waitcast_not_found', $error->get_error_code() );
	}

	public function test_where_filters_and_orders_and_ignores_unknown_columns(): void {
		$r = $this->reception();
		$b = Queues::insert( array( 'location_id' => $r['location'], 'name' => 'B', 'position' => 1 ) );
		$c = Queues::insert( array( 'location_id' => $r['location'], 'name' => 'C', 'position' => 0 ) );

		$ids = array_column( Queues::where( array( 'location_id' => $r['location'], 'nope' => 1 ), 'position' ), 'id' );
		self::assertSame( array( $r['queue'], $c, $b ), $ids, 'Position, then id.' );
		self::assertCount( 1, Queues::where( array( 'name' => 'B' ), 'drop table' ) );
	}

	public function test_a_service_must_use_a_queue_of_its_own_location(): void {
		$r     = $this->reception();
		$other = $this->reception();
		$error = Services::update( $r['service'], array( 'queue_id' => $other['queue'] ) );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'queue_id', $error->get_error_data()['column'] ?? null );
	}

	public function test_opening_hours_keep_the_last_issue_inside_the_day(): void {
		$r    = $this->reception();
		$base = array(
			'location_id' => $r['location'],
			'weekday'     => 1,
			'opens'       => '08:00',
			'closes'      => '17:00',
			'last_issue'  => '16:30',
		);

		$id = OpeningHours::insert( $base );
		self::assertIsInt( $id );
		self::assertSame( '16:30:00', OpeningHours::find( $id )['last_issue'] ?? null );

		self::assertInstanceOf( WP_Error::class, OpeningHours::update( $id, array( 'last_issue' => '17:30' ) ), 'After closing.' );
		self::assertInstanceOf( WP_Error::class, OpeningHours::update( $id, array( 'last_issue' => '08:00' ) ), 'At opening.' );
		self::assertInstanceOf( WP_Error::class, OpeningHours::update( $id, array( 'opens' => '25:00' ) ) );
		self::assertInstanceOf( WP_Error::class, OpeningHours::update( $id, array( 'weekday' => 7 ) ) );
		self::assertInstanceOf( WP_Error::class, OpeningHours::insert( $base ), 'One row per location and weekday.' );

		global $wpdb;
		$wpdb->suppress_errors( false );
		$wpdb->show_errors( true );
		ob_start();
		OpeningHours::insert( $base );
		self::assertSame( '', ob_get_clean(), 'A refused duplicate prints nothing.' );
		self::assertFalse( $wpdb->suppress_errors(), 'The previous setting is restored.' );
	}

	public function test_a_closure_takes_a_real_date_once(): void {
		$r = $this->reception();
		self::assertIsInt( Closures::insert( array( 'location_id' => $r['location'], 'day' => '2026-12-25', 'label' => 'Christmas' ) ) );
		self::assertInstanceOf( WP_Error::class, Closures::insert( array( 'location_id' => $r['location'], 'day' => '2026-02-30' ) ) );
		self::assertInstanceOf( WP_Error::class, Closures::insert( array( 'location_id' => $r['location'], 'day' => '25/12/2026' ) ) );
		$duplicate = Closures::insert( array( 'location_id' => $r['location'], 'day' => '2026-12-25' ) );
		self::assertInstanceOf( WP_Error::class, $duplicate );
		self::assertSame( 'waitcast_db', $duplicate->get_error_code() );
	}

	public function test_a_desk_narrowed_to_a_service_names_one_of_its_location(): void {
		$r     = $this->reception();
		$other = $this->reception();
		$base  = array(
			'location_id' => $r['location'],
			'label'       => 'Desk 1',
		);

		self::assertInstanceOf( WP_Error::class, Desks::insert( $base + array( 'serves' => Desks::SERVES_SERVICE ) ), 'No service.' );
		self::assertInstanceOf( WP_Error::class, Desks::insert( $base + array( 'serves' => Desks::SERVES_SERVICE, 'service_id' => $other['service'] ) ), 'Another location.' );
		self::assertInstanceOf( WP_Error::class, Desks::insert( $base + array( 'service_id' => $r['service'] ) ), 'A service on a desk that serves all.' );

		$desk = Desks::insert( $base + array( 'serves' => Desks::SERVES_SERVICE, 'service_id' => $r['service'] ) );
		self::assertIsInt( $desk );
		self::assertTrue( Desks::update( $desk, array( 'serves' => Desks::SERVES_PRIORITY, 'service_id' => null ) ) );
		$found = Desks::find( $desk );
		self::assertIsArray( $found );
		self::assertArrayHasKey( 'service_id', $found );
		self::assertNull( $found['service_id'] );
	}

	public function test_a_desk_serves_queues_of_its_own_location(): void {
		$r     = $this->reception();
		$other = $this->reception();
		$desk  = Desks::insert( array( 'location_id' => $r['location'], 'label' => 'Desk 1' ) );
		self::assertIsInt( $desk );
		$second = Queues::insert( array( 'location_id' => $r['location'], 'name' => 'Second' ) );
		self::assertIsInt( $second );

		self::assertTrue( Desks::setQueues( $desk, array( $second, $r['queue'], $r['queue'] ) ) );
		self::assertSame( array( $r['queue'], $second ), Desks::queues( $desk ) );

		self::assertInstanceOf( WP_Error::class, Desks::setQueues( $desk, array( $other['queue'] ) ) );
		self::assertSame( array( $r['queue'], $second ), Desks::queues( $desk ), 'A refused list changes nothing.' );
		self::assertInstanceOf( WP_Error::class, Desks::setQueues( 999999, array() ) );

		self::assertTrue( Desks::setQueues( $desk, array( $second ) ) );
		self::assertSame( array( $second ), Desks::queues( $desk ) );
	}

	public function test_a_queue_with_services_is_not_deleted(): void {
		$r = $this->reception();
		$error = Queues::delete( $r['queue'] );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertSame( 'waitcast_in_use', $error->get_error_code() );

		$empty = Queues::insert( array( 'location_id' => $r['location'], 'name' => 'Empty' ) );
		$desk  = Desks::insert( array( 'location_id' => $r['location'], 'label' => 'Desk 1' ) );
		self::assertIsInt( $empty );
		self::assertIsInt( $desk );
		Desks::setQueues( $desk, array( $empty, $r['queue'] ) );

		self::assertTrue( Queues::delete( $empty ) );
		self::assertNull( Queues::find( $empty ) );
		self::assertSame( array( $r['queue'] ), Desks::queues( $desk ), 'The desk stops serving it.' );
	}

	public function test_deleting_a_location_takes_its_configuration_with_it(): void {
		global $wpdb;
		$r    = $this->reception();
		$keep = $this->reception();
		$desk = Desks::insert( array( 'location_id' => $r['location'], 'label' => 'Desk 1' ) );
		self::assertIsInt( $desk );
		Desks::setQueues( $desk, array( $r['queue'] ) );
		OpeningHours::insert( array( 'location_id' => $r['location'], 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		Closures::insert( array( 'location_id' => $r['location'], 'day' => '2026-12-25' ) );

		self::assertTrue( Locations::delete( $r['location'] ) );

		self::assertNull( Locations::find( $r['location'] ) );
		self::assertSame( array(), Queues::where( array( 'location_id' => $r['location'] ) ) );
		self::assertSame( array(), Services::where( array( 'location_id' => $r['location'] ) ) );
		self::assertSame( array(), Desks::where( array( 'location_id' => $r['location'] ) ) );
		self::assertSame( array(), OpeningHours::where( array( 'location_id' => $r['location'] ) ) );
		self::assertSame( array(), Closures::where( array( 'location_id' => $r['location'] ) ) );
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE desk_id = %d', Schema::table( Schema::DESK_QUEUES ), $desk ) ) );
		self::assertNotNull( Services::find( $keep['service'] ), 'Another location is untouched.' );
	}
}
