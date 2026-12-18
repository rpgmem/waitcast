<?php
/**
 * Moves the opening hours onto a key that names the queue.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

/**
 * The step of schema revision 45 (#577): a queue may keep hours of its own,
 * so a location's weekday is no longer unique in the hours table. The old
 * unique key on (location, weekday) goes before the schema is applied,
 * because `dbDelta()` adds a key it does not find but never drops one; the
 * schema then adds `queue_id`, 0 for every existing row, which stays the
 * location's own hours, and the key on (location, queue, weekday).
 */
final class QueueHoursMigration {

	/**
	 * The key the step drops.
	 */
	public const OLD_KEY = 'location_weekday';

	/**
	 * Drop the old key, when it is there. Running it again changes nothing.
	 *
	 * @return bool Whether it dropped the key.
	 */
	public static function before(): bool {
		global $wpdb;
		$table = Schema::table( Schema::HOURS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema read during the migration.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema read during the migration.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, self::OLD_KEY ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, a key dbDelta never drops.
		return false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, self::OLD_KEY ) );
	}
}
