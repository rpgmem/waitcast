<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\DeskServicesMigration;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_UnitTestCase;

/**
 * Schema revision 47 (#581): a desk's single choice becomes a mode per
 * service, once. The ALTER TABLE commits the test's transaction, so the
 * test removes what it wrote itself.
 *
 * @covers \WaitCast\Database\DeskServicesMigration
 */
final class DeskServicesMigrationTest extends WP_UnitTestCase {

	public function test_a_fresh_install_has_nothing_to_convert(): void {
		self::assertSame( 0, DeskServicesMigration::run() );
	}

	public function test_the_old_single_choice_is_converted_once(): void {
		global $wpdb;
		$table    = Schema::table( Schema::DESKS );
		$location = 0;
		try {
			$location = (int) Locations::insert( array( 'name' => 'Old reception' ) );
			$front    = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Front' ) );
			$finance  = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Finance' ) );
			$enrol    = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $front, 'name' => 'Enrolment', 'prefix_general' => 'A' ) );
			$records  = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $front, 'name' => 'Records', 'prefix_general' => 'R' ) );
			$refunds  = (int) Services::insert( array( 'location_id' => $location, 'queue_id' => $finance, 'name' => 'Refunds', 'prefix_general' => 'F' ) );

			// The shape of revision 46.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN serves varchar(10) NOT NULL DEFAULT 'all'", $table ) );
			$desk = static function ( string $label, string $serves, ?int $service ) use ( $wpdb, $table, $location ): int {
				$wpdb->insert( $table, array( 'location_id' => $location, 'label' => $label, 'serves' => $serves, 'service_id' => $service ) );
				return (int) $wpdb->insert_id;
			};
			$all      = $desk( 'All', 'all', null );
			$priority = $desk( 'Priority', 'priority', null );
			$one      = $desk( 'One', 'service', $records );
			$prefer   = $desk( 'Prefer', 'prefer', $records );
			$broken   = $desk( 'Broken', 'service', null );
			$stray    = $desk( 'Stray', 'all', $records );

			self::assertSame( 6, DeskServicesMigration::run() );
			self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'serves' ) ), 'The column leaves.' );
			self::assertSame( array(), Desks::modes( $all ) );
			self::assertSame( array( $enrol => Desks::MODE_PRIORITY, $records => Desks::MODE_PRIORITY, $refunds => Desks::MODE_PRIORITY ), Desks::modes( $priority ) );
			self::assertSame( array( $enrol => Desks::MODE_NONE, $refunds => Desks::MODE_NONE ), Desks::modes( $one ) );
			self::assertNull( Desks::find( $one )['service_id'], 'One service only was a narrowing, never a First.' );
			self::assertSame( array(), Desks::modes( $prefer ) );
			self::assertSame( $records, Desks::find( $prefer )['service_id'], 'Every service, one first keeps its First.' );
			self::assertSame( array(), Desks::modes( $broken ), 'A narrowing that named nothing serves everything.' );
			self::assertNull( Desks::find( $stray )['service_id'], 'A service left behind by another choice is not a First.' );
			self::assertSame( 0, DeskServicesMigration::run(), 'It runs once.' );
		} finally {
			if ( null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'serves' ) ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN serves', $table ) );
			}
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE location_id = %d', $table, $location ) );
			foreach ( $ids as $id ) {
				$wpdb->delete( Schema::table( Schema::DESK_SERVICES ), array( 'desk_id' => (int) $id ) );
			}
			foreach ( array( Schema::DESKS, Schema::SERVICES, Schema::QUEUES ) as $name ) {
				$wpdb->delete( Schema::table( $name ), array( 'location_id' => $location ) );
			}
			$wpdb->delete( Schema::table( Schema::LOCATIONS ), array( 'id' => $location ) );
			$wpdb->query( 'COMMIT' );
		}
	}
}
