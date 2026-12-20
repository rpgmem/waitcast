<?php
/**
 * Panels that play their screen list together.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * A sync group (#651): panels of one location that derive their screen list's
 * position from the site's clock instead of each one's own timer, so they
 * show the same item at the same moment (`sync`), or stay apart by an equal
 * share of the round (`spread`).
 *
 * A panel belongs to one group at most, through its `sync_group_id` column.
 * A member is an active panel at the group's location: a revoked panel or
 * one moved to another location leaves the group without a write, and a
 * group with fewer than two members plays as each panel alone.
 *
 * @phpstan-type Sync array{group: int, mode: string, index: int, count: int, members: list<int>}
 */
final class SyncGroups extends TableRepository {

	protected const TABLE = Schema::SYNC_GROUPS;

	/**
	 * Every panel of the group shows the same item.
	 */
	public const MODE_SYNC = 'sync';

	/**
	 * The panels are an equal share of the round apart.
	 */
	public const MODE_SPREAD = 'spread';

	public const MODES = array( self::MODE_SYNC, self::MODE_SPREAD );

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'label'       => array(
			'type'    => 'string',
			'max'     => 50,
			'pattern' => '/\S/',
		),
		'mode'        => array(
			'type'    => 'enum',
			'values'  => self::MODES,
			'default' => self::MODE_SYNC,
		),
	);

	/**
	 * Delete a group; its panels leave it and play alone.
	 *
	 * @param int $id Row id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		foreach ( Devices::where( array( 'sync_group_id' => $id ) ) as $device ) {
			Devices::update( (int) $device['id'], array( 'sync_group_id' => null ) );
		}
		return parent::delete( $id );
	}

	/**
	 * The group's members: its active panels at its location, by id, which
	 * is the order every member counts its place in.
	 *
	 * @param array<string, mixed> $group The group's row.
	 * @return list<array<string, mixed>>
	 */
	public static function members( array $group ): array {
		$rows = Devices::where(
			array(
				'sync_group_id' => (int) $group['id'],
				'location_id'   => (int) $group['location_id'],
				'kind'          => Devices::KIND_PANEL,
			)
		);
		return array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => null === $row['revoked_at']
			)
		);
	}

	/**
	 * What a panel needs to play with its group, or null when it plays
	 * alone: it is in no group, it is not a member, or the group has fewer
	 * than two members.
	 *
	 * @param array<string, mixed> $device The panel's row.
	 * @return Sync|null
	 */
	public static function of( array $device ): ?array {
		$id = (int) ( $device['sync_group_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		$group = self::find( $id );
		if ( null === $group ) {
			return null;
		}
		$members = array_map( static fn( array $row ): int => (int) $row['id'], self::members( $group ) );
		$index   = array_search( (int) $device['id'], $members, true );
		if ( false === $index || count( $members ) < 2 ) {
			return null;
		}
		return array(
			'group'   => $id,
			'mode'    => (string) $group['mode'],
			'index'   => $index,
			'count'   => count( $members ),
			'members' => $members,
		);
	}
}
