<?php
/**
 * Moves an install from before #502 onto priority levels.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Queue\PriorityTiers;

/**
 * The steps of schema revision 41 (#502), in two halves.
 *
 * {@see before()} runs ahead of {@see Schema::install()}, because dbDelta can
 * neither change a primary key nor drop an index: the sequences table gains
 * its `kind` inside the primary key, and the tickets lose the unique number
 * per day, which separate numbering repeats (the code stays unique instead).
 *
 * {@see run()} runs after it, only on an install whose stored revision is
 * below 41 and above 0: each service keeps the first letter of its general
 * prefix (a prefix that does not start with a letter takes the location's
 * first free one), its priority prefix leaves, and every priority ticket
 * still waiting joins the last level. A letter two services now share is
 * flagged on the Queues tab, never changed here, because which one should
 * move is the manager's call.
 */
final class PriorityTiersMigration {

	/**
	 * The revision that brought the steps.
	 */
	public const REVISION = 41;

	/**
	 * The keys dbDelta cannot change. Safe to run on every install: each
	 * change is made only while the old shape is there.
	 */
	public static function before(): void {
		global $wpdb;
		$sequences = Schema::table( Schema::SEQUENCES );
		if ( self::tableExists( $sequences ) && ! self::columnExists( $sequences, 'kind' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, a one-shot key change dbDelta cannot make.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN kind varchar(10) NOT NULL DEFAULT '' AFTER day, DROP PRIMARY KEY, ADD PRIMARY KEY (location_id,day,kind)", $sequences ) );
		}
		$tickets = Schema::table( Schema::TICKETS );
		if ( self::tableExists( $tickets ) && self::indexExists( $tickets, 'location_day_number' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, an index dbDelta never drops.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX location_day_number', $tickets ) );
		}
	}

	/**
	 * Move the letters and the waiting tickets, when the install comes from
	 * before the revision.
	 *
	 * @param int $from The revision stored before this install.
	 * @return int How many waiting tickets joined the last level.
	 */
	public static function run( int $from ): int {
		global $wpdb;
		if ( $from <= 0 || $from >= self::REVISION ) {
			return 0;
		}
		$services = Schema::table( Schema::SERVICES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once by a one-shot step.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, location_id, prefix_general FROM %i ORDER BY location_id, position, id', $services ), ARRAY_A );
		$taken = array();
		$later = array();
		foreach ( $rows as $row ) {
			$letter = strtoupper( substr( (string) $row['prefix_general'], 0, 1 ) );
			if ( 1 === preg_match( '/^[A-Z]$/', $letter ) ) {
				$taken[ (int) $row['location_id'] ][] = $letter;
				self::setLetter( (int) $row['id'], $letter );
			} else {
				$later[] = $row;
			}
		}
		foreach ( $later as $row ) {
			$at             = (int) $row['location_id'];
			$free           = array_values( array_diff( range( 'A', 'Z' ), $taken[ $at ] ?? array() ) );
			$letter         = $free[0] ?? 'A';
			$taken[ $at ][] = $letter;
			self::setLetter( (int) $row['id'], $letter );
		}
		if ( self::columnExists( $services, 'prefix_priority' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table, a column dbDelta never drops.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN prefix_priority', $services ) );
		}
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::SERVICES );
		$last = PriorityTiers::last();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the ticket table is never cached.
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE %i SET tier = %s WHERE type = 'priority' AND tier = ''", Schema::table( Schema::TICKETS ), $last['id'] ) );
		return (int) $moved;
	}

	/**
	 * Store one service's letter.
	 *
	 * @param int    $id     The service.
	 * @param string $letter The letter.
	 */
	private static function setLetter( int $id, string $letter ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a one-shot write whose cache is retired by run().
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET prefix_general = %s WHERE id = %d', Schema::table( Schema::SERVICES ), $letter, $id ) );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table The full table name.
	 */
	private static function tableExists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema read during the migration.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  The full table name.
	 * @param string $column The column.
	 */
	private static function columnExists( string $table, string $column ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema read during the migration.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
	}

	/**
	 * Whether a table has an index.
	 *
	 * @param string $table The full table name.
	 * @param string $index The index.
	 */
	private static function indexExists( string $table, string $index ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a schema read during the migration.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
	}
}
