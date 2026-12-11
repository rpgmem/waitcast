<?php
/**
 * Moves the call order off the queues and locations.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Model\Locations;
use WaitCast\Queue\CallOrder;

/**
 * The one-shot step of schema revision 30 (#365): the call order's settings
 * leave the queue rows (`priority_order`, `priority_ratio`,
 * `return_position`, `return_after`) and the location rows (`absent_mode`,
 * `absent_returns`, `absent_window`, `absent_caller`, `leftover_mode`) for
 * {@see CallOrder}, and those columns are dropped.
 *
 * - **The general order** takes the combination of priority rule and return
 *   place most queues used, and the absent settings and leftover mode most
 *   locations used (among those that let operators mark absent, for the
 *   absent settings); a tie goes to the first found.
 * - **A location** whose queues all used another combination, or whose own
 *   absent or leftover settings differ, gets an order of its own. A location
 *   whose queues disagreed among themselves takes its first queue's (by
 *   position) and is recorded in {@see CallOrder::MIXED_OPTION}.
 * - **`absent_mode`** splits: `see` and `return` turn on `absent_marking`,
 *   and `return` alone keeps the Returned block enabled. A location that did
 *   not mark absent keeps the general Returned settings, which nothing reads
 *   there.
 * - **The return place** was counted in calls and is now a position, on
 *   purpose (#364): `next` becomes `first`, `second` stays `second`, `after`
 *   N becomes `nth` N+1, `end` stays `end`.
 * - **`leftover_mode`** becomes the Normal queue block's `leftover`.
 * - **Tickets.** Every call made so far counts as the Normal queue block's,
 *   and a returned ticket still waiting has nobody to wait behind, so it is
 *   due at once: its old count of calls has no position to become.
 *
 * It runs from {@see Migrator::install()} after the schema, and only while
 * the old columns are there, so it is done once and a fresh install skips
 * it. It writes the options and rows before it drops a column, so a run cut
 * short is run again whole.
 *
 * @phpstan-type OldQueue array{id: int, location_id: int, position: int, priority_order: string, priority_ratio: int, return_position: string, return_after: int}
 * @phpstan-type OldLocation array{id: int, absent_mode: string, absent_returns: int, absent_window: int, absent_caller: string, leftover_mode: string}
 * @phpstan-type Plan array{general: list<array<string, mixed>>, own: array<int, list<array<string, mixed>>>, mixed: list<int>, marking: array<int, bool>}
 */
final class CallOrderMigration {

	/**
	 * The columns that leave, by table.
	 */
	public const DROPPED = array(
		Schema::QUEUES    => array( 'priority_order', 'priority_ratio', 'return_position', 'return_after' ),
		Schema::LOCATIONS => array( 'absent_mode', 'absent_returns', 'absent_window', 'absent_caller', 'leftover_mode' ),
		Schema::TICKETS   => array( 'return_calls' ),
	);

