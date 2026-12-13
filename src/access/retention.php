<?php
/**
 * How long an access record is kept.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Model\Devices;
use WP_Error;

/**
 * Each issuer that records access keeps its entries for a number of days
 * (#378): 90 to 366, 90 by default. A record never outlives the audit that
 * covers it: Free Form Certificate's activity log keeps WaitCast's entries
 * for the days `ffc_external_activity_retention_days` answers (0 while
 * nothing audits them), so a retention above that is refused on save and
 * capped when the daily job deletes.
 *
 * The daily job deletes an issuer's entries older than its retention, then
 * every visitor left with no entry, photo files first, then every previous
 * photo whose seven days are over ({@see PhotoVersions}). An entry whose
 * issuer was deleted keeps the default.
 */
final class Retention {

	/**
	 * The key in the device's settings.
	 */
	public const KEY = 'access_retention';

	/**
	 * The key of the confirmation a lowered retention asks for.
	 */
	public const CONFIRM_KEY = 'access_retention_confirm';

	/**
	 * Fewest days.
	 */
	public const MIN = 90;

	/**
	 * Most days.
	 */
	public const MAX = 366;

	/**
	 * Days when nothing is set.
	 */
	public const DEFAULT = 90;

	/**
	 * Free Form Certificate's filter for how long its log keeps WaitCast's entries.
	 */
	public const AUDIT_FILTER = 'ffc_external_activity_retention_days';

	/**
	 * Rows deleted or read at once.
	 */
	public const BATCH = 500;

	/**
	 * A visitor younger than this may still be waiting for its entry.
	 */
	public const ORPHAN_GRACE = DAY_IN_SECONDS;

	/**
	 * The retention an issuer has, in days.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 */
	public static function days( array $device ): int {
		$settings = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$days     = is_array( $settings ) ? ( $settings[ self::KEY ] ?? null ) : null;
		return is_int( $days ) && $days >= self::MIN && $days <= self::MAX ? $days : self::DEFAULT;
	}

	/**
	 * The days Free Form Certificate's log keeps WaitCast's entries, 0 while
	 * nothing audits them (its log or its item off, or the plugin absent).
	 */
	public static function audit(): int {
		$days = apply_filters( 'ffc_external_activity_retention_days', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which answers its log's retention.
		return is_int( $days ) && $days > 0 ? $days : 0;
	}

	/**
	 * The retention the daily job applies: the issuer's, never past the audit.
	 *
	 * @param array<string, mixed>|null $device The issuer's row, or null when it was deleted.
	 */
	public static function effective( ?array $device ): int {
		$days  = null === $device ? self::DEFAULT : self::days( $device );
		$audit = self::audit();
		return $audit > 0 ? min( $days, $audit ) : $days;
	}

	/**
	 * Check a retention to save.
	 *
	 * @param mixed $days The posted value.
	 * @return int|WP_Error The days, or why not.
	 */
	public static function check( mixed $days ): int|WP_Error {
		$days = is_int( $days ) || ( is_string( $days ) && ctype_digit( $days ) ) ? (int) $days : 0;
		if ( $days < self::MIN || $days > self::MAX ) {
			return new WP_Error(
				'waitcast_access_retention',
				/* translators: 1: fewest days, 2: most days. */
				sprintf( __( 'Keep the records between %1$d and %2$d days.', 'waitcast' ), self::MIN, self::MAX ),
				array( 'status' => 400 )
			);
		}
		$audit = self::audit();
		if ( 0 === $audit ) {
			return new WP_Error(
				'waitcast_access_unaudited',
				__( 'Free Form Certificate\'s activity log is not keeping WaitCast\'s entries. Turn on the activity log and its "Entries from other plugins" item in Free Form Certificate → Settings → Advanced.', 'waitcast' ),
				array( 'status' => 400 )
			);
		}
		if ( $days > $audit ) {
			return new WP_Error(
				'waitcast_access_over_audit',
				/* translators: %d: the days Free Form Certificate's activity log keeps entries. */
				sprintf( __( 'Free Form Certificate\'s activity log keeps entries for %d days, and a record cannot outlive its audit. Keep the records for fewer days, or raise Log Retention in Free Form Certificate → Settings → Advanced.', 'waitcast' ), $audit ),
				array( 'status' => 400 )
			);
		}
		return $days;
	}

	/**
	 * Store an issuer's retention, already checked.
	 *
	 * @param int $id   The issuer's id.
	 * @param int $days The days.
	 */
	public static function save( int $id, int $days ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$settings = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$settings = is_array( $settings ) ? $settings : array();

		$settings[ self::KEY ] = $days;
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $settings ) ) );
	}

	/**
	 * Delete what is past its retention.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array{entries: int, visitors: int, photos: int} How many rows went, and previous photos (#379).
	 */
	public static function purge( int $now ): array {
		$entries = 0;
		foreach ( Records::entryIssuers() as $issuer ) {
			$before = $now - self::effective( Devices::find( $issuer ) ) * DAY_IN_SECONDS;
			do {
				$batch    = Records::deleteEntriesBefore( $issuer, $before, self::BATCH );
				$entries += $batch;
			} while ( self::BATCH === $batch );
		}

		$visitors = 0;
		do {
			$orphans = Records::orphanVisitors( $now - self::ORPHAN_GRACE, self::BATCH );
			$read    = count( $orphans );
			foreach ( $orphans as $orphan ) {
				// The file first: a row left behind is found again tomorrow, a file is not.
				foreach ( array( $orphan['photo_file'], $orphan['previous_photo_file'] ) as $file ) {
					if ( '' !== $file ) {
						PhotoStore::delete( $file );
					}
				}
				Records::deleteVisitor( $orphan['id'] );
				++$visitors;
			}
		} while ( self::BATCH === $read );

		return array(
			'entries'  => $entries,
			'visitors' => $visitors,
			'photos'   => PhotoVersions::purge( $now ),
		);
	}
}
