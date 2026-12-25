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
use WaitCast\Access\Retention;
use WaitCast\Bookings\Sources;
use WaitCast\Console\Pauses;
use WaitCast\Database\Schema;
use WaitCast\Follow\Survey;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Push\TicketAlerts;
use WaitCast\Reports\Consolidation;
use WaitCast\Reports\FigureRetention;
use WaitCast\Security\RateWindow;
use WaitCast\Settings;

/**
 * Closes past days, keeps their figures and deletes old tickets.
 *
 * Once a day, in this order:
 * 0. a day closed from the console whose Undo window passed is settled, and
 *    a past day's waiting tickets are carried to the location's next open
 *    day where its default (the Normal queue block's `leftover`, #365), or
 *    the mode chosen when the day was
 *    closed, says carry ({@see DayClose}, #349); a booking's ticket or one
 *    carried before is not;
 * 1. a ticket of a past day still issued or called becomes unattended. A
 *    day is past for a location once its working day turned over
 *    ({@see LocationDay}, #348): a location that turns over after the run's
 *    time keeps its earlier day, its tickets and its counter until a run
 *    just after its turnover ({@see Turnover}, #522), which closes and
 *    counts it;
 * 2. an operator's pause left open on a past day ends at the last second of
 *    that day (#202), a desk opened on a past day is closed (#209), and every past day still in the ticket and pause
 *    tables is counted again whole into the report figures
 *    ({@see Consolidation}), so a run that repeats or a day that was missed
 *    changes nothing but what it should;
 * 3. tickets older than {@see RETENTION_DAYS} are deleted, with them the
 *    names, and the counters of past days;
 * 4. a device not seen for {@see Settings::revokeIdle()} days is revoked,
 *    with no one named as the revoker (#78); a device never seen counts from
 *    its pairing;
 * 5. a device revoked more than {@see REVOKED_DAYS} ago is deleted, with its
 *    health report (#76). WaitCast → Devices shows each revoked device the
 *    date it leaves;
 * 6. pauses older than {@see RETENTION_DAYS} are deleted, as tickets are;
 * 7. a satisfaction comment older than {@see Survey::COMMENT_DAYS} is
 *    cleared (#221); its score stays;
 * 8. the report figures and the scores of a day older than
 *    {@see FigureRetention::DAYS} are deleted (#656), the days the report screen
 *    can no longer read.
 *
 * Step 2 always runs before step 3, so a day is consolidated before its
 * tickets go even when the job did not run for weeks. The figures hold no
 * ticket's name: counts and seconds per day, location, service, hour,
 * operator and desk.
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
	 * @return array{carried: int, unattended: int, noshows: int, consolidated: int, deleted: int, idle: int, devices: int, pauses_ended: int, pauses_deleted: int, desks_closed: int, comments_cleared: int, figures_deleted: int, access_entries_deleted: int, access_visitors_deleted: int, access_photos_deleted: int, rate_windows_deleted: int, alerts_deleted: int} What changed.
	 */
	public static function run( int $now ): array {
		global $wpdb;
		$local   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$today   = $local->format( 'Y-m-d' );
		$cutoff  = $local->sub( new DateInterval( 'P' . self::RETENTION_DAYS . 'D' ) )->format( 'Y-m-d' );
		$tickets = Schema::table( Schema::TICKETS );

		// A location still before its turnover keeps its earlier day open
		// (#348): nothing of that day is closed or counted until a later run.
		$held                  = LocationDay::held( $now );
		list( $closed, $args ) = LocationDay::closedSql( $today, $held );

		// A close past its Undo window is applied, then a past day's
		// leftovers go to the next open day where they are carried (#349).
		DayClose::settleDue( $now );
		$carried = DayClose::carryLeftovers( $now );

		// What the bulk write is about to move is read first only while
		// someone listens for ticket moves (#487).
		$leaving = array();
		if ( TicketEvents::heard() ) {
			$sql = 'SELECT id, status FROM %i WHERE ' . $closed . " AND status IN ('issued', 'called') ORDER BY id";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, read right before the bulk write below; $sql holds placeholders only, every value goes through prepare().
			$leaving = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $tickets ), $args ) ), ARRAY_A );
		}
		$sql = 'UPDATE %i SET status = %s WHERE ' . $closed . " AND status IN ('issued', 'called')";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$unattended = (int) $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $tickets, TicketService::STATUS_UNATTENDED ), $args ) ) );
		foreach ( $leaving as $row ) {
			TicketEvents::fire( (int) $row['id'], TicketEvents::UNATTENDED, (string) $row['status'] );
		}

		// A booking whose closed day ended without a finished ticket is a
		// no-show its source hears of once (#488), before the day's rows go.
		list( $closed_t, $args_t ) = LocationDay::closedSql( $today, $held, 't.' );
		$noshows                   = 0;
		foreach ( TicketNotices::unreportedNoShows( $closed_t, $args_t ) as $booking ) {
			// Another run that got here first already told it (#709).
			if ( ! TicketNotices::markNoShowSent( $booking['source_ref'], $booking['day'] ) ) {
				continue;
			}
			Sources::absent( $booking['source_ref'] );
			++$noshows;
		}

		// A pause nobody resumed ends with its day (#202), before the day is counted.
		$midnight     = $local->setTime( 0, 0 );
		$ended        = Pauses::endStale( $now );
		$desks        = Desks::closeStale( $now );
		$consolidated = Consolidation::run( $today, $midnight->getTimestamp(), $held );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk; nothing here is read from or kept in a cache.
		$deleted = 0;
		do {
			$batch    = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s ORDER BY id LIMIT %d', $tickets, $cutoff, self::DELETE_BATCH ) );
			$deleted += $batch;
		} while ( self::DELETE_BATCH === $batch );

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// A held day keeps its counter, so its numbering goes on.
		$sql = 'DELETE FROM %i WHERE ' . $closed;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, array_merge( array( Schema::table( Schema::SEQUENCES ) ), $args ) ) );

		// Through the model, which retires the cached reads device
		// authentication goes through.
		$idle    = Devices::revokeIdle( $now - Settings::revokeIdle() * DAY_IN_SECONDS, $now );
		$devices = Devices::purgeRevoked( self::revokedCutoff( $now ) );

		// Pauses live as long as tickets (#202), a working day whole (#348).
		$later = array();
		foreach ( array_keys( LocationDay::late() ) as $location ) {
			$later[ $location ] = LocationDay::start( $location, $cutoff );
		}
		$purged = Pauses::purge( $midnight->sub( new DateInterval( 'P' . self::RETENTION_DAYS . 'D' ) )->getTimestamp(), $later );

		$comments = Survey::clearComments( $now );

		$figures = FigureRetention::purge( $today );

		$access = Retention::purge( $now );

		// The attempt limits' ended windows (#703).
		$windows = RateWindow::purge( $now );

		// The follow page's push subscriptions whose ticket ended (#746),
		// after the day's leftovers were closed above.
		$alerts = TicketAlerts::sweep();

		return array(
			'carried'                 => $carried,
			'unattended'              => $unattended,
			'noshows'                 => $noshows,
			'consolidated'            => $consolidated,
			'deleted'                 => $deleted,
			'idle'                    => $idle,
			'devices'                 => $devices,
			'pauses_ended'            => $ended,
			'pauses_deleted'          => $purged,
			'desks_closed'            => $desks,
			'comments_cleared'        => $comments,
			'figures_deleted'         => $figures,
			'access_entries_deleted'  => $access['entries'],
			'access_visitors_deleted' => $access['visitors'],
			'access_photos_deleted'   => $access['photos'],
			'rate_windows_deleted'    => $windows,
			'alerts_deleted'          => $alerts,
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
