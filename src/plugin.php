<?php
/**
 * Plugin bootstrap.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * Owns the plugin's identity (version, floors, paths) and wires its hooks.
 */
final class Plugin {

	/**
	 * Plugin version, defined in the main plugin file beside the `Version:`
	 * header.
	 */
	public const VERSION = \WAITCAST_VERSION;

	/**
	 * Minimum PHP version, as declared by the `Requires PHP:` header.
	 */
	public const REQUIRES_PHP = '8.3';

	/**
	 * Minimum WordPress version, as declared by the `Requires at least:` header.
	 */
	public const REQUIRES_WP = '6.8';

	/**
	 * Plugin slug: the folder, the main file's basename and the text domain.
	 */
	public const SLUG = 'waitcast';

	/**
	 * Absolute path of the main plugin file, set by boot().
	 *
	 * @var string
	 */
	private static string $file = '';

	/**
	 * Wire the plugin. Called once from the main plugin file.
	 *
	 * @param string $file Absolute path of the main plugin file.
	 */
	public static function boot( string $file ): void {
		self::$file = $file;

		// `init` is the earliest hook where translations may load without a
		// "loaded too early" notice since WordPress 6.7; default priority.
		add_action( 'init', array( self::class, 'loadTextdomain' ) );

		// Activation creates the tables; the migrator catches an update,
		// which runs no activation hook.
		register_activation_hook( $file, array( Database\Migrator::class, 'install' ) );
		Database\Migrator::register();

		// End of day, consolidation and retention; scheduled on `init` when
		// missing, cleared on deactivation.
		Queue\DailyJob::register();
		register_deactivation_hook( $file, array( Queue\DailyJob::class, 'unschedule' ) );
		// Its run again after a turnover later than midnight (#522).
		Queue\Turnover::register();
		register_deactivation_hook( $file, array( Queue\Turnover::class, 'unschedule' ) );
		register_deactivation_hook( $file, array( Push\DeviceAlert::class, 'unschedule' ) );
		Queue\DayClose::register();
		register_deactivation_hook( $file, array( Queue\DayClose::class, 'unschedule' ) );
		register_deactivation_hook( $file, array( Panel\Weather::class, 'unschedule' ) );
		register_deactivation_hook( $file, array( Content\TickerFeeds::class, 'unschedule' ) );

		// The roles, synced beside the schema, and every capability for a
		// manage_options holder.
		Access\Roles::register();

		// The REST routes devices and managers pair through, and the console's.
		Rest\DevicesController::register();
		Rest\IssuerController::register();
		Rest\ConsoleController::register();
		Rest\AccessController::register();
		Rest\AccessAuditController::register();
		Access\Capture::register();
		Rest\PanelController::register();
		Panel\Signal::register();
		// The contract another plugin sends a panel message through (#88).
		Panel\Messages::register();
		// The new-ticket alert after a panel's queues were idle (#545).
		Panel\Wake::register();
		Rest\ContentController::register();
		Content\Frame::register();
		Content\PrivateMedia::register();
		// A PDF's pages as images, hidden from the Media Library (#650).
		Content\PdfPages::register();
		// A subtitle upload becomes UTF-8 WebVTT (#474).
		Content\Subtitles::register();
		Content\Agenda::register();
		// The outside feeds of the headlines tickers, read by the site (#648).
		Content\TickerFeeds::register();
		Rest\FileResponse::register();
		// A page that refuses a panel's frame is asked again each day (#52).
		Content\PagePreview::register();
		Rest\FollowController::register();
		Rest\OverviewController::register();
		Rest\WeatherController::register();
		Rest\LocationsController::register();
		Rest\StructureOrderController::register();
		Rest\AlertsController::register();
		Console\Shortcode::register();
		Console\Session::register();
		// The console as an app screen, when Site PWA asks (#66).
		Console\AppScreen::register();
		// The app's notices for a ticket tied to an account (#68).
		Push\Reinforcement::register();
		// The follow page's alerts, through Site PWA's anonymous channel (#746).
		Push\TicketAlerts::register();
		Push\DeviceAlert::register();
		Push\LowScore::register();
		Panel\Weather::register();
		Privacy\TicketPersonalData::register();
		Access\AccessPersonalData::register();
		Privacy\Policy::register();

		// The page an issuer or a panel opens, and the one a person follows a
		// ticket on.
		Devices\DevicePage::register();
		Follow\FollowPage::register();

		// The WaitCast page and its sections; their hooks fire only in
		// wp-admin, and options.php is an admin request, so the settings
		// form's save is covered too.
		if ( is_admin() ) {
			Admin\Menu::register();
			Admin\SettingsPage::register();
			Admin\AlertsPage::register();
			Admin\ReportsPage::register();
			Admin\ManualSheet::register();
			Admin\AccessPage::register();
			Admin\TicketsPage::register();
			Admin\MediaModal::register();
		}

		// Not behind is_admin(): WordPress also scans for updates from cron.
		Update\GithubUpdater::register();
	}

	/**
	 * Load the bundled translations from languages/.
	 */
	public static function loadTextdomain(): void {
		load_plugin_textdomain( self::SLUG, false, dirname( plugin_basename( self::$file ) ) . '/languages' );
	}

	/**
	 * Whether Free Form Certificate is active, read in this one place:
	 * its constant, which `waitcast_ffc_active` may answer otherwise.
	 */
	public static function ffcActive(): bool {
		return (bool) apply_filters( 'waitcast_ffc_active', defined( 'FFC_VERSION' ) );
	}

	/**
	 * Absolute path of the main plugin file.
	 */
	public static function file(): string {
		return self::$file;
	}

	/**
	 * Absolute path of the plugin directory, with a trailing slash.
	 */
	public static function dir(): string {
		return plugin_dir_path( self::$file );
	}

	/**
	 * URL of the plugin directory, with a trailing slash.
	 */
	public static function url(): string {
		return plugin_dir_url( self::$file );
	}

	/**
	 * URL of an asset under `assets/`: the `.min` build, or the readable
	 * source when `SCRIPT_DEBUG` is on.
	 *
	 * @param string $path Path under `assets/`, of the readable source (`js/device.js`).
	 * @return non-empty-string
	 */
	public static function asset( string $path ): string {
		return self::url() . 'assets/' . self::served( $path );
	}

	/**
	 * The `?ver=` of an asset: the plugin's version and the served file's
	 * time, so a merge reaches a browser before the version moves.
	 *
	 * @param string $path Path under `assets/`, of the readable source.
	 */
	public static function assetVersion( string $path ): string {
		$time = @filemtime( self::dir() . 'assets/' . self::served( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file only drops the time from the key.
		return self::VERSION . ( false === $time ? '' : '.' . $time );
	}

	/**
	 * The file served for a readable source.
	 *
	 * @param string $path Path under `assets/`.
	 */
	private static function served( string $path ): string {
		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			return $path;
		}
		return (string) preg_replace( '/\.(js|css)$/', '.min.$1', $path );
	}
}
