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
use WaitCast\Content\PrivateMedia;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WaitCast\Plugin;
use WaitCast\Model\Holidays;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\CallOrder;
use WP_Post;
use WP_REST_Response;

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
 *
 * The console and the follow page read the same file (#518), and so does
 * the issuer (#520), whose own settings mark its location in
 * {@see Devices::update()}.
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
	 * The handle of `assets/js/signal.js`, which every screen that reads the
	 * signal depends on (#687).
	 */
	public const SCRIPT = 'waitcast-signal';

	/**
	 * The channel of the board: tickets, messages, notices.
	 */
	public const BOARD = 'board';

	/**
	 * The channel of the content manifest (#452).
	 */
	public const CONTENT = 'content';

	/**
	 * Seconds between the player's asks of the manifest while the content
	 * signal holds: a safety net for a change no hook sees, since the day
	 * turning is the player's own to notice.
	 */
	public const CONTENT_HEARTBEAT = 900;

	/**
	 * Seconds between the follow page's asks while the signal holds (#518).
	 * What it shows moves with a ticket or a desk, both of which mark the
	 * signal, so this only catches a file that could not be written.
	 */
	public const FOLLOW_HEARTBEAT = 300;

	/**
	 * Seconds between two asks of the issuer's route however still its
	 * signal (#520): what no write marks, such as a booking source or the
	 * theme's logo, reaches the screen within this.
	 */
	public const ISSUER_HEARTBEAT = 300;

	/**
	 * Seconds between the console's asks while the signal stands still
	 * (#518): what a change the signal does not mark, such as the session's
	 * end or a pause elsewhere, waits at most.
	 */
	public const CONSOLE_HEARTBEAT = 30;

	/**
	 * The hash context of each channel, which keeps these names apart from
	 * each other and from every other hash.
	 */
	private const CONTEXTS = array(
		self::BOARD   => 'signal',
		self::CONTENT => 'signal-content',
	);

	/**
	 * The attachment meta whose change replaces what a panel downloads.
	 */
	private const FILE_META = array( '_wp_attachment_metadata', '_wp_attached_file', PrivateMedia::META );

	/**
	 * Characters of the hash kept in the file's name.
	 */
	private const NAME_LENGTH = 32;

	/**
	 * The option whose change reaches every panel.
	 */
	private const EVERY_PANEL = 'waitcast_settings';

	/**
	 * Options whose every change reaches every location: the settings, the
	 * priority levels, which panels and issuers show (#520), the general
	 * call order, which orders a panel's next tickets and an issuer's place
	 * in line (#532), and the holidays, which close every location (#526): the plugin's own list and
	 * Free Form Certificate's global one, which is in force while FFC is
	 * active. A holiday changes a few times a year, so marking every
	 * location costs nothing.
	 */
	private const EVERY_LOCATION = array( self::EVERY_PANEL, PriorityTiers::OPTION, CallOrder::OPTION, Holidays::OPTION, Holidays::FFC_OPTION );

	/**
	 * The options kept by panel id, each one's change marking that panel's
	 * location only.
	 */
	private const BY_PANEL = array(
		'waitcast_panel_messages',
		'waitcast_panel_diagnostics',
		'waitcast_panel_sound_tests',
		Wake::OPTION,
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
		Schema::SYNC_GROUPS,
	);

	/**
	 * The locations marked in this request by channel; `true` marks every one.
	 *
	 * @var array<string, array<int, true>|true>
	 */
	private static array $marked = array();

	/**
	 * Every option whose change moves the signal (#532): what
	 * {@see self::register()} hooks, and what the guard holds the panel's and
	 * the issuer's reads to.
	 *
	 * @return list<string>
	 */
	public static function watched(): array {
		return array( ...self::EVERY_LOCATION, Emergency::OPTION, Weather::OPTION, ...self::BY_PANEL );
	}

	/**
	 * Hook the options, the tables and the write at the end of the request.
	 * The option hooks run on any change, whoever makes it; `shutdown` is
	 * the last moment of the request, after the answer is out.
	 */
	public static function register(): void {
		foreach ( self::watched() as $option ) {
			add_action( 'add_option_' . $option, array( self::class, 'optionAdded' ), 10, 2 );
			add_action( 'update_option_' . $option, array( self::class, 'optionUpdated' ), 10, 3 );
			// A deleted option leaves no value to compare; it happens only on uninstall and in tests.
			add_action( 'delete_option_' . $option, array( self::class, 'markAll' ), 10, 0 );
		}
		add_action( 'wp_cache_set_last_changed', array( self::class, 'tableChanged' ) );
		// A post or a file an item may play: its status, its terms, its file.
		add_action( 'transition_post_status', array( self::class, 'postTransitioned' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'postChanged' ), 10, 1 );
		add_action( 'delete_post', array( self::class, 'postChanged' ), 10, 1 );
		add_action( 'edit_attachment', array( self::class, 'postChanged' ), 10, 1 );
		add_action( 'set_object_terms', array( self::class, 'postChanged' ), 10, 1 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'metaChanged' ), 10, 3 );
		}
		add_action( 'shutdown', array( self::class, 'flush' ) );
	}

	/**
	 * Mark one location changed.
	 *
	 * @param int    $location Location id.
	 * @param string $channel  {@see self::BOARD} or {@see self::CONTENT}.
	 */
	public static function mark( int $location, string $channel = self::BOARD ): void {
		$marked = self::$marked[ $channel ] ?? array();
		if ( true !== $marked && $location > 0 ) {
			$marked[ $location ]      = true;
			self::$marked[ $channel ] = $marked;
		}
	}

	/**
	 * Mark every location changed.
	 *
	 * @param string $channel {@see self::BOARD} or {@see self::CONTENT}.
	 */
	public static function markAll( string $channel = self::BOARD ): void {
		self::$marked[ $channel ] = true;
	}

	/**
	 * Mark every location's content when a post enters or leaves
	 * publication; a change while published is {@see self::postChanged()}.
	 *
	 * @param string  $after  The new status.
	 * @param string  $before The old status.
	 * @param WP_Post $post   The post.
	 */
	public static function postTransitioned( string $after, string $before, WP_Post $post ): void {
		if ( $after !== $before && ( 'publish' === $after || 'publish' === $before ) && 'post' === $post->post_type ) {
			self::markAll( self::CONTENT );
		}
	}

	/**
	 * Mark every location's content when a published post or a file an item
	 * may play changed or is about to be deleted. A draft, a revision or an
	 * autosave reaches no panel.
	 *
	 * @param int $post Post id.
	 */
	public static function postChanged( int $post ): void {
		$type = get_post_type( $post );
		if ( 'attachment' === $type || ( 'post' === $type && 'publish' === get_post_status( $post ) ) ) {
			self::markAll( self::CONTENT );
		}
	}

	/**
	 * Mark every location's content when a file's meta or a post's image
	 * changed. The edit lock, which the editor renews every minute, is not.
	 *
	 * @param int|array<int, int> $meta Meta id, or ids on delete.
	 * @param int                 $post Post id.
	 * @param string              $key  Meta key.
	 */
	public static function metaChanged( int|array $meta, int $post, string $key ): void {
		unset( $meta );
		if ( in_array( $key, self::FILE_META, true ) || ( '_thumbnail_id' === $key && 'post' === get_post_type( $post ) ) ) {
			self::markAll( self::CONTENT );
		}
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
		if ( in_array( $option, self::EVERY_LOCATION, true ) || ! is_array( $old ) || ! is_array( $value ) ) {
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
			}
		}
		// A location holds the play orders; the items are the manifest; a
		// sync group decides what its panels share (#651).
		foreach ( array( Schema::LOCATIONS, Schema::CONTENT, Schema::SYNC_GROUPS ) as $table ) {
			if ( TableRepository::CACHE_GROUP . ':' . $table === $group ) {
				self::markAll( self::CONTENT );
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
		$all = null;
		foreach ( $marked as $channel => $locations ) {
			if ( true === $locations ) {
				$all ??= array_map( static fn( array $row ): int => (int) $row['id'], Locations::where() );
			}
			foreach ( true === $locations ? $all : array_keys( $locations ) as $id ) {
				self::write( $id, $channel );
			}
		}
		if ( null !== $all ) {
			self::prune( $all );
		}
	}

	/**
	 * The address a panel of the location reads, or null when there is no
	 * file to read or it would be on another host, which the panel could
	 * not fetch.
	 *
	 * @param int    $location Location id.
	 * @param string $channel  {@see self::BOARD} or {@see self::CONTENT}.
	 */
	public static function url( int $location, string $channel = self::BOARD ): ?string {
		$file = self::file( $location, $channel );
		if ( ! file_exists( $file ) && ! self::write( $location, $channel ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$url     = untrailingslashit( (string) $uploads['baseurl'] ) . '/' . self::FOLDER . '/' . self::name( $location, $channel ) . '.txt';
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return null;
		}
		return $url;
	}

	/**
	 * Register the script that reads the signal; a screen names
	 * {@see self::SCRIPT} as a dependency.
	 */
	public static function registerScript(): void {
		wp_register_script( self::SCRIPT, Plugin::asset( 'js/signal.js' ), array(), Plugin::assetVersion( 'js/signal.js' ), true );
	}

	/**
	 * A device route's answer (#687): 304 when the `ETag` sent back still
	 * matches, the body otherwise, never cached, and the location's signal
	 * with its heartbeat in the headers when the file can be served. The
	 * body is built only for a 200.
	 *
	 * @param string            $etag      The answer's `ETag`.
	 * @param string            $sent      The request's `If-None-Match`.
	 * @param callable(): mixed $body      Builds the body.
	 * @param int               $location  Location id.
	 * @param int               $heartbeat Seconds between asks while the signal holds.
	 * @param string            $channel   {@see self::BOARD} or {@see self::CONTENT}.
	 */
	public static function respond( string $etag, string $sent, callable $body, int $location, int $heartbeat, string $channel = self::BOARD ): WP_REST_Response {
		$response = $sent === $etag ? new WP_REST_Response( null, 304 ) : new WP_REST_Response( $body(), 200 );
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'no-store' );
		$url = self::url( $location, $channel );
		if ( null !== $url ) {
			$response->header( self::HEADER, $url );
			$response->header( self::HEARTBEAT_HEADER, (string) $heartbeat );
		}
		return $response;
	}

	/**
	 * The signal as a state body carries it (#687), for a screen whose route
	 * answers with its whole state, or null when the file cannot be served.
	 *
	 * @param int $location  Location id.
	 * @param int $heartbeat Seconds between asks while the signal holds.
	 * @return array{url: string, heartbeat: int}|null
	 */
	public static function state( int $location, int $heartbeat ): ?array {
		$url = self::url( $location );
		return null === $url ? null : array(
			'url'       => $url,
			'heartbeat' => $heartbeat,
		);
	}

	/**
	 * The file's name, without its extension.
	 *
	 * @param int    $location Location id.
	 * @param string $channel  {@see self::BOARD} or {@see self::CONTENT}.
	 */
	public static function name( int $location, string $channel = self::BOARD ): string {
		return substr( Encryption::hash( 'location:' . $location, self::CONTEXTS[ $channel ] ?? self::CONTEXTS[ self::BOARD ] ), 0, self::NAME_LENGTH );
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
	 * @param int    $location Location id.
	 * @param string $channel  {@see self::BOARD} or {@see self::CONTENT}.
	 * @return bool Whether it was written.
	 */
	public static function write( int $location, string $channel = self::BOARD ): bool {
		$path = self::path();
		if ( ! wp_mkdir_p( $path ) ) {
			return false;
		}
		$index = $path . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an empty index, so a server that lists folders lists nothing.
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		$file = self::file( $location, $channel );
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
			foreach ( array_keys( self::CONTEXTS ) as $channel ) {
				$keep[ self::name( $id, $channel ) . '.txt' ] = true;
			}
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
	 * @param int    $location Location id.
	 * @param string $channel  {@see self::BOARD} or {@see self::CONTENT}.
	 */
	private static function file( int $location, string $channel ): string {
		return self::path() . '/' . self::name( $location, $channel ) . '.txt';
	}
}
