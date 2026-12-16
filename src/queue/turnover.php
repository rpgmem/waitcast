<?php
/**
 * The daily job's run at a late turnover.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Model\LocationDay;

/**
 * Runs the daily job again just after a location's working day turns over,
 * when that is later than midnight (#348, #522).
 *
 * The daily job runs at 00:15, when a location that turns over later still
 * holds its earlier day: nothing of that day is closed, counted or carried
 * until a run after its turnover. Without this event that was the next
 * night's, a whole day late, and a ticket carried then landed on a day
 * already ending.
 *
 * One single event at a time, at the next late turnover of any location
 * plus {@see self::DELAY}; each run plans the next. So a site where every
 * location turns over at midnight schedules nothing, and one with late
 * turnovers runs once a day per distinct time. The plan is made again when
 * a location changes and by the daily run, which restores a chain WP-Cron
 * lost within a day. The run is the daily job's own {@see DailyJob::run()},
 * which repeats safely; what only the nightly run does (the page captures'
 * refresh) stays on its hook.
 */
final class Turnover {

	/**
	 * The WP-Cron hook.
	 */
	public const HOOK = 'waitcast_turnover';

	/**
	 * How long after the turnover the run comes, in seconds: past the
	 * moment, so the location is surely on its new day.
	 */
	public const DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * Whether a location changed in this request, so the plan is made again
	 * once, at its end.
	 *
	 * @var bool
	 */
	private static bool $changed = false;

	/**
	 * Hook the event, the daily run that plans it again, and the writes to
	 * the locations. The daily run plans after its own steps (priority 20),
	 * on the same moment it ran for.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
		add_action( DailyJob::HOOK, array( self::class, 'replan' ), 20 );
		add_action( 'wp_cache_set_last_changed', array( self::class, 'tableChanged' ) );
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * The event's callback: the daily job's steps, then the next turnover.
	 */
	public static function handle(): void {
		self::runAt( time() );
	}

	/**
	 * Run the daily job's steps for a moment and plan the next turnover.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array<string, int> What the run changed ({@see DailyJob::run()}).
	 */
	public static function runAt( int $now ): array {
		$result = DailyJob::run( $now );
		self::plan( $now );
		return $result;
	}

	/**
	 * Plan again now. The daily run's second callback.
	 */
	public static function replan(): void {
		self::plan( time() );
	}

	/**
	 * Note a change to the locations, whose turnovers decide the plan.
	 *
	 * @param string $group The cache group whose last change moved.
	 */
	public static function tableChanged( string $group ): void {
		if ( TableRepository::CACHE_GROUP . ':' . Schema::LOCATIONS === $group ) {
			self::$changed = true;
		}
	}

	/**
	 * Plan again at the end of a request that changed a location.
	 */
	public static function flush(): void {
		if ( self::$changed ) {
			self::$changed = false;
			self::plan( time() );
		}
	}

	/**
	 * Keep one event, at {@see self::next()}, or none. An event already at
	 * that moment is left alone, so planning again writes nothing.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 */
	public static function plan( int $now ): void {
		$next    = self::next( $now );
		$current = wp_next_scheduled( self::HOOK );
		if ( false !== $current && $current === $next ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		if ( null !== $next ) {
			wp_schedule_single_event( $next, self::HOOK );
		}
	}

	/**
	 * When the next run is due: the earliest moment, after `$now`, that a
	 * location turning over later than midnight begins a working day, plus
	 * {@see self::DELAY}; null when every location turns over at midnight.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 */
	public static function next( int $now ): ?int {
		$next = null;
		foreach ( array_keys( LocationDay::late() ) as $location ) {
			$day = LocationDay::day( $location, $now );
			$run = LocationDay::start( $location, LocationDay::shift( $day, 1 ) ) + self::DELAY;
			// The day that began less than DELAY ago is not run yet.
			$began = LocationDay::start( $location, $day ) + self::DELAY;
			if ( $began > $now ) {
				$run = $began;
			}
			$next = null === $next ? $run : min( $next, $run );
		}
		return $next;
	}

	/**
	 * Remove the event. The deactivation hook, and uninstall's.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
