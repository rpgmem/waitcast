<?php
/**
 * The change signal a panel reads between its polls.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;

/**
 * A small static file per location that changes whenever a panel of that
 * location would get a new board (#450).
 *
 * A panel asks `GET waitcast/v1/panel` every two seconds, and even a 304
 * boots WordPress. The signal lets the web server answer that question
 * instead: the file holds only the moment of the last change, in
 * milliseconds, and its name is a keyed hash of the location under the
 * plugin's secret, so it cannot be guessed and says nothing else. The panel
 * reads it every two seconds and asks the REST route when it changes, and
 * every {@see self::HEARTBEAT} seconds whatever it says, which carries what
 * changes with the clock (a message running out, the opening hours, the
 * weather, the day turning, the token and the site's time).
 *
 * A write marks the locations it touches; each one's file is written once,
 * at `shutdown`. Nothing depends on the file: where it cannot be written or
 * read, the panel polls the route as it did before.
 */
final class Signal {

	/**
	 * The folder under uploads.
	 */
	public const FOLDER = 'waitcast-signal';

	/**
	 * The header of the panel's answer that carries the file's address.
	 */
	public const HEADER = 'X-WaitCast-Signal';

	/**
	 * Seconds between the panel's polls of the route while the signal holds.
	 */
	public const HEARTBEAT = 30;

	/**
	 * The header that carries {@see self::HEARTBEAT}, so the panel holds no
	 * copy of the number.
	 */
	public const HEARTBEAT_HEADER = 'X-WaitCast-Heartbeat';

	/**
	 * The hash context, which keeps these names apart from every other hash.
	 */
	private const CONTEXT = 'signal';

	/**
	 * Characters of the hash kept in the file's name.
	 */
	private const NAME_LENGTH = 32;

	/**
	 * The option whose change reaches every panel.
	 */
	private const EVERY_PANEL = 'waitcast_settings';

	/**
	 * The options kept by panel id, each one's change marking that panel's
	 * location only.
	 */
	private const BY_PANEL = array(
		'waitcast_panel_messages',
		'waitcast_panel_diagnostics',
		'waitcast_panel_sound_tests',
	);

	/**
	 * The tables whose change reaches a panel's board. Devices are left out:
	 * a device's health writes them every minute; a panel's own
	 * configuration marks its location in {@see Config::save()}.
	 */
	private const TABLES = array(
		Schema::LOCATIONS,
		Schema::QUEUES,
		Schema::SERVICES,
		Schema::DESKS,
		Schema::HOURS,
		Schema::CLOSURES,
	);

	/**
	 * The locations marked in this request; `true` marks every one.
	 *
	 * @var array<int, true>|true
	 */
	private static array|bool $marked = array();

