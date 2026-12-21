<?php
/**
 * A push notice to the managers when a device stops answering.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Push;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Security\RateWindow;
use WaitCast\Settings;

/**
 * Tells whoever manages devices, through the Site PWA app, that a panel or an
 * issuer stopped answering, and again when it answers once more (#162).
 *
 * A WP-Cron event runs every {@see self::EVERY} seconds. A device is down
 * once it has not been seen for {@see self::FACTOR} times
 * {@see Settings::seenInterval()}: one interval more than the Devices screen
 * waits to call it offline, so a single slow write never raises a notice.
 * A device is only reported down while the queues it serves are attended
 * (#615, {@see OpeningHours::attended()}): from {@see self::MARGIN} before
 * they open to the same after they close, so a panel that went down
 * overnight is reported before the doors open, and one switched off at
 * closing time says nothing once the margin is past. A panel serves the
 * queues it shows ({@see Board::queues()}), an issuer every queue of its
 * location. A closed day, a holiday and a day closed by hand send nothing;
 * a location without hours is always attended. A device reported down is
 * reported back whenever it answers, and only then.
 *
 * Each device raises one notice when it goes down and one when it is back;
 * the devices reported down are kept in {@see self::OPTION}, not autoloaded.
 * Both notices carry the device's tag, so the return replaces the alert on
 * a phone. They go to every account that may manage devices, through
 * `site_pwa_push`: without Site PWA, or with push off, nothing is sent and
 * the Devices screen still shows the device offline.
 *
 * The kind is declared only to an account that manages devices, and to the
 * cron (no account), so it shows on Preferences to managers alone while its
 * switch still holds when the notice is sent.
 */
final class DeviceAlert {

	/**
	 * The WP-Cron hook.
	 */
	public const HOOK = 'waitcast_device_alert';

	/**
	 * The WP-Cron schedule the hook runs on.
	 */
	public const SCHEDULE = 'waitcast_five_minutes';

	/**
	 * How often the check runs, in seconds.
	 */
	public const EVERY = 300;

	/**
	 * Seconds after a run starts during which another run returns at once
	 * (#710): short of the interval, so the next scheduled run is never kept
	 * out, long enough for two spawns of one event.
	 */
	public const LOCK = self::EVERY - MINUTE_IN_SECONDS;

	/**
	 * How many "last seen" intervals without a word make a device down.
	 */
	public const FACTOR = 3;

	/**
	 * The kind of notice, which each manager can turn off.
	 */
	public const KIND = 'waitcast_device_down';

	/**
	 * The devices reported down: device id => when the notice was sent.
	 */
	public const OPTION = 'waitcast_device_alerts';

	/**
	 * How long before opening and after closing a device is still watched,
	 * in seconds (#615): time for someone to switch it back on.
	 */
	public const MARGIN = 30 * MINUTE_IN_SECONDS;

