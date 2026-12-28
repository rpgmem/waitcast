<?php
/**
 * Paired devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Panel\Signal;
use WP_Error;

/**
 * A kiosk with no account, bound to a location: an issuer or a panel.
 *
 * The device holds a token; the table holds its SHA-256 only. During a
 * rotation the next token's hash waits in `next_token_hash` until the device
 * first uses it, and the one it replaced stays in `previous_token_hash` for
 * the requests already in flight. Every change of token goes through a
 * conditional update here, so two overlapping requests cannot both rotate.
 *
 * @phpstan-type Device array{id: int, location_id: int, kind: string, label: string, token_hash: string, next_token_hash: string|null, previous_token_hash: string|null, rotated_at: int, paired_by: int|null, paired_at: int, revoked_at: int|null, revoked_by: int|null, last_seen_at: int|null, health: string|null, settings: string|null, sync_group_id: int|null}
 */
final class Devices extends TableRepository {

	protected const TABLE = Schema::DEVICES;

	public const KIND_ISSUER = 'issuer';
	public const KIND_PANEL  = 'panel';
	public const KINDS       = array( self::KIND_ISSUER, self::KIND_PANEL );

	/**
	 * A token hash: SHA-256, in lowercase hex.
	 */
	public const HASH_PATTERN = '/^[0-9a-f]{64}$/';

	protected const COLUMNS = array(
		'location_id'         => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'kind'                => array(
			'type'   => 'enum',
			'values' => self::KINDS,
		),
		'label'               => array(
			'type'    => 'string',
			'max'     => 50,
			'pattern' => '/\S/',
		),
		'token_hash'          => array(
			'type'    => 'string',
			'max'     => 64,
			'pattern' => self::HASH_PATTERN,
		),
		'next_token_hash'     => array(
			'type'    => 'string',
			'max'     => 64,
			'pattern' => self::HASH_PATTERN,
			'null'    => true,
			'default' => null,
		),
		'previous_token_hash' => array(
			'type'    => 'string',
			'max'     => 64,
			'pattern' => self::HASH_PATTERN,
			'null'    => true,
			'default' => null,
		),
		'rotated_at'          => array( 'type' => 'int' ),
		'paired_by'           => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'paired_at'           => array( 'type' => 'int' ),
		'revoked_at'          => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'revoked_by'          => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'last_seen_at'        => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'health'              => array(
			'type'    => 'string',
			'max'     => 1000,
			'null'    => true,
			'default' => null,
		),
		'settings'            => array(
			'type'    => 'string',
			'max'     => 2000,
			'null'    => true,
			'default' => null,
		),
		'sync_group_id'       => array(
			'type'    => 'int',
			'ref'     => SyncGroups::class,
			'null'    => true,
			'default' => null,
		),
	);

	/**
	 * The columns whose change a paired issuer must see at once (#520): its
	 * settings (what it shows and offers), its location and its revocation.
	 * Health, contact and token rotation are written apart and never mark,
	 * because a device writes them every few minutes.
	 */
	public const SIGNALLED = array( 'location_id', 'settings', 'revoked_at', 'sync_group_id' );

