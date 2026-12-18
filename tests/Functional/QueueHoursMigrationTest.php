<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\QueueHoursMigration;
use WaitCast\Database\Schema;
use WP_UnitTestCase;

/**
 * The step of revision 45 (#577): the hours' old key, which ignored the
 * queue, goes before the schema adds the one that names it. A test of its
 * own, because an `ALTER TABLE` commits whatever the test had written.
 *
 * @covers \WaitCast\Database\QueueHoursMigration
 */
final class QueueHoursMigrationTest extends WP_UnitTestCase {

	public function test_the_key_that_ignored_the_queue_is_dropped_once(): void {
		global $wpdb;
		$table = Schema::table( Schema::HOURS );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the test's own table, put back as a revision 44 install had it.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY location_weekday (location_id,weekday)', $table ) );
			self::assertTrue( QueueHoursMigration::before() );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the test's own table's keys.
			self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, QueueHoursMigration::OLD_KEY ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reading the test's own table's keys.
			self::assertSame( array( 'location_id', 'queue_id', 'weekday' ), $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'location_queue_weekday' ), 4 ), 'The key that names the queue stays.' );
			self::assertFalse( QueueHoursMigration::before(), 'Run again, it finds nothing to drop.' );
		} finally {
			QueueHoursMigration::before();
			$wpdb->query( 'COMMIT' );
		}
	}
}
