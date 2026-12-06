<?php
/**
 * WaitCast → Devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Page;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\Qr;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Queue\DailyJob;
use WP_Error;

/**
 * The paired issuers and panels, their health, a pairing code and revoke
 * (#48), as #1's "Admin · Dispositivos" mockup lays them out, and a
 * panel's configuration ({@see PanelSettings}, #50).
 *
 * Server-rendered and posting back to itself like {@see LocationsPage}, with
 * one difference: a pairing code is shown on the answer to the post that
 * made it, never through a redirect, because the code is not stored and must
 * not travel in an address, a transient or the browser's history. A reload of
 * that answer is the browser's "send again?", and a second code costs
 * nothing: an unused one expires on its own after {@see Pairing::CODE_TTL}.
 *
 * @phpstan-type DeviceView array{id: int, label: string, kind: string, location: string, revoked: bool, revoked_auto: bool, revoked_until: int|null, online: bool, last_seen_at: int|null, version: string, warnings: list<string>}
 * @phpstan-type Code array{code: string, expires_at: int, url: string, kind: string, label: string, again: bool}
 */
final class DevicesPage {

	public const SLUG = 'waitcast-devices';

	public const CAPABILITY = Roles::MANAGE_DEVICES;

	/**
	 * The nonce action every form of the screen carries.
	 */
	public const NONCE = 'waitcast_devices';

	/**
	 * What a refused form said, field => reason, for this request only.
	 *
	 * @var array<string, string>
	 */
	private static array $errors = array();

	/**
	 * What a refused form posted, so the screen shows it again.
	 *
	 * @var array<string, mixed>
	 */
	private static array $old = array();

	/**
	 * The code a pairing made in this request, shown once.
	 *
	 * @var Code|null
	 */
	private static ?array $code = null;