	/**
	 * Hook the check, its schedule and the kind. The schedule is added on
	 * `init` when it is missing, as {@see \WaitCast\Queue\DailyJob} is,
	 * because an update from GitHub runs no activation hook. Default
	 * priorities: nothing here depends on another callback's order.
	 */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is self::EVERY, five minutes is the point: a panel down for an hour is an hour of missed calls.
		add_action( self::HOOK, array( self::class, 'handle' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_filter( 'site_pwa_push_types', array( self::class, 'types' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's filter, which collects the kinds of notice.
	}

	/**
	 * Add the five-minute schedule.
	 *
	 * @param mixed $schedules The schedules so far.
	 * @return array<string, mixed>
	 */
	public static function schedules( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::EVERY,
			'display'  => __( 'Every five minutes', 'waitcast' ),
		);
		return $schedules;
	}

	/**
	 * Schedule the check when it is not.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + self::EVERY, self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Remove the schedule. The deactivation hook, and uninstall's.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Declare the kind to a device manager, or to the cron.
	 *
	 * @param mixed $types The kinds declared so far.
	 * @return array<string, mixed>
	 */
	public static function types( $types ): array {
		$types = is_array( $types ) ? $types : array();
		if ( is_user_logged_in() && ! current_user_can( Roles::MANAGE_DEVICES ) ) {
			return $types;
		}
		$types[ self::KIND ] = array(
			'label'       => __( 'A panel or issuer stopped answering', 'waitcast' ),
			'description' => __( 'From 30 minutes before opening to 30 minutes after closing, and again when it answers once more.', 'waitcast' ),
			'default'     => true,
		);
		return $types;
	}

	/**
	 * The cron callback. WordPress passes an empty string to a hook fired with
	 * no arguments, so the moment is taken here.
	 */
	public static function handle(): void {
		self::runOnce( time() );
	}

	/**
	 * Run the check unless another run started less than {@see self::LOCK}
	 * ago. Two spawns of the event at once would both read the alerted
	 * devices before either wrote them and send each alert twice (#710), so
	 * the first one to count itself in the window is the only one that runs;
	 * the window is counted in one statement ({@see RateWindow::hit()}).
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array{down: list<int>, back: list<int>}|null What {@see self::run()} sent, or null when another run holds the window.
	 */
	public static function runOnce( int $now ): ?array {
		if ( 1 < RateWindow::hit( RateWindow::DEVICE_ALERT, 'run', self::LOCK, $now ) ) {
			return null;
		}
		return self::run( $now );
	}

	/**
	 * Check every device at a moment, and send what changed.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array{down: list<int>, back: list<int>} The devices reported down, and back.
	 */
	public static function run( int $now ): array {
		$stored   = get_option( self::OPTION, array() );
		$alerted  = is_array( $stored ) ? array_map( 'intval', $stored ) : array();
		$limit    = self::FACTOR * Settings::seenInterval();
		$next     = array();
		$down     = array();
		$back     = array();
		$managers = null;

		foreach ( Devices::where() as $device ) {
			if ( null !== $device['revoked_at'] ) {
				continue;
			}
			$id       = $device['id'];
			$location = $device['location_id'];
			$seen     = $device['last_seen_at'] ?? $device['paired_at'];
			$silent   = $now - $seen > $limit;
			if ( isset( $alerted[ $id ] ) ) {
				if ( $silent ) {
					$next[ $id ] = $alerted[ $id ];
					continue;
				}
				$back[] = $id;
			} elseif ( $silent ) {
				if ( ! OpeningHours::attended( $location, $now, self::queues( $device ), self::MARGIN ) ) {
					continue;
				}
				$next[ $id ] = $now;
				$down[]      = $id;
			} else {
				continue;
			}
			$managers ??= self::managers();
			self::send( $managers, $device, $silent, $seen );
		}

		if ( $next !== $alerted ) {
			if ( $next ) {
				update_option( self::OPTION, $next, false );
			} else {
				delete_option( self::OPTION );
			}
		}
		return array(
			'down' => $down,
			'back' => $back,
		);
	}

	/**
	 * The queues a device serves: a panel's shown queues, or null for an
	 * issuer, which issues for every queue of its location.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return int[]|null
	 */
	private static function queues( array $device ): ?array {
		if ( Devices::KIND_PANEL !== $device['kind'] ) {
			return null;
		}
		return Board::queues( Config::of( $device ), (int) $device['location_id'] );
	}

	/**
	 * The accounts that may manage devices: the role's holders, and the site's
	 * administrators, who hold every WaitCast capability by
	 * {@see Roles::grant()} rather than by a stored one.
	 *
	 * @return list<int>
	 */
	public static function managers(): array {
		$ids = get_users(
			array(
				'capability__in' => array( Roles::MANAGE_DEVICES, 'manage_options' ),
				'fields'         => 'ID',
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Queue one notice about one device. It names the device and its
	 * location, never a person; the tag is the device's, so its return
	 * replaces its alert.
	 *
	 * @param array<int, int>      $managers The accounts.
	 * @param array<string, mixed> $device   The device's row.
	 * @param bool                 $down     Whether it went down; false when it is back.
	 * @param int                  $seen     When it was last seen, Unix UTC seconds.
	 */
	private static function send( array $managers, array $device, bool $down, int $seen ): void {
		if ( ! $managers ) {
			return;
		}
		$label    = (string) $device['label'];
		$location = Locations::find( (int) $device['location_id'] );
		$place    = null === $location ? '' : (string) $location['name'];
		$panel    = Devices::KIND_PANEL === $device['kind'];
		if ( $down ) {
			$title = $panel
				/* translators: %s: the panel's name. */
				? sprintf( __( 'Panel %s is not answering', 'waitcast' ), $label )
				/* translators: %s: the issuer's name. */
				: sprintf( __( 'Issuer %s is not answering', 'waitcast' ), $label );
			/* translators: 1: the location's name, 2: the time the device was last seen. */
			$body = sprintf( __( '%1$s: last seen at %2$s.', 'waitcast' ), $place, wp_date( (string) get_option( 'time_format' ), $seen ) );
		} else {
			$title = $panel
				/* translators: %s: the panel's name. */
				? sprintf( __( 'Panel %s is answering again', 'waitcast' ), $label )
				/* translators: %s: the issuer's name. */
				: sprintf( __( 'Issuer %s is answering again', 'waitcast' ), $label );
			$body = $place;
		}
		do_action(
			'site_pwa_push', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which sends a push notice.
			$managers,
			array(
				'title' => $title,
				'body'  => $body,
				'url'   => Menu::url( Menu::DEVICES, array( 'location' => (int) $device['location_id'] ) ),
				'tag'   => 'waitcast-device-' . (int) $device['id'],
			),
			self::KIND
		);
	}
}