	/**
	 * Update some columns, and mark the change signal of the location the
	 * device left and the one it is at when a {@see self::SIGNALLED} column
	 * changed.
	 *
	 * @param int                  $id   Row id.
	 * @param array<string, mixed> $data Column => value; undeclared keys are ignored.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ): true|WP_Error {
		$before = self::find( $id );
		$done   = parent::update( $id, $data );
		if ( true !== $done || null === $before || ! array_intersect_key( $data, array_flip( self::SIGNALLED ) ) ) {
			return $done;
		}
		$after = self::find( $id );
		if ( null === $after ) {
			return $done;
		}
		foreach ( self::SIGNALLED as $column ) {
			if ( $before[ $column ] !== $after[ $column ] ) {
				Signal::mark( $before['location_id'] );
				Signal::mark( $after['location_id'] );
				break;
			}
		}
		if ( $before['sync_group_id'] !== $after['sync_group_id'] || ( null !== $after['sync_group_id'] && ( $before['location_id'] !== $after['location_id'] || $before['revoked_at'] !== $after['revoked_at'] ) ) ) {
			// A group's members share their screen list (#651).
			Signal::mark( $before['location_id'], Signal::CONTENT );
			Signal::mark( $after['location_id'], Signal::CONTENT );
		}
		return $done;
	}

	/**
	 * A device's settings as the `settings` column stores them (#918): an
	 * accent kept as itself rather than as a six-character `\u00e9` escape,
	 * so the column's limit counts what an operator wrote.
	 *
	 * @param array<array-key, mixed> $settings The settings.
	 * @return string The JSON.
	 */
	public static function encodeSettings( array $settings ): string {
		return (string) wp_json_encode( $settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Replace a device's settings only if they are still what the caller
	 * read, and mark its location's signal when they changed. Used where two
	 * requests must not both act on one value, such as spending a printer
	 * setup code (#599). Compared byte for byte, since the column's
	 * collation ignores case and trailing spaces.
	 *
	 * @param int         $id     Device id.
	 * @param string|null $before The settings as read.
	 * @param string      $after  The settings to write.
	 * @return bool Whether this call wrote them.
	 */
	public static function swapSettings( int $id, ?string $before, string $after ): bool {
		global $wpdb;
		if ( mb_strlen( $after ) > self::COLUMNS['settings']['max'] ) {
			return false;
		}
		$table = Schema::table( self::TABLE );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a conditional write that retires its cache below.
		$done = null === $before
			? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings = %s WHERE id = %d AND settings IS NULL', $table, $after, $id ) )
			: $wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings = %s WHERE id = %d AND CAST(settings AS BINARY) = CAST(%s AS BINARY)', $table, $after, $id, $before ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== (int) $done ) {
			return false;
		}
		self::changed();
		$device = self::find( $id );
		if ( null !== $device ) {
			Signal::mark( $device['location_id'] );
		}
		return true;
	}

	/**
	 * Record the next token's hash, unless one is already waiting. The next
	 * token is derived from the current one, so a second offer names the same
	 * hash and changes nothing.
	 *
	 * @param int    $id   Device id.
	 * @param string $hash The next token's hash.
	 */
	public static function offer( int $id, string $hash ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a conditional write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_token_hash = %s WHERE id = %d AND next_token_hash IS NULL', Schema::table( self::TABLE ), $hash, $id ) );
		if ( $done ) {
			self::changed();
		}
	}

	/**
	 * Make the waiting token the current one, keeping the replaced one as
	 * the previous token.
	 *
	 * @param int    $id   Device id.
	 * @param string $hash The waiting token's hash, which must still be waiting.
	 * @param int    $now  Unix UTC timestamp.
	 * @return bool Whether this call promoted it; false when another request did first.
	 */
	public static function promote( int $id, string $hash, int $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a conditional write that retires its cache below.
		$done = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET previous_token_hash = token_hash, token_hash = next_token_hash, next_token_hash = NULL, rotated_at = %d WHERE id = %d AND next_token_hash = %s', Schema::table( self::TABLE ), $now, $id, $hash ) );
		self::changed();
		return 1 === $done;
	}

	/**
	 * Revoke every active device whose last contact, or its pairing when it
	 * was never seen, is at or before a moment (#78). No one is named as the
	 * revoker, which is how the Devices screen tells it from a manager's.
	 *
	 * @param int $before Unix UTC seconds.
	 * @param int $now    Unix UTC seconds, the moment of revocation.
	 * @return int How many devices were revoked.
	 */
	public static function revokeIdle( int $before, int $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a bulk write that retires its cache below; device authentication reads through that cache.
		$done = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %d, revoked_by = NULL WHERE revoked_at IS NULL AND COALESCE(last_seen_at, paired_at) <= %d', Schema::table( self::TABLE ), $now, $before ) );
		if ( $done > 0 ) {
			self::changed();
		}
		return $done;
	}

	/**
	 * Delete every device revoked at or before a moment (#76).
	 *
	 * @param int $before Unix UTC seconds.
	 * @return int How many devices were deleted.
	 */
	public static function purgeRevoked( int $before ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a bulk delete that retires its cache below.
		$done = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE revoked_at IS NOT NULL AND revoked_at <= %d', Schema::table( self::TABLE ), $before ) );
		if ( $done > 0 ) {
			self::changed();
		}
		return $done;
	}

	/**
	 * Record that a device was seen, unless it was within the interval. The
	 * condition is in the update, so overlapping requests write once.
	 *
	 * @param int $id       Device id.
	 * @param int $now      Unix UTC timestamp.
	 * @param int $interval Seconds between two writes.
	 */
	public static function seen( int $id, int $now, int $interval ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a conditional write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_seen_at = %d WHERE id = %d AND ( last_seen_at IS NULL OR last_seen_at <= %d )', Schema::table( self::TABLE ), $now, $id, $now - $interval ) );
		if ( $done ) {
			self::changed();
		}
	}

	/**
	 * Store what a device reported about itself, which also means it was seen.
	 *
	 * @param int    $id     Device id.
	 * @param string $health The report, as JSON.
	 * @param int    $now    Unix UTC timestamp.
	 */
	public static function report( int $id, string $health, int $now ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET health = %s, last_seen_at = %d WHERE id = %d', Schema::table( self::TABLE ), $health, $now, $id ) );
		self::changed();
	}

	/**
	 * A device that is paired and not revoked, of the kind asked for.
	 *
	 * The one answer to "is this an active panel (or issuer)?" (#681): a
	 * revoked device reads as no device at all, whoever asks.
	 *
	 * @param int    $id   Device id.
	 * @param string $kind One of {@see KINDS}.
	 * @return array<string, mixed>|null The row, or null.
	 */
	public static function active( int $id, string $kind ): ?array {
		$device = self::find( $id );
		if ( null === $device || $kind !== $device['kind'] || null !== $device['revoked_at'] ) {
			return null;
		}
		return $device;
	}

	/**
	 * What a device's row may show outside the server: never a token hash.
	 *
	 * @param array<string, mixed> $device The row, as {@see where()} returns it.
	 * @return array{id: int, location_id: int, kind: string, label: string, paired_at: int, rotated_at: int, revoked_at: int|null}
	 */
	public static function public( array $device ): array {
		return array(
			'id'          => (int) ( $device['id'] ?? 0 ),
			'location_id' => (int) ( $device['location_id'] ?? 0 ),
			'kind'        => (string) ( $device['kind'] ?? '' ),
			'label'       => (string) ( $device['label'] ?? '' ),
			'paired_at'   => (int) ( $device['paired_at'] ?? 0 ),
			'rotated_at'  => (int) ( $device['rotated_at'] ?? 0 ),
			'revoked_at'  => isset( $device['revoked_at'] ) ? (int) $device['revoked_at'] : null,
		);
	}
}