	/**
	 * Hook the entry on `admin_menu` at 11, after {@see ContentPage} adds the
	 * WaitCast menu at the default 10, and the assets on
	 * `admin_enqueue_scripts`.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add WaitCast → Devices, and handle its forms on its `load-` hook, which
	 * runs before the screen prints anything, so a revoke can redirect.
	 */
	public static function menu(): void {
		$hook = add_submenu_page( ContentPage::SLUG, __( 'Devices', 'waitcast' ), __( 'Devices', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'handle' ) );
		}
	}

	/**
	 * The admin stylesheet and the QR of a new code, on this screen only.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( get_plugin_page_hookname( self::SLUG, ContentPage::SLUG ) !== $hook ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
		Qr::register();
		wp_enqueue_script( 'waitcast-admin-devices', Plugin::asset( 'js/admin-devices.js' ), array( Qr::HANDLE ), Plugin::assetVersion( 'js/admin-devices.js' ), true );
	}

	/**
	 * Handle a posted form: redirect after a revoke, or keep the code or the
	 * errors for {@see render()}.
	 */
	public static function handle(): void {
		if ( 'POST' !== sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
			return;
		}
		$redirect = self::process( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- process() checks the capability and the nonce before anything else.
		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Run a posted form. The capability and the nonce are checked first; a
	 * failure of either ends the request.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return string|null Where to go after a revoke, or null to render the code or the errors.
	 */
	public static function process( array $post ): ?string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage devices.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		self::$errors = array();
		self::$old    = $post;
		self::$code   = null;

		$action   = is_string( $post['waitcast_action'] ?? null ) ? $post['waitcast_action'] : '';
		$redirect = match ( $action ) {
			'pair'       => self::pair( $post ),
			'repair'     => self::repair( $post ),
			'revoke'     => self::revoke( $post ),
			'save_panel' => PanelSettings::process( $post, self::$errors ),
			default      => null,
		};
		if ( null !== $redirect ) {
			self::$old = array();
		}
		return $redirect;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage devices.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the filter and the message of a redirect; nothing is written.
		$filter    = LocationsPage::int( sanitize_key( (string) wp_unslash( $_GET['location'] ?? '' ) ) );
		$panel     = LocationsPage::int( sanitize_key( (string) wp_unslash( $_GET['panel'] ?? '' ) ) );
		$done      = sanitize_key( (string) ( $_GET['done'] ?? '' ) );
		$attention = '1' === sanitize_key( (string) wp_unslash( $_GET['attention'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$locations = self::locationNames();
		$errors    = self::$errors;
		$old       = self::$old;

		if ( $panel > 0 ) {
			$device = PanelSettings::panel( $panel );
			if ( null !== $device ) {
				$notice   = 'panel' === $done ? __( 'The panel\'s configuration was saved. The panel draws it at its next request.', 'waitcast' ) : '';
				$location = $locations[ (int) $device['location_id'] ] ?? '';
				$values   = PanelSettings::values( $device, $old );
				$layouts  = PanelSettings::layouts();
				$queues   = PanelSettings::queues( (int) $device['location_id'] );
				require Plugin::dir() . 'templates/admin/panel.php';
				return;
			}
			$errors = array( 'form' => __( 'This device is not an active panel.', 'waitcast' ) );
		}

		$filter  = isset( $locations[ $filter ] ) ? $filter : 0;
		$devices = self::devices( $filter, $locations, time(), $attention );
		$code    = self::$code;
		$notice  = 'revoked' === $done ? __( 'The device was revoked. Its next request is refused.', 'waitcast' ) : '';
		require Plugin::dir() . 'templates/admin/devices.php';
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string, string|int> $args More query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The locations by id, in name order.
	 *
	 * @return array<int, string>
	 */
	public static function locationNames(): array {
		$names = array();
		foreach ( Locations::where( array(), 'name' ) as $location ) {
			$names[ (int) $location['id'] ] = (string) $location['name'];
		}
		return $names;
	}

	/**
	 * The devices as the table shows them: the active ones first, by name,
	 * then the revoked ones. With `$attention`, only the active devices that
	 * report a warning: the "needs a look" filter the overview links to.
	 *
	 * @param int                $location  A location's id, or 0 for every one.
	 * @param array<int, string> $locations The locations' names.
	 * @param int                $now       Unix UTC timestamp.
	 * @param bool               $attention Keep only the devices that need a look.
	 * @return list<DeviceView>
	 */
	public static function devices( int $location, array $locations, int $now, bool $attention = false ): array {
		$rows = array();
		foreach ( Devices::where( $location > 0 ? array( 'location_id' => $location ) : array() ) as $device ) {
			$described = DeviceHealth::describe( $device, $now );
			$revoked   = null !== $described['revoked_at'];
			$health    = is_array( $described['health'] ) ? $described['health'] : array();
			$rows[]    = array(
				'id'            => (int) $described['id'],
				'label'         => (string) $described['label'],
				'kind'          => (string) $described['kind'],
				'location'      => $locations[ (int) $described['location_id'] ] ?? '',
				'revoked'       => $revoked,
				'revoked_auto'  => $revoked && empty( $device['revoked_by'] ),
				'revoked_until' => $revoked ? DailyJob::revokedUntil( (int) $described['revoked_at'] ) : null,
				'online'        => ! $revoked && true === $described['online'],
				'last_seen_at'  => is_int( $described['last_seen_at'] ) ? $described['last_seen_at'] : null,
				'version'       => is_string( $health['version'] ?? null ) ? $health['version'] : '',
				'warnings'      => $revoked || ! is_array( $described['warnings'] ) ? array() : array_values( array_filter( $described['warnings'], 'is_string' ) ),
			);
		}
		if ( $attention ) {
			// A revoked device carries no warning, so this keeps active ones only.
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => array() !== $row['warnings'] ) );
		}
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $a['revoked'], strtolower( $a['label'] ), $a['id'] ) <=> array( $b['revoked'], strtolower( $b['label'] ), $b['id'] )
		);
		return $rows;
	}

	/**
	 * A warning of {@see DeviceHealth::describe()} in words.
	 *
	 * @param string $warning The warning.
	 */
	public static function warning( string $warning ): string {
		return match ( $warning ) {
			DeviceHealth::WARN_OFFLINE        => __( 'Offline', 'waitcast' ),
			DeviceHealth::WARN_OUTDATED       => __( 'Runs an older version: reload it', 'waitcast' ),
			DeviceHealth::WARN_NOT_FULLSCREEN => __( 'Not in fullscreen', 'waitcast' ),
			DeviceHealth::WARN_NO_VOICE       => __( 'No voice to call tickets', 'waitcast' ),
			DeviceHealth::WARN_PENDING_MEDIA  => __( 'Media still downloading', 'waitcast' ),
			default                           => $warning,
		};
	}

	/**
	 * A device kind in words.
	 *
	 * @param string $kind {@see Devices::KINDS}.
	 */
	public static function kind( string $kind ): string {
		return Devices::KIND_PANEL === $kind ? __( 'Panel', 'waitcast' ) : __( 'Issuer', 'waitcast' );
	}

	/**
	 * Make a pairing and keep its code for this render. It never redirects:
	 * the code must not travel in an address.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function pair( array $post ): null {
		$kind     = LocationsPage::text( $post['kind'] ?? '' );
		$location = LocationsPage::int( $post['location'] ?? 0 );
		$label    = LocationsPage::text( $post['label'] ?? '' );
		if ( ! in_array( $kind, Devices::KINDS, true ) ) {
			self::$errors['kind'] = __( 'Choose an issuer or a panel.', 'waitcast' );
		}
		if ( null === Locations::find( $location ) ) {
			self::$errors['location'] = __( 'Choose one of the locations.', 'waitcast' );
		}
		if ( '' === $label || mb_strlen( $label ) > 50 ) {
			self::$errors['label'] = __( 'Give it a name, up to 50 characters.', 'waitcast' );
		}
		if ( array() !== self::$errors ) {
			return null;
		}
		$pairing = Pairing::create( $kind, $location, $label, get_current_user_id(), time() );
		if ( $pairing instanceof WP_Error ) {
			self::$errors['form'] = $pairing->get_error_message();
			return null;
		}
		self::$code = array(
			'code'       => $pairing['code'],
			'expires_at' => $pairing['expires_at'],
			'url'        => add_query_arg( 'code', $pairing['code'], Page::url() ),
			'kind'       => $kind,
			'label'      => $label,
			'again'      => false,
		);
		self::$old  = array();
		return null;
	}

	/**
	 * Make a code that pairs a listed device again (#113), for a device that
	 * lost its key or was replaced, keeping its name, location and panel
	 * settings. Like a new pairing, the code is rendered, never redirected.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function repair( array $post ): null {
		$id      = LocationsPage::int( $post['device'] ?? 0 );
		$pairing = Pairing::repair( $id, get_current_user_id(), time() );
		if ( $pairing instanceof WP_Error ) {
			self::$errors['form'] = $pairing->get_error_message();
			return null;
		}
		$device     = (array) Devices::find( $id );
		self::$code = array(
			'code'       => $pairing['code'],
			'expires_at' => $pairing['expires_at'],
			'url'        => add_query_arg( 'code', $pairing['code'], Page::url() ),
			'kind'       => (string) $device['kind'],
			'label'      => (string) $device['label'],
			'again'      => true,
		);
		self::$old  = array();
		return null;
	}

	/**
	 * Revoke a device.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function revoke( array $post ): ?string {
		$id = LocationsPage::int( $post['device'] ?? 0 );
		if ( null === Devices::find( $id ) ) {
			self::$errors['form'] = __( 'This device no longer exists.', 'waitcast' );
			return null;
		}
		$done = Pairing::revoke( $id, get_current_user_id(), time() );
		if ( $done instanceof WP_Error ) {
			self::$errors['form'] = $done->get_error_message();
			return null;
		}
		$args     = array( 'done' => 'revoked' );
		$location = LocationsPage::int( $post['filter'] ?? 0 );
		if ( $location > 0 ) {
			$args['location'] = $location;
		}
		if ( '1' === ( $post['attention'] ?? '' ) ) {
			$args['attention'] = 1;
		}
		return self::url( $args );
	}
}
