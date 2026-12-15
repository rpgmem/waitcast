<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Migrator;
use WaitCast\Database\PriorityTiersMigration;
use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\PriorityTiers;
use WP_UnitTestCase;

/**
 * The move onto priority levels (#502): the keys dbDelta cannot change, one
 * letter per service, and the waiting priority tickets on the last level.
 *
 * Every schema change ends the test's transaction, so the test puts the old
 * shape back on its own tables, runs the migrator, and undoes what it
 * committed in a `finally`.
 *
 * @covers \WaitCast\Database\PriorityTiersMigration
 * @covers \WaitCast\Database\Migrator
 */
final class PriorityTiersMigrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( PriorityTiers::OPTION );
	}

	public function test_a_fresh_or_current_install_moves_nothing(): void {
		self::assertSame( 0, PriorityTiersMigration::run( 0 ) );
		self::assertSame( 0, PriorityTiersMigration::run( PriorityTiersMigration::REVISION ) );
	}

	public function test_an_install_from_before_the_levels_is_moved_onto_them(): void {
		global $wpdb;
		$location = 0;
		try {
			$location = (int) Locations::insert( array( 'name' => 'Old reception' ) );
			$queue    = (int) Queues::insert( array( 'location_id' => $location, 'name' => 'Main' ) );
			$services = Schema::table( Schema::SERVICES );
			$tickets  = Schema::table( Schema::TICKETS );
			$seqs     = Schema::table( Schema::SEQUENCES );

			// The shape of revision 40.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN prefix_priority varchar(3) NOT NULL DEFAULT 'P'", $services ) );
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP PRIMARY KEY, DROP COLUMN kind, ADD PRIMARY KEY (location_id,day)', $seqs ) );
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY location_day_number (location_id,day,number)', $tickets ) );
			$ids = array();
			foreach ( array( 'Enrolment' => 'MAT', 'Records' => 'MX', 'Annex' => '9' ) as $name => $prefix ) {
				$wpdb->insert( $services, array( 'location_id' => $location, 'queue_id' => $queue, 'name' => $name, 'prefix_general' => $prefix, 'prefix_priority' => 'P' ) );
				$ids[ $name ] = (int) $wpdb->insert_id;
			}
			$wpdb->insert( $tickets, array( 'location_id' => $location, 'queue_id' => $queue, 'service_id' => $ids['Enrolment'], 'day' => '2026-12-10', 'number' => 1, 'code' => 'P001', 'type' => 'priority', 'status' => 'issued', 'name_encrypted' => '', 'name_hash' => '', 'source' => 'issuer', 'token_hash' => hash( 'sha256', 'fake-migration-1' ), 'issued_at' => 1 ) );
			$waiting = (int) $wpdb->insert_id;
			$wpdb->insert( $tickets, array( 'location_id' => $location, 'queue_id' => $queue, 'service_id' => $ids['Enrolment'], 'day' => '2026-12-10', 'number' => 2, 'code' => 'MAT002', 'type' => 'general', 'status' => 'issued', 'name_encrypted' => '', 'name_hash' => '', 'source' => 'issuer', 'token_hash' => hash( 'sha256', 'fake-migration-2' ), 'issued_at' => 2 ) );
			$general = (int) $wpdb->insert_id;
			update_option( Migrator::REVISION_OPTION, PriorityTiersMigration::REVISION - 1 );

			Migrator::maybeMigrate();

			self::assertSame( Schema::REVISION, (int) get_option( Migrator::REVISION_OPTION ) );
			self::assertSame( array( 'M', 'M', 'A' ), array_map( static fn( int $id ): string => (string) ( Services::find( $id )['prefix_general'] ?? '' ), array_values( $ids ) ), 'The first letter stays; a digit takes the first free letter.' );
			self::assertNull( $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM %i LIKE 'prefix_priority'", $services ) ) );
			self::assertNull( $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'location_day_number'", $tickets ) ) );
			self::assertSame( array( 'location_id', 'day', 'kind' ), $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'PRIMARY'", $seqs ), 4 ) );
			self::assertSame( 't2', $wpdb->get_var( $wpdb->prepare( 'SELECT tier FROM %i WHERE id = %d', $tickets, $waiting ) ), 'A waiting priority ticket joins the last level.' );
			self::assertSame( '', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT tier FROM %i WHERE id = %d', $tickets, $general ) ), 'A general ticket has no level.' );
			self::assertSame( array( array( 'location_id' => $location, 'letter' => 'M', 'names' => array( 'Enrolment', 'Records' ) ) ), Services::letterClashes( $location ), 'A shared letter is flagged, not changed.' );

			PriorityTiersMigration::before();
			self::assertSame( array( 'location_id', 'day', 'kind' ), $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'PRIMARY'", $seqs ), 4 ), 'Running it again changes nothing.' );
		} finally {
			foreach ( array( Schema::TICKETS, Schema::SEQUENCES, Schema::SERVICES, Schema::QUEUES ) as $table ) {
				$wpdb->delete( Schema::table( $table ), array( 'location_id' => $location ) );
			}
			$wpdb->delete( Schema::table( Schema::LOCATIONS ), array( 'id' => $location ) );
			PriorityTiersMigration::before();
			update_option( Migrator::REVISION_OPTION, Schema::REVISION );
			$wpdb->query( 'COMMIT' );
		}
	}
}
