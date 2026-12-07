<?php
/**
 * The daily job.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Console\Pauses;
use WaitCast\Database\Schema;
use WaitCast\Model\Devices;
use WaitCast\Settings;

/**
 * Closes past days, keeps their figures and deletes old tickets.
 *
 * Once a day, in this order:
 * 1. a ticket of a past day still issued or called becomes unattended;
 * 2. every past day still in the ticket table is consolidated into
 *    `waitcast_daily_stats`, recomputed whole, so a run that repeats or a day
 *    that was missed changes nothing but what it should;
 * 3. tickets older than {@see RETENTION_DAYS} are deleted, with them the
 *    names, and the counters of past days;
 * 4. a device not seen for {@see Settings::revokeIdle()} days is revoked,
 *    with no one named as the revoker (#78); a device never seen counts from
 *    its pairing;
 * 5. a device revoked more than {@see REVOKED_DAYS} ago is deleted, with its
 *    health report (#76). WaitCast → Devices shows each revoked device the
 *    date it leaves;
 * 6. an operator's pause left open on a past day ends at the last second of
 *    that day (#202);
 * 7. pauses older than {@see RETENTION_DAYS} are deleted, as tickets are.
 *
 * Step 2 always runs before step 3, so a day is consolidated before its
 * tickets go even when the job did not run for weeks. The figures hold no
 * personal data: counts and seconds per day, location and service.
 */
final class DailyJob {

	/**
	 * The WP-Cron hook.
	 */
	public const HOOK = 'waitcast_daily';

	/**
	 * How long a ticket, and the name in it, is kept.
	 */
	public const RETENTION_DAYS = 30;

	/**
	 * How long a revoked device stays listed, in days. Nothing reads a
	 * revoked device's row: its token is refused from the moment it is
	 * revoked, so the wait only lets a manager see what was revoked.
	 */
	public const REVOKED_DAYS = 30;

	/**
	 * How many rows one DELETE removes, so a long backlog never holds a lock
	 * for long.
	 */
	private const DELETE_BATCH = 1000;

	/**
	 * Hook the job, and schedule it on `init` when it is not: an update from
	 * GitHub runs no activation hook, and WP-Cron loses an event a failed
	 * save drops. Checking costs one read of the autoloaded cron option.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedule the job daily at 00:15 in the site's timezone, after midnight
	 * has closed the day.
	 */
	public static function schedule(): void {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		$next = new DateTimeImmutable( 'tomorrow 00:15', wp_timezone() );
		wp_schedule_event( $next->getTimestamp(), 'daily', self::HOOK );
	}

	/**
	 * Remove the schedule. The deactivation hook, and uninstall's.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The cron callback. WordPress passes an empty string to a hook fired
	 * with no arguments, so the moment is taken here rather than as a
	 * parameter.
	 */
	public static function handle(): void {
		self::run( time() );
	}

	/**
	 * Run the steps for a moment.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array{unattended: int, consolidated: int, deleted: int, idle: int, devices: int, pauses_ended: int, pauses_deleted: int} What changed.
	 */
	public static function run( int $now ): array {
		global $wpdb;
		$local   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$today   = $local->format( 'Y-m-d' );
		$cutoff  = $local->sub( new DateInterval( 'P' . self::RETENTION_DAYS . 'D' ) )->format( 'Y-m-d' );
		$tickets = Schema::table( Schema::TICKETS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk; nothing here is read from or kept in a cache.
		$unattended = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s WHERE day < %s AND status IN ('issued', 'called')",
				$tickets,
				TicketService::STATUS_UNATTENDED,
				$today
			)
		);

		// GREATEST keeps an unsigned subtraction from going below zero, which
		// MySQL refuses rather than wraps.
		$consolidated = (int) $wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO %i (day, location_id, service_id, issued, served, absent, unattended, wait_seconds, wait_count, service_seconds, service_count)
				SELECT day, location_id, service_id,
					COUNT(*),
					SUM(status = 'finished'),
					SUM(status = 'absent'),
					SUM(status = 'unattended'),
					COALESCE(SUM(IF(called_at IS NULL, 0, GREATEST(called_at, issued_at) - issued_at)), 0),
					SUM(called_at IS NOT NULL),
					COALESCE(SUM(IF(status = 'finished' AND called_at IS NOT NULL AND finished_at IS NOT NULL, GREATEST(finished_at, called_at) - called_at, 0)), 0),
					SUM(status = 'finished' AND called_at IS NOT NULL AND finished_at IS NOT NULL)
				FROM %i WHERE day < %s GROUP BY day, location_id, service_id",
				Schema::table( Schema::DAILY_STATS ),
				$tickets,
				$today
			)
		);

		$deleted = 0;
		do {
			$batch    = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s ORDER BY id LIMIT %d', $tickets, $cutoff, self::DELETE_BATCH ) );
			$deleted += $batch;
		} while ( self::DELETE_BATCH === $batch );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Schema::table( Schema::SEQUENCES ), $today ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Through the model, which retires the cached reads device
		// authentication goes through.
		$idle    = Devices::revokeIdle( $now - Settings::revokeIdle() * DAY_IN_SECONDS, $now );
		$devices = Devices::purgeRevoked( self::revokedCutoff( $now ) );

		// A pause nobody resumed ends with its day; pauses live as long as tickets (#202).
		$midnight = $local->setTime( 0, 0 );
		$ended    = Pauses::endStale( $midnight->getTimestamp() );
		$purged   = Pauses::purge( $midnight->sub( new DateInterval( 'P' . self::RETENTION_DAYS . 'D' ) )->getTimestamp() );

		return array(
			'unattended'     => $unattended,
			'consolidated'   => $consolidated,
			'deleted'        => $deleted,
			'idle'           => $idle,
			'devices'        => $devices,
			'pauses_ended'   => $ended,
			'pauses_deleted' => $purged,
		);
	}

	/**
	 * The moment a device revoked at a given moment leaves the list.
	 *
	 * @param int $revoked_at When it was revoked, Unix UTC seconds.
	 * @return int Unix UTC seconds.
	 */
	public static function revokedUntil( int $revoked_at ): int {
		return $revoked_at + self::REVOKED_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * A device revoked at or before this moment is deleted.
	 *
	 * @param int $now Unix UTC seconds.
	 */
	private static function revokedCutoff( int $now ): int {
		return $now - self::REVOKED_DAYS * DAY_IN_SECONDS;
	}
}