	/**
	 * Hook the options, the tables and the write at the end of the request.
	 * The option hooks run on any change, whoever makes it; `shutdown` is
	 * the last moment of the request, after the answer is out.
	 */
	public static function register(): void {
		foreach ( array( self::EVERY_PANEL, Emergency::OPTION, Weather::OPTION, ...self::BY_PANEL ) as $option ) {
			add_action( 'add_option_' . $option, array( self::class, 'optionAdded' ), 10, 2 );
			add_action( 'update_option_' . $option, array( self::class, 'optionUpdated' ), 10, 3 );
			// A deleted option leaves no value to compare; it happens only on uninstall and in tests.
			add_action( 'delete_option_' . $option, array( self::class, 'markAll' ) );
		}
		add_action( 'wp_cache_set_last_changed', array( self::class, 'tableChanged' ) );
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * Mark one location changed.
	 *
	 * @param int $location Location id.
	 */
	public static function mark( int $location ): void {
		if ( true !== self::$marked && $location > 0 ) {
			self::$marked[ $location ] = true;
		}
	}

	/**
	 * Mark every location changed.
	 */
	public static function markAll(): void {
		self::$marked = true;
	}

	/**
	 * Mark what an option added for the first time reaches.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Its value.
	 */
	public static function optionAdded( string $option, mixed $value ): void {
		self::optionUpdated( array(), $value, $option );
	}

	/**
	 * Mark the locations an option's change reaches: every one for the
	 * settings; for an option kept by panel, emergency scope or weather
	 * pair, only those whose entry changed, so a notice to one panel moves
	 * its location's file alone.
	 *
	 * @param mixed  $old    The value before.
	 * @param mixed  $value  The value after.
	 * @param string $option Option name.
	 */
	public static function optionUpdated( mixed $old, mixed $value, string $option ): void {
		if ( self::EVERY_PANEL === $option || ! is_array( $old ) || ! is_array( $value ) ) {
			self::markAll();
			return;
		}
		foreach ( self::changedKeys( $old, $value ) as $key ) {
			if ( Weather::OPTION === $option ) {
				self::markWeather( (string) $key );
			} elseif ( Emergency::OPTION === $option ) {
				self::markScope( $key );
			} else {
				self::markPanel( (int) $key );
			}
		}
	}

	/**
	 * The keys whose entry was added, removed or changed.
	 *
	 * @param array<mixed> $old   The value before.
	 * @param array<mixed> $value The value after.
	 * @return array<int, int|string>
	 */
	private static function changedKeys( array $old, array $value ): array {
		$keys = array();
		foreach ( array_keys( $old + $value ) as $key ) {
			if ( ! array_key_exists( $key, $old ) || ! array_key_exists( $key, $value ) || $old[ $key ] !== $value[ $key ] ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Mark a panel's location, or every location for a panel not found.
	 *
	 * @param int $panel Panel id.
	 */
	private static function markPanel( int $panel ): void {
		$device = Devices::find( $panel );
		if ( null === $device ) {
			self::markAll();
			return;
		}
		self::mark( (int) $device['location_id'] );
	}

	/**
	 * Mark what an emergency scope reaches: one panel's location, one
	 * location, or every location.
	 *
	 * @param int|string $scope A scope of {@see Emergency}.
	 */
	private static function markScope( int|string $scope ): void {
		$panel = Emergency::panelOf( $scope );
		if ( null !== $panel ) {
			self::markPanel( $panel );
		} elseif ( Emergency::EVERYWHERE === (int) $scope ) {
			self::markAll();
		} else {
			self::mark( (int) $scope );
		}
	}

	/**
	 * Mark the locations whose forecast a weather key holds.
	 *
	 * @param string $key A key of {@see Weather}.
	 */
	private static function markWeather( string $key ): void {
		foreach ( Locations::where() as $location ) {
			if ( Weather::keyOf( $location ) === $key ) {
				self::mark( (int) $location['id'] );
			}
		}
	}

	/**
	 * Mark every location when a table a panel reads changed.
	 *
	 * @param string $group The cache group whose last change moved.
	 */
	public static function tableChanged( string $group ): void {
		foreach ( self::TABLES as $table ) {
			if ( TableRepository::CACHE_GROUP . ':' . $table === $group ) {
				self::markAll();
				return;
			}
		}
	}

	/**
	 * Write the file of every marked location.
	 */
	public static function flush(): void {
		$marked       = self::$marked;
		self::$marked = array();
		if ( array() === $marked ) {
			return;
		}
		$ids = true === $marked ? array_map( static fn( array $row ): int => (int) $row['id'], Locations::where() ) : array_keys( $marked );
		foreach ( $ids as $id ) {
			self::write( $id );
		}
		if ( true === $marked ) {
			self::prune( $ids );
		}
	}

	/**
	 * The address a panel of the location reads, or null when there is no
	 * file to read or it would be on another host, which the panel could
	 * not fetch.
	 *
	 * @param int $location Location id.
	 */
	public static function url( int $location ): ?string {
		$file = self::file( $location );
		if ( ! file_exists( $file ) && ! self::write( $location ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$url     = untrailingslashit( (string) $uploads['baseurl'] ) . '/' . self::FOLDER . '/' . self::name( $location ) . '.txt';
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return null;
		}
		return $url;
	}

	/**
	 * The file's name, without its extension.
	 *
	 * @param int $location Location id.
	 */
	public static function name( int $location ): string {
		return substr( Encryption::hash( 'location:' . $location, self::CONTEXT ), 0, self::NAME_LENGTH );
	}

	/**
	 * The folder's path.
	 */
	public static function path(): string {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * Write a location's file with the moment of this write.
	 *
	 * @param int $location Location id.
	 * @return bool Whether it was written.
	 */
	public static function write( int $location ): bool {
		$path = self::path();
		if ( ! wp_mkdir_p( $path ) ) {
			return false;
		}
		$index = $path . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an empty index, so a server that lists folders lists nothing.
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		$file = self::file( $location );
		// An unwritable folder or file only means the panel polls the route, as before.
		if ( ! wp_is_writable( $path ) || ( file_exists( $file ) && ! wp_is_writable( $file ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the plugin's own folder under uploads; the file holds a number and nothing else.
		return false !== file_put_contents( $file, (string) (int) floor( microtime( true ) * 1000 ), LOCK_EX );
	}

	/**
	 * Delete every file that is no longer a current location's: a deleted
	 * location's, or one named under a secret that was rotated since.
	 *
	 * @param array<int, int> $locations Every location id.
	 */
	public static function prune( array $locations ): void {
		$keep = array( 'index.php' => true );
		foreach ( $locations as $id ) {
			$keep[ self::name( $id ) . '.txt' ] = true;
		}
		$files = glob( self::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( ! isset( $keep[ basename( $file ) ] ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * A location's file.
	 *
	 * @param int $location Location id.
	 */
	private static function file( int $location ): string {
		return self::path() . '/' . self::name( $location ) . '.txt';
	}
}