	/**
	 * Move the settings, when the old columns are still there.
	 *
	 * @return bool Whether there was anything to move.
	 */
	public static function run(): bool {
		global $wpdb;
		$queue_columns    = self::columns( Schema::QUEUES );
		$location_columns = self::columns( Schema::LOCATIONS );
		if ( ! in_array( 'priority_order', $queue_columns, true ) ) {
			self::drop();
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, read once by a one-shot migration.
		$queues    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY location_id, position, id', Schema::table( Schema::QUEUES ) ), ARRAY_A );
		$locations = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( Schema::LOCATIONS ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$plan = self::plan(
			array_values( array_map( array( self::class, 'oldQueue' ), is_array( $queues ) ? $queues : array() ) ),
			array_values(
				array_map(
					static fn( array $row ): array => self::oldLocation( $row, $location_columns ),
					is_array( $locations ) ? $locations : array()
				)
			)
		);
		self::write( $plan );
		self::drop();
		return true;
	}

	/**
	 * The orders the old settings make. Pure, so each case is tested
	 * without a database.
	 *
	 * @param array $queues    Every queue.
	 * @param array $locations Every location.
	 * @phpstan-param list<OldQueue> $queues
	 * @phpstan-param list<OldLocation> $locations
	 * @return Plan
	 */
	public static function plan( array $queues, array $locations ): array {
		usort( $queues, static fn( array $a, array $b ): int => array( $a['location_id'], $a['position'], $a['id'] ) <=> array( $b['location_id'], $b['position'], $b['id'] ) );
		$by_location = array();
		foreach ( $queues as $queue ) {
			$by_location[ $queue['location_id'] ][] = $queue;
		}

		// The queues' combination: most queues' wins.
		$general = self::common( array_map( array( self::class, 'queueCombo' ), $queues ) ) ?? self::queueCombo( self::oldQueue( array() ) );

		// The absent settings: most of the locations that marked absent.
		$marking           = array_filter( $locations, static fn( array $location ): bool => 'off' !== $location['absent_mode'] );
		$absent            = self::common( array_map( array( self::class, 'absentCombo' ), array_values( $marking ) ) ) ?? self::absentCombo( self::oldLocation( array(), array() ) );
		$absent['enabled'] = array() === $marking ? true : $absent['enabled'];
		$leftover          = self::common( array_map( static fn( array $location ): string => $location['leftover_mode'], $locations ) ) ?? Locations::LEFTOVER_DISCARD;

		$plan = array(
			'general' => self::order( $general, $absent, $leftover ),
			'own'     => array(),
			'mixed'   => array(),
			'marking' => array(),
		);
		foreach ( $locations as $location ) {
			$id    = $location['id'];
			$mine  = $by_location[ $id ] ?? array();
			$combo = array() === $mine ? $general : self::queueCombo( $mine[0] );
			if ( count( array_unique( array_map( static fn( array $queue ): string => (string) wp_json_encode( self::queueCombo( $queue ) ), $mine ) ) ) > 1 ) {
				$plan['mixed'][] = $id;
			}
			$marks = 'off' !== $location['absent_mode'];
			$order = self::order( $combo, $marks ? self::absentCombo( $location ) : $absent, $location['leftover_mode'] );

			$plan['marking'][ $id ] = $marks;
			if ( $order !== $plan['general'] ) {
				$plan['own'][ $id ] = $order;
			}
		}
		return $plan;
	}

	/**
	 * An order from the old settings, the other blocks at their defaults.
	 *
	 * @param array{priority: string, ratio: int, position: string, nth: int}     $queue    The queues' combination.
	 * @param array{enabled: bool, max_returns: int, window: int, caller: string} $absent The absent settings.
	 * @param string                                                              $leftover The leftover mode.
	 * @return list<array<string, mixed>>
	 */
	private static function order( array $queue, array $absent, string $leftover ): array {
		$order = array();
		foreach ( CallOrder::defaults() as $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$block = array(
					'enabled'     => $absent['enabled'],
					'position'    => $queue['position'],
					'nth'         => $queue['nth'],
					'max_returns' => $absent['max_returns'],
					'window'      => $absent['window'],
					'caller'      => $absent['caller'],
				) + $block;
			}
			if ( CallOrder::NORMAL === $block['id'] ) {
				$block = array(
					'priority' => $queue['priority'],
					'ratio'    => $queue['ratio'],
					'leftover' => $leftover,
				) + $block;
			}
			$order[] = $block;
		}
		return CallOrder::sanitize( $order );
	}

	/**
	 * A queue's combination of priority rule and return place, as the
	 * blocks hold them.
	 *
	 * @param array $queue The queue.
	 * @phpstan-param OldQueue $queue
	 * @return array{priority: string, ratio: int, position: string, nth: int}
	 */
	private static function queueCombo( array $queue ): array {
		$ratio = 'ratio' === $queue['priority_order'];
		$after = max( CallOrder::NTH_MIN, min( CallOrder::NTH_MAX, $queue['return_after'] + 1 ) );
		return array(
			'priority' => $ratio ? CallOrder::PRIORITY_RATIO : CallOrder::PRIORITY_ALWAYS,
			'ratio'    => $ratio ? $queue['priority_ratio'] : CallOrder::RATIO_DEFAULT,
			'position' => match ( $queue['return_position'] ) {
				'next'  => CallOrder::RETURN_FIRST,
				'after' => CallOrder::RETURN_NTH,
				'end'   => CallOrder::RETURN_END,
				default => CallOrder::RETURN_SECOND,
			},
			'nth'      => 'after' === $queue['return_position'] ? $after : CallOrder::NTH_DEFAULT,
		);
	}

	/**
	 * A location's absent settings, as the Returned block holds them.
	 *
	 * @param array $location The location.
	 * @phpstan-param OldLocation $location
	 * @return array{enabled: bool, max_returns: int, window: int, caller: string}
	 */
	private static function absentCombo( array $location ): array {
		return array(
			'enabled'     => 'return' === $location['absent_mode'],
			'max_returns' => $location['absent_returns'],
			'window'      => $location['absent_window'],
			'caller'      => CallOrder::CALLER_DESK === $location['absent_caller'] ? CallOrder::CALLER_DESK : CallOrder::CALLER_ANY,
		);
	}

	/**
	 * The value most of a list holds, the first found on a tie; null for
	 * an empty list.
	 *
	 * @template T
	 * @param array $values The values.
	 * @phpstan-param list<T> $values
	 * @return T|null
	 */
	private static function common( array $values ): mixed {
		$counts = array();
		$first  = array();
		foreach ( $values as $value ) {
			$key = (string) wp_json_encode( $value );
			if ( ! isset( $counts[ $key ] ) ) {
				$counts[ $key ] = 0;
				$first[ $key ]  = $value;
			}
			++$counts[ $key ];
		}
		$best = null;
		foreach ( $counts as $key => $count ) {
			if ( null === $best || $count > $counts[ $best ] ) {
				$best = $key;
			}
		}
		return null === $best ? null : $first[ $best ];
	}

	/**
	 * A queue row as the old columns held it, each at its old default when
	 * missing.
	 *
	 * @param array<string, mixed> $row The row.
	 * @return OldQueue
	 */
	private static function oldQueue( array $row ): array {
		return array(
			'id'              => (int) ( $row['id'] ?? 0 ),
			'location_id'     => (int) ( $row['location_id'] ?? 0 ),
			'position'        => (int) ( $row['position'] ?? 0 ),
			'priority_order'  => (string) ( $row['priority_order'] ?? 'always' ),
			'priority_ratio'  => max( CallOrder::RATIO_MIN, min( CallOrder::RATIO_MAX, (int) ( $row['priority_ratio'] ?? CallOrder::RATIO_DEFAULT ) ) ),
			'return_position' => (string) ( $row['return_position'] ?? 'second' ),
			'return_after'    => (int) ( $row['return_after'] ?? 3 ),
		);
	}

	/**
	 * A location row as the old columns held it, each at its old default
	 * when missing.
	 *
	 * @param array<string, mixed> $row     The row.
	 * @param array                $columns The table's columns.
	 * @phpstan-param list<string> $columns
	 * @return OldLocation
	 */
	private static function oldLocation( array $row, array $columns ): array {
		$value = static fn( string $column, mixed $fallback ): mixed => in_array( $column, $columns, true ) && isset( $row[ $column ] ) ? $row[ $column ] : $fallback;
		$mode  = (string) $value( 'absent_mode', 'off' );
		return array(
			'id'             => (int) ( $row['id'] ?? 0 ),
			'absent_mode'    => in_array( $mode, array( 'see', 'return' ), true ) ? $mode : 'off',
			'absent_returns' => max( 1, min( CallOrder::RETURNS_MAX, (int) $value( 'absent_returns', 1 ) ) ),
			'absent_window'  => max( 0, min( CallOrder::WINDOW_MAX, (int) $value( 'absent_window', 0 ) ) ),
			'absent_caller'  => (string) $value( 'absent_caller', CallOrder::CALLER_ANY ),
			'leftover_mode'  => Locations::LEFTOVER_CARRY === $value( 'leftover_mode', '' ) ? Locations::LEFTOVER_CARRY : Locations::LEFTOVER_DISCARD,
		);
	}

	/**
	 * Store a plan: the general order, each location's own and its absent
	 * marking, the mixed locations, and the tickets' blocks.
	 *
	 * @param array $plan The plan.
	 * @phpstan-param Plan $plan
	 */
	private static function write( array $plan ): void {
		global $wpdb;
		CallOrder::saveGeneral( $plan['general'] );
		CallOrder::recordMixed( $plan['mixed'] );
		$table = Schema::table( Schema::LOCATIONS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written once by a one-shot migration; the repositories' caches are retired below.
		foreach ( $plan['marking'] as $id => $marks ) {
			$own = $plan['own'][ $id ] ?? null;
			$wpdb->update(
				$table,
				array(
					'absent_marking' => $marks ? 1 : 0,
					'call_order'     => null === $own ? null : (string) wp_json_encode( $own ),
				),
				array( 'id' => $id ),
				array( '%d', '%s' ),
				array( '%d' )
			);
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET call_block = %s WHERE called_at IS NOT NULL AND call_block = ''", Schema::table( Schema::TICKETS ), CallOrder::NORMAL ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::LOCATIONS );
	}

	/**
	 * Drop whichever of the old columns are still there.
	 */
	private static function drop(): void {
		global $wpdb;
		foreach ( self::DROPPED as $table => $columns ) {
			$present = array_values( array_intersect( $columns, self::columns( $table ) ) );
			if ( array() === $present ) {
				continue;
			}
			$sql = 'ALTER TABLE %i ' . implode( ', ', array_fill( 0, count( $present ), 'DROP COLUMN %i' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table; dbDelta() never drops a column, and $sql holds placeholders only.
			$wpdb->query( $wpdb->prepare( $sql, array_merge( array( Schema::table( $table ) ), $present ) ) );
		}
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::QUEUES );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::LOCATIONS );
	}

	/**
	 * A table's columns.
	 *
	 * @param string $table One of the {@see Schema} constants.
	 * @return list<string>
	 */
	private static function columns( string $table ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table's shape, read by a one-shot migration.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( $table ) ) );
		return array_values( array_map( 'strval', is_array( $columns ) ? $columns : array() ) );
	}
}
