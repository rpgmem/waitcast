<?php
/**
 * Turns each desk's single choice into a mode per service.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Model\Desks;
use WaitCast\Model\Services;

/**
 * The step of schema revision 47 (#581): a desk's `serves` column becomes a
 * mode per service, then leaves the table.
 *
 * - `all`: every service in full, so no row.
 * - `priority`: every service of the location, priority only.
 * - `service`: its service in full, every other one not served; the
 *   service was a narrowing, not a preference, so `service_id` is cleared.
 * - `prefer`: every service in full, `service_id` kept as the one first.
 *
 * It reads the column only while the column is there, so it runs once and a
 * fresh install, which never had it, skips it.
 */
final class DeskServicesMigration {

	/**
	 * Convert the desks and drop the column.
	 *
	 * @return int How many desks were converted.
	 */
	public static function run(): int {
		global $wpdb;
		$table = Schema::table( Schema::DESKS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once by a schema step.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'serves' ) ) ) {
			return 0;
		}
		$done = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once by a schema step.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, location_id, serves, service_id FROM %i', $table ), ARRAY_A ) as $desk ) {
			$serves = (string) $desk['serves'];
			$named  = null === $desk['service_id'] ? 0 : (int) $desk['service_id'];
			$modes  = array();
			if ( 'priority' === $serves || ( 'service' === $serves && $named > 0 ) ) {
				foreach ( Services::where( array( 'location_id' => (int) $desk['location_id'] ) ) as $service ) {
					if ( 'priority' === $serves ) {
						$modes[ (int) $service['id'] ] = Desks::MODE_PRIORITY;
					} elseif ( (int) $service['id'] !== $named ) {
						$modes[ (int) $service['id'] ] = Desks::MODE_NONE;
					}
				}
			}
			foreach ( $modes as $service => $mode ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written once by a schema step; replace() prepares the values.
				$wpdb->replace(
					Schema::table( Schema::DESK_SERVICES ),
					array(
						'desk_id'    => (int) $desk['id'],
						'service_id' => $service,
						'mode'       => $mode,
					),
					array( '%d', '%d', '%s' )
				);
			}
			if ( 'prefer' !== $serves && $named > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written once by a schema step.
				$wpdb->update( $table, array( 'service_id' => null ), array( 'id' => (int) $desk['id'] ) );
			}
			++$done;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the column this step replaced; dbDelta never drops one.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN serves', $table ) );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::DESKS );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::DESK_SERVICES );
		return $done;
	}
}
