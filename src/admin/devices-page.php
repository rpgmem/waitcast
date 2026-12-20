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
use WaitCast\Issuer\Mode;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\PrintTest;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Diagnostics;
use WaitCast\Plugin;
use WaitCast\Queue\DailyJob;
use WP_Error;

/**
 * The paired issuers and panels, their health, a pairing code and revoke
 * (#48), as #1's "Admin · Dispositivos" mockup lays them out, and a
 * panel's configuration ({@see PanelSettings}, #50), and the consoles in
 * use today ({@see Consoles}, #336).
 *
 * Server-rendered and posting back to itself like {@see LocationsPage}, with
 * one difference: a pairing code is shown on the answer to the post that
 * made it, never through a redirect, because the code is not stored and must
 * not travel in an address, a transient or the browser's history. A reload of
 * that answer is the browser's "send again?", and a second code costs
 * nothing: an unused one expires on its own after {@see Pairing::CODE_TTL}.
 *
 * @phpstan-type DeviceView array{id: int, label: string, kind: string, location: string, revoked: bool, revoked_auto: bool, revoked_until: int|null, online: bool, last_seen_at: int|null, version: string, storage: string, printer: string, group: string, warnings: list<string>, notes: list<string>}
 * @phpstan-type Code array{code: string, expires_at: int, url: string, kind: string, label: string, again: bool}
 */
final class DevicesPage {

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
	 * The QR of a new code; {@see Menu::enqueue()} calls it on this section
	 * only.
	 */
	public static function enqueue(): void {
		Qr::register();
		wp_enqueue_script( 'waitcast-admin-toggle', Plugin::asset( 'js/admin-toggle.js' ), array(), Plugin::assetVersion( 'js/admin-toggle.js' ), true );
		wp_enqueue_script( 'waitcast-admin-devices', Plugin::asset( 'js/admin-devices.js' ), array( Qr::HANDLE ), Plugin::assetVersion( 'js/admin-devices.js' ), true );
		// An issuer's Print test asks and then reads its outcome (#605).
		wp_enqueue_script( 'waitcast-admin-print-test', Plugin::asset( 'js/admin-print-test.js' ), array(), Plugin::assetVersion( 'js/admin-print-test.js' ), true );
		// A printer brand fills the paper's fields, and offers a suggestion (#610).
		wp_enqueue_script( 'waitcast-admin-printer-profile', Plugin::asset( 'js/admin-printer-profile.js' ), array(), Plugin::assetVersion( 'js/admin-printer-profile.js' ), true );
		wp_localize_script(
			'waitcast-admin-print-test',
			'waitcastPrintTest',
			array(
				'root'  => esc_url_raw( rest_url( 'waitcast/v1/devices/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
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
			'pair'        => self::pair( $post ),
			'repair'      => self::repair( $post ),
			'revoke'      => self::revoke( $post ),
			'save_panel'  => PanelSettings::process( $post, self::$errors ),
			'copy_panel'  => PanelSettings::copy( $post, self::$errors ),
			'diagnostic'  => self::diagnostic( $post ),
			'save_issuer' => IssuerSettings::process( $post, self::$errors ),
			'printer'     => IssuerSettings::setup( $post, self::$errors ),
			'release'     => Consoles::release( $post, self::$errors ),
			default       => null,
		};
		// The setup code's form posts no settings, so the screen it renders on
		// reads what is stored rather than an empty post.
		if ( null !== $redirect || 'printer' === $action ) {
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
		$issuer    = LocationsPage::int( sanitize_key( (string) wp_unslash( $_GET['issuer'] ?? '' ) ) );
		$done      = sanitize_key( (string) ( $_GET['done'] ?? '' ) );
		$attention = '1' === sanitize_key( (string) wp_unslash( $_GET['attention'] ?? '' ) );
		$copied    = preg_replace( '/[^0-9,]/', '', sanitize_text_field( (string) wp_unslash( $_GET['copied'] ?? '' ) ) );
		$refused   = preg_replace( '/[^0-9,]/', '', sanitize_text_field( (string) wp_unslash( $_GET['refused'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$locations = self::locationNames();
		$errors    = self::$errors;
		$old       = self::$old;

		if ( $panel > 0 ) {
			$device = PanelSettings::panel( $panel );
			if ( null !== $device ) {
				$notice = match ( $done ) {
					'panel'  => __( 'The panel\'s configuration was saved. The panel draws it at its next request.', 'waitcast' ),
					'copied' => PanelSettings::summary( (string) $copied, (string) $refused ),
					default  => self::diagnosticNotice( $done ),
				};
				$others   = PanelSettings::others( $device, $locations );
				$card     = Diagnostics::current( $panel, time() );
				$location = $locations[ (int) $device['location_id'] ] ?? '';
				$values   = PanelSettings::values( $device, $old );
				$layouts  = PanelSettings::layouts();
				$queues   = PanelSettings::queues( (int) $device['location_id'] );
				require Plugin::dir() . 'templates/admin/panel.php';
				return;
			}
			$errors = array( 'form' => __( 'This device is not an active panel.', 'waitcast' ) );
		}

		if ( $issuer > 0 ) {
			$device = IssuerSettings::issuer( $issuer );
			if ( null !== $device ) {
				$notice   = 'issuer' === $done ? __( 'The issuer\'s configuration was saved. The issuer and the follow pages of its tickets show it at their next request.', 'waitcast' ) : '';
				$location = $locations[ (int) $device['location_id'] ] ?? '';
				$values   = IssuerSettings::values( $device, $old );
				$modes    = Mode::offered( Mode::of( $device ) );
				$booking  = IssuerSettings::bookingNotice( $device );
				$purposes = Purpose::offered();
				$labels   = IssuerSettings::labels();
				$setup    = IssuerSettings::madeCode();
				// The Print test button and the last test's outcome (#605).
				$print_test = PrintTest::view( $device, time() );
				// The brand the printer looks like, offered before it is saved (#610).
				$suggestion = IssuerSettings::printerSuggestion( $device, time() );
				require Plugin::dir() . 'templates/admin/issuer.php';
				return;
			}
			$errors = array( 'form' => __( 'This device is not an active issuer.', 'waitcast' ) );
		}

		$filter   = isset( $locations[ $filter ] ) ? $filter : 0;
		$devices  = self::devices( $filter, $locations, time(), $attention );
		$consoles = Consoles::rows( $filter, $locations, time() );
		$code     = self::$code;
		$notice   = match ( $done ) {
			'revoked'       => __( 'The device was revoked. Its next request is refused.', 'waitcast' ),
			'desk_released' => __( 'The desk was released. Its operator chooses a desk again on the console.', 'waitcast' ),
			default         => self::diagnosticNotice( $done ),
		};
		require Plugin::dir() . 'templates/admin/devices.php';
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string, string|int> $args More query arguments.
	 */
	public static function url( array $args = array() ): string {
		return Menu::url( Menu::DEVICES, $args );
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
			$described    = DeviceHealth::describe( $device, $now );
			$revoked      = null !== $described['revoked_at'];
			$health       = is_array( $described['health'] ) ? $described['health'] : array();
			$row          = array(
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
				'storage'       => $revoked ? '' : self::storage( $health ),
				'printer'       => $revoked ? '' : self::printer( $device, $health ),
				// Where a panel sits in its sync group (#651).
				'group'         => $revoked ? '' : SyncGroupsPage::place( $device ),
				'warnings'      => $revoked || ! is_array( $described['warnings'] ) ? array() : array_values( array_filter( $described['warnings'], 'is_string' ) ),
			);
			$row['notes'] = array_map( static fn( string $warning ): string => self::warning( $warning, $health ), $row['warnings'] );
			$rows[]       = $row;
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
	 * A panel's media storage in words (#238): what it holds of its limit,
	 * or an empty string when it never said.
	 *
	 * @param array<string, mixed> $health The device's cleaned report.
	 */
	public static function storage( array $health ): string {
		$used  = $health['cache_bytes'] ?? null;
		$limit = $health['cache_limit'] ?? null;
		if ( ! is_int( $used ) ) {
			return '';
		}
		if ( ! is_int( $limit ) || 0 === $limit ) {
			return (string) size_format( $used );
		}
		/* translators: 1: the size the panel holds, 2: its limit, such as "182 MB of 500 MB". */
		return sprintf( __( '%1$s of %2$s', 'waitcast' ), size_format( $used ), size_format( $limit ) );
	}

	/**
	 * An issuer's printer in words (#599), for an issuer set to print, or an
	 * empty string. Only the neutral states: no paper and a lost printer are
	 * warnings, and say so in their own column.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param array<string, mixed> $health The device's cleaned report.
	 */
	public static function printer( array $device, array $health ): string {
		if ( Devices::KIND_ISSUER !== ( $device['kind'] ?? '' ) || ! Printing::of( $device )['print'] ) {
			return '';
		}
		// What the bridge needs a look for (#605) is its own warning.
		if ( array() !== DeviceHealth::bridgeWarnings( $device, DeviceHealth::clean( $health ) ) ) {
			return '';
		}
		$state = $health['printer'] ?? null;
		if ( 'ready' === $state ) {
			$text = is_int( $health['printed_at'] ?? null )
				/* translators: %s: a time of day. */
				? sprintf( __( 'Printer ready, last print at %s', 'waitcast' ), wp_date( (string) get_option( 'time_format' ), $health['printed_at'] ) )
				: __( 'Printer ready', 'waitcast' );
			return implode( ' · ', array_merge( array( $text ), self::printerParts( $device, $health ) ) );
		}
		return in_array( $state, array( 'no_paper', 'disconnected' ), true ) ? '' : __( 'No printer connected', 'waitcast' );
	}

	/**
	 * The printer's name and, through the local bridge (#605), the bridge's
	 * version, for the line under a ready printer.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param array<string, mixed> $health The device's cleaned report.
	 * @return list<string>
	 */
	private static function printerParts( array $device, array $health ): array {
		$parts = array();
		if ( is_string( $health['printer_name'] ?? null ) && '' !== $health['printer_name'] ) {
			$parts[] = $health['printer_name'];
		}
		if ( 'bridge' === Printing::of( $device )['connection'] && is_string( $health['bridge_version'] ?? null ) ) {
			/* translators: %s: the local bridge's version, such as "1.8.0". */
			$parts[] = sprintf( __( 'Bridge %s', 'waitcast' ), $health['bridge_version'] );
		}
		return $parts;
	}

	/**
	 * A warning of {@see DeviceHealth::describe()} in words, with the detail
	 * the report gives where it has one (#238).
	 *
	 * @param string               $warning The warning.
	 * @param array<string, mixed> $health  The device's cleaned report.
	 */
	public static function warning( string $warning, array $health = array() ): string {
		$count = static fn( string $key ): int => is_int( $health[ $key ] ?? null ) ? $health[ $key ] : 0;
		$time  = static fn( string $key ): string => is_int( $health[ $key ] ?? null ) ? (string) wp_date( (string) get_option( 'time_format' ), $health[ $key ] ) : '';
		if ( DeviceHealth::WARN_PENDING_MEDIA === $warning && $count( 'pending_items' ) > 0 && '' !== $time( 'pending_since' ) ) {
			/* translators: 1: a number of media files, 2: a time of day. */
			return sprintf( _n( 'Downloading %1$d file since %2$s', 'Downloading %1$d files since %2$s', $count( 'pending_items' ), 'waitcast' ), $count( 'pending_items' ), $time( 'pending_since' ) );
		}
		if ( DeviceHealth::WARN_MEDIA_TOO_BIG === $warning ) {
			/* translators: 1: a number of media files, 2: a size, such as "38 MB". */
			return sprintf( _n( '%1$d file does not fit the storage limit, %2$s short: remove or shorten media on the Content screen', '%1$d files do not fit the storage limit, %2$s short: remove or shorten media on the Content screen', max( 1, $count( 'excluded_items' ) ), 'waitcast' ), max( 1, $count( 'excluded_items' ) ), size_format( $count( 'short_bytes' ) ) );
		}
		if ( DeviceHealth::WARN_MEDIA_MISMATCH === $warning ) {
			/* translators: %d: a number of media files. */
			return sprintf( _n( '%d file does not match the site: check the media on the Content screen', '%d files do not match the site: check the media on the Content screen', max( 1, $count( 'rejected_items' ) ), 'waitcast' ), max( 1, $count( 'rejected_items' ) ) );
		}
		if ( DeviceHealth::WARN_CONTENT_STUCK === $warning ) {
			$step  = is_string( $health['stall_step'] ?? null ) ? $health['stall_step'] : '';
			$where = match ( $step ) {
				'decode', 'first-frame'          => __( 'it stopped while drawing the picture', 'waitcast' ),
				'source', 'sourced', 'no-source' => __( 'it stopped while reading the stored file', 'waitcast' ),
				'show'                           => __( 'it stopped before it was drawn', 'waitcast' ),
				default                          => '',
			};
			$items = max( 1, $count( 'stalled_items' ) );
			/* translators: %d: a number of screen items. */
			$text = sprintf( _n( '%d screen item does not show and is skipped: check it on the Content screen', '%d screen items do not show and are skipped: check them on the Content screen', $items, 'waitcast' ), $items );
			/* translators: 1: the warning, 2: where the last item stopped, such as "it stopped while drawing the picture". */
			return '' === $where ? $text : sprintf( __( '%1$s (%2$s)', 'waitcast' ), $text, $where );
		}
		if ( DeviceHealth::WARN_BRIDGE_OUTDATED === $warning ) {
			$version = is_string( $health['bridge_version'] ?? null ) ? $health['bridge_version'] : '';
			return '' === $version
				? __( 'Bridge out of date: download the new bridge from the issuer\'s printer panel and open it to update', 'waitcast' )
				/* translators: %s: the local bridge's version, such as "1.8.0". */
				: sprintf( __( 'Bridge out of date (%s): download the new bridge from the issuer\'s printer panel and open it to update', 'waitcast' ), $version );
		}
		if ( DeviceHealth::WARN_OUTDATED === $warning ) {
			return self::outdated( $health );
		}
		if ( DeviceHealth::WARN_CLOCK_OFF === $warning && is_int( $health['clock_offset'] ?? null ) ) {
			$span = human_time_diff( 0, abs( $health['clock_offset'] ) );
			return $health['clock_offset'] > 0
				/* translators: %s: a length of time, such as "5 minutes". */
				? sprintf( __( 'The computer\'s clock is %s behind the site: the panel follows the site, but correct the computer\'s date and time', 'waitcast' ), $span )
				/* translators: %s: a length of time, such as "5 minutes". */
				: sprintf( __( 'The computer\'s clock is %s ahead of the site: the panel follows the site, but correct the computer\'s date and time', 'waitcast' ), $span );
		}
		if ( DeviceHealth::WARN_UNSTABLE === $warning ) {
			/* translators: 1: a number of failed requests, 2: a time of day. */
			return sprintf( _n( 'Unstable connection: %1$d failure in the last hour, the last at %2$s', 'Unstable connection: %1$d failures in the last hour, the last at %2$s', max( 1, $count( 'failures' ) ), 'waitcast' ), max( 1, $count( 'failures' ) ), $time( 'failed_at' ) );
		}
		if ( DeviceHealth::WARN_SITE_ERRORS === $warning ) {
			/* translators: 1: a number of requests the site answered with an error, 2: a time of day. */
			return sprintf( _n( 'The site answered with an error %1$d time in the last hour, the last at %2$s: an update or a site outage, not the device', 'The site answered with an error %1$d times in the last hour, the last at %2$s: an update or a site outage, not the device', max( 1, $count( 'site_errors' ) ), 'waitcast' ), max( 1, $count( 'site_errors' ) ), $time( 'site_error_at' ) );
		}
		if ( DeviceHealth::WARN_VOICE_FAILED === $warning ) {
			/* translators: 1: a number of calls the voice did not say, 2: a time of day. */
			return sprintf( _n( 'The voice did not say %1$d call in the last hour, the last at %2$s: only the chime played. Restart the browser on the panel', 'The voice did not say %1$d calls in the last hour, the last at %2$s: only the chime played. Restart the browser on the panel', max( 1, $count( 'voice_failures' ) ), 'waitcast' ), max( 1, $count( 'voice_failures' ) ), $time( 'voice_failure_at' ) );
		}
		if ( DeviceHealth::WARN_STREAM_FAILED === $warning ) {
			/* translators: 1: a number of times an online video would not play, 2: a time of day. */
			return sprintf( _n( 'An online video did not play %1$d time in the last hour, the last at %2$s: the panel showed the next item. Check the video\'s address, and that the video or stream is still on', 'An online video did not play %1$d times in the last hour, the last at %2$s: the panel showed the next item. Check the video\'s address, and that the video or stream is still on', max( 1, $count( 'stream_failures' ) ), 'waitcast' ), max( 1, $count( 'stream_failures' ) ), $time( 'stream_failure_at' ) );
		}
		return match ( $warning ) {
			DeviceHealth::WARN_PRINTER_PAPER  => __( 'The printer is out of paper: tickets are issued but not printed', 'waitcast' ),
			DeviceHealth::WARN_PRINTER_GONE   => __( 'The printer is disconnected: tickets are issued but not printed', 'waitcast' ),
			DeviceHealth::WARN_BRIDGE_MISSING => __( 'Bridge not found: the issuer is set to print through the local bridge, but did not find it on its computer', 'waitcast' ),
			DeviceHealth::WARN_BRIDGE_NO_PRINTER => __( 'Bridge without a printer: choose the printer on the issuer\'s printer panel', 'waitcast' ),
			DeviceHealth::WARN_OFFLINE        => __( 'Offline', 'waitcast' ),
			DeviceHealth::WARN_NOT_FULLSCREEN => __( 'Not in fullscreen', 'waitcast' ),
			DeviceHealth::WARN_NO_VOICE       => __( 'No voice to call tickets', 'waitcast' ),
			DeviceHealth::WARN_PENDING_MEDIA  => __( 'Media still downloading', 'waitcast' ),
			default                           => $warning,
		};
	}

	/**
	 * The outdated warning (#416): both versions, then whether the device
	 * updates by itself and what holds it, from the reasons its last check
	 * reported. A page older than those reasons sends none, and is told
	 * when it would update and when it needs a reload by hand.
	 *
	 * @param array<string, mixed> $health The device's cleaned report.
	 */
	private static function outdated( array $health ): string {
		$runs = is_string( $health['version'] ?? null ) && '' !== $health['version'] ? $health['version'] : '?';
		/* translators: 1: the version the device runs, 2: the version the site has. */
		$head  = sprintf( __( 'Runs version %1$s; the site has %2$s.', 'waitcast' ), $runs, Plugin::VERSION );
		$holds = is_array( $health['update_hold'] ?? null ) ? $health['update_hold'] : null;
		if ( null === $holds ) {
			$tail = __( 'It updates by itself at a quiet moment, if its sound plays without a tap; otherwise reload it by hand.', 'waitcast' );
		} elseif ( in_array( 'storage', $holds, true ) ) {
			$tail = __( 'It cannot update by itself: the browser keeps no storage for the site. Reload it by hand.', 'waitcast' );
		} elseif ( in_array( 'repeat', $holds, true ) ) {
			$tail = __( 'It already reloaded for this version and still runs the old page, so a cache is likely serving it. Clear the site\'s cache, then reload it by hand.', 'waitcast' );
		} elseif ( in_array( 'sound', $holds, true ) ) {
			$tail = __( 'It cannot update by itself: its sound needed a tap at the last start. Reload it and tap Sound, or let the site play sound without a tap (see Documentation, Devices).', 'waitcast' );
		} elseif ( array() === $holds ) {
			$tail = __( 'It updates by itself at its next check.', 'waitcast' );
		} else {
			$why = array_map(
				static fn( string $hold ): string => match ( $hold ) {
					'alert'   => __( 'a message or emergency notice is on screen', 'waitcast' ),
					'calling' => __( 'a call is on screen', 'waitcast' ),
					'waiting' => __( 'people are waiting', 'waitcast' ),
					'busy'    => __( 'someone is taking a ticket', 'waitcast' ),
					default   => __( 'it waits for the next item on screen or the closing', 'waitcast' ),
				},
				$holds
			);
			/* translators: %s: what keeps the device from updating, such as "people are waiting". */
			$tail = sprintf( __( 'It updates by itself once nothing holds it; now %s.', 'waitcast' ), implode( wp_get_list_item_separator(), $why ) );
		}
		return $head . ' ' . $tail;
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
	 * Show or hide a panel's diagnostic card (#292); the model checks the
	 * capability again, whoever calls it.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function diagnostic( array $post ): ?string {
		$id      = LocationsPage::int( $post['device'] ?? 0 );
		$hide    = '1' === ( $post['hide'] ?? '' );
		$minutes = LocationsPage::int( $post['minutes'] ?? Diagnostics::MINUTES_DEFAULT );
		$done    = $hide ? Diagnostics::hide( $id, time() ) : Diagnostics::show( $id, $minutes, time() );
		if ( $done instanceof WP_Error ) {
			self::$errors['form'] = $done->get_error_message();
			return null;
		}
		$args = array( 'done' => $hide ? 'diagnostic_hidden' : 'diagnostic_shown' );
		if ( 'panel' === ( $post['back'] ?? '' ) ) {
			$args['panel'] = $id;
		}
		return self::url( $args );
	}

	/**
	 * What the screen says after a diagnostic command, or nothing.
	 *
	 * @param string $done The redirect's `done`.
	 */
	public static function diagnosticNotice( string $done ): string {
		return match ( $done ) {
			'diagnostic_shown'  => __( 'The panel shows its diagnostics from its next request, and sends a health report when it opens them.', 'waitcast' ),
			'diagnostic_hidden' => __( 'The panel hides its diagnostics at its next request.', 'waitcast' ),
			default             => '',
		};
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
