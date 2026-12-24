<?php
/**
 * Whether an issuer prints its tickets, and the code that opens its printer
 * panel.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Follow\Page as FollowPage;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\Sectors;
use WaitCast\Update\GithubUpdater;
use WP_Error;

/**
 * Printing per issuer (#599). The tablet prints by itself, over USB or
 * Bluetooth, to a receipt printer, or, on a computer, through the local
 * bridge (#605); the site only keeps what it should do:
 * whether it prints, how it connects, the paper's width and what a printer
 * that is not Epson's needs (#610: the QR as an image, the characters a line
 * holds, the code page's number) and its brand, in the device's `settings` JSON beside its
 * other switches. Off by default, so an issuer
 * that never had a printer shows nothing of it.
 *
 * The printer panel on the tablet opens only with a setup code a manager
 * makes on Devices: six digits, one at a time per issuer, spent once, valid
 * for {@see self::CODE_TTL}, and locked after {@see self::MAX_TRIES} wrong
 * tries. Only its keyed hash is stored, beside the time it ends and the
 * tries, and every change to it is a conditional update of the settings
 * string ({@see Devices::swapSettings()}), so two requests cannot both spend
 * it or both count the same try. Making it marks the issuer's signal, which
 * is how the tablet learns to open the panel.
 *
 * @phpstan-type Setup array{hash: string, until: int, tries: int}
 * @phpstan-type Config array{print: bool, connection: string, width: int, codepage: string, qr: string, qr_size: string, columns: int, codepage_number: int|null, profile: string}
 * @phpstan-type Sample array{prefix: string, sector: string, place: string, service: string}
 */
final class Printing {

	/**
	 * The characters of a follow token: 32 random bytes in URL-safe base64.
	 */
	private const TOKEN_LENGTH = 43;

	/**
	 * Whether the issuer prints each ticket it issues.
	 */
	public const PRINT = 'print';

	/**
	 * How the tablet reaches the printer.
	 */
	public const CONNECTION = 'print_connection';

	/**
	 * USB first: the tablet needs OTG; Bluetooth is the fallback; the local
	 * bridge (#605) is a computer's printer, reached through the program in
	 * `bridge/`, which the release attaches beside the zip.
	 */
	public const CONNECTIONS = array( 'usb', 'bluetooth', 'bridge' );

	/**
	 * The release assets of the local bridge (#605), by what the issuer's
	 * panel offers: `%s` is the running version.
	 */
	public const BRIDGE_ASSETS = array(
		'windows'   => 'waitcast-bridge-%s-windows-amd64.exe',
		'linux'     => 'waitcast-bridge-%s-linux-amd64',
		'checksums' => 'waitcast-bridge-%s.sha256',
	);

	/**
	 * The paper's width in millimetres.
	 */
	public const WIDTH = 'print_width';

	/**
	 * The two receipt widths; 80 mm first, the common one.
	 */
	public const WIDTHS = array( 80, 58 );

	/**
	 * The table the printer draws accented letters from.
	 */
	public const CODEPAGE = 'print_codepage';

	/**
	 * Code page 860 (Portuguese) first; 850 (Latin-1) for a printer
	 * without it. Both hold every accented letter Portuguese uses.
	 */
	public const CODEPAGES = array( 'cp860', 'cp850' );

	/**
	 * The number the printer gives the accents table (`ESC t n`, #610).
	 * Makers number their tables differently; absent, the paper uses
	 * Epson's numbers (3 for 860, 2 for 850).
	 */
	public const CODEPAGE_NUMBER = 'print_codepage_number';

	/**
	 * The highest table number `ESC t n` takes.
	 */
	public const CODEPAGE_NUMBER_MAX = 255;

	/**
	 * How the follow QR is printed (#610).
	 */
	public const QR = 'print_qr';

	/**
	 * As an image first: a raster prints on almost every thermal printer,
	 * while the printer's own QR command is missing from older and cheap
	 * models. `printer` sends fewer bytes, for a printer known to draw it.
	 */
	public const QRS = array( 'image', 'printer' );

	/**
	 * How large the follow QR prints (#719).
	 */
	public const QR_SIZE = 'print_qr_size';

	/**
	 * The sizes a manager may choose, largest first. The paper gives each its
	 * dots a module (`QR_SIZES` in `assets/js/escpos.js`), on either paper.
	 */
	public const QR_SIZES = array( 'large', 'medium', 'small' );

	/**
	 * The size an issuer never saved prints at: what each paper printed
	 * before the size could be chosen, so nothing changes until a manager
	 * chooses.
	 */
	public const QR_SIZE_DEFAULTS = array(
		80 => 'large',
		58 => 'medium',
	);

	/**
	 * The characters a line holds (#610).
	 */
	public const COLUMNS = 'print_columns';

	/**
	 * 0 takes them from the paper (48 on 80 mm, 32 on 58 mm); some 80 mm
	 * printers hold 42.
	 */
	public const COLUMN_COUNTS = array( 0, 48, 42, 32 );

	/**
	 * Where the issuer's printer brand is kept (#610), one of
	 * {@see PrinterProfiles::ids()}.
	 */
	public const PROFILE = 'print_profile';

	/**
	 * Where the setup code is kept in the settings.
	 */
	public const SETUP = 'printer_setup';

	/**
	 * How long a setup code is valid, in seconds.
	 */
	public const CODE_TTL = 600;

	/**
	 * How many digits a setup code has.
	 */
	public const CODE_LENGTH = 6;

	/**
	 * Wrong tries after which the code is spent.
	 */
	public const MAX_TRIES = 5;

	/**
	 * An issuer's configuration, read leniently: what is missing or
	 * unreadable reads as its default.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return Config
	 */
	public static function of( array $device ): array {
		$stored     = self::settings( $device );
		$connection = $stored[ self::CONNECTION ] ?? null;
		$width      = $stored[ self::WIDTH ] ?? null;
		$codepage   = $stored[ self::CODEPAGE ] ?? null;
		$qr         = $stored[ self::QR ] ?? null;
		$size       = $stored[ self::QR_SIZE ] ?? null;
		$columns    = $stored[ self::COLUMNS ] ?? null;
		$number     = $stored[ self::CODEPAGE_NUMBER ] ?? null;
		$profile    = $stored[ self::PROFILE ] ?? null;
		$width      = is_int( $width ) && in_array( $width, self::WIDTHS, true ) ? $width : self::WIDTHS[0];
		return array(
			'print'           => true === ( $stored[ self::PRINT ] ?? null ),
			'connection'      => is_string( $connection ) && in_array( $connection, self::CONNECTIONS, true ) ? $connection : self::CONNECTIONS[0],
			'width'           => $width,
			'codepage'        => is_string( $codepage ) && in_array( $codepage, self::CODEPAGES, true ) ? $codepage : self::CODEPAGES[0],
			'qr'              => is_string( $qr ) && in_array( $qr, self::QRS, true ) ? $qr : self::QRS[0],
			'qr_size'         => is_string( $size ) && in_array( $size, self::QR_SIZES, true ) ? $size : self::QR_SIZE_DEFAULTS[ $width ],
			'columns'         => is_int( $columns ) && in_array( $columns, self::COLUMN_COUNTS, true ) ? $columns : self::COLUMN_COUNTS[0],
			'codepage_number' => self::number( $number ),
			'profile'         => is_string( $profile ) && in_array( $profile, PrinterProfiles::ids(), true ) ? $profile : PrinterProfiles::ids()[0],
		);
	}

	/**
	 * A table number read leniently: one `ESC t n` takes, or null for the
	 * maker's default.
	 *
	 * @param mixed $value The stored value.
	 */
	private static function number( mixed $value ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= self::CODEPAGE_NUMBER_MAX ? $value : null;
	}

	/**
	 * Save an issuer's configuration, keeping whatever else its settings hold.
	 *
	 * @param int      $id         The device's id.
	 * @param bool     $prints     Whether it prints.
	 * @param string   $connection One of {@see self::CONNECTIONS}.
	 * @param int      $width      One of {@see self::WIDTHS}.
	 * @param string   $codepage   One of {@see self::CODEPAGES}.
	 * @param string   $qr         One of {@see self::QRS}.
	 * @param int      $columns    One of {@see self::COLUMN_COUNTS}.
	 * @param int|null $number     The table's number for `ESC t n`, or null for Epson's.
	 * @param string   $profile    One of {@see PrinterProfiles::ids()}.
	 * @param ?string  $size       One of {@see self::QR_SIZES}, or null to follow the paper's default.
	 * @return true|WP_Error
	 */
	public static function save( int $id, bool $prints, string $connection, int $width, string $codepage, string $qr = self::QRS[0], int $columns = 0, ?int $number = null, string $profile = 'generic', ?string $size = null ): true|WP_Error {
		$device = self::issuer( $id );
		if ( $device instanceof WP_Error ) {
			return $device;
		}
		if ( ! in_array( $connection, self::CONNECTIONS, true ) ) {
			return new WP_Error( 'waitcast_print_connection', __( 'Choose USB, Bluetooth or the local bridge.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $width, self::WIDTHS, true ) ) {
			return new WP_Error( 'waitcast_print_width', __( 'Choose a paper of 80 mm or 58 mm.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $codepage, self::CODEPAGES, true ) ) {
			return new WP_Error( 'waitcast_print_codepage', __( 'Choose the accents table the printer has.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $qr, self::QRS, true ) ) {
			return new WP_Error( 'waitcast_print_qr', __( 'Choose how the QR code is printed.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( null !== $size && ! in_array( $size, self::QR_SIZES, true ) ) {
			return new WP_Error( 'waitcast_print_qr_size', __( 'Choose the QR code\'s size.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $columns, self::COLUMN_COUNTS, true ) ) {
			return new WP_Error( 'waitcast_print_columns', __( 'Choose 48, 42 or 32 characters per line, or the paper\'s.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( null !== $number && null === self::number( $number ) ) {
			/* translators: %d: the highest table number. */
			return new WP_Error( 'waitcast_print_codepage_number', sprintf( __( 'Write a table number from 0 to %d, or leave it empty.', 'waitcast' ), self::CODEPAGE_NUMBER_MAX ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $profile, PrinterProfiles::ids(), true ) ) {
			return new WP_Error( 'waitcast_print_profile', __( 'Choose the printer\'s brand, or Custom.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$stored                     = self::settings( $device );
		$stored[ self::PRINT ]      = $prints;
		$stored[ self::CONNECTION ] = $connection;
		$stored[ self::WIDTH ]      = $width;
		$stored[ self::CODEPAGE ]   = $codepage;
		$stored[ self::QR ]         = $qr;
		$stored[ self::COLUMNS ]    = $columns;
		$stored[ self::PROFILE ]    = $profile;
		if ( null === $size ) {
			unset( $stored[ self::QR_SIZE ] );
		} else {
			$stored[ self::QR_SIZE ] = $size;
		}
		if ( null === $number ) {
			unset( $stored[ self::CODEPAGE_NUMBER ] );
		} else {
			$stored[ self::CODEPAGE_NUMBER ] = $number;
		}
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $stored ) ) );
	}

	/**
	 * Make a setup code for an issuer, replacing one still waiting. The
	 * code is returned once and never stored in clear.
	 *
	 * @param int $id  The device's id.
	 * @param int $now Unix UTC seconds.
	 * @return array{code: string, until: int}|WP_Error
	 */
	public static function setup( int $id, int $now ): array|WP_Error {
		$device = self::issuer( $id );
		if ( $device instanceof WP_Error ) {
			return $device;
		}
		$code                  = str_pad( (string) random_int( 0, 10 ** self::CODE_LENGTH - 1 ), self::CODE_LENGTH, '0', STR_PAD_LEFT );
		$stored                = self::settings( $device );
		$stored[ self::SETUP ] = array(
			'hash'  => self::hash( $id, $code ),
			'until' => $now + self::CODE_TTL,
			'tries' => 0,
		);
		if ( ! Devices::swapSettings( $id, $device['settings'], (string) wp_json_encode( $stored ) ) ) {
			return new WP_Error( 'waitcast_print_busy', __( 'The issuer changed in the meantime. Try again.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return array(
			'code'  => $code,
			'until' => $now + self::CODE_TTL,
		);
	}

	/**
	 * Where the issuer's panel downloads the local bridge (#605): the
	 * release of the version running, never `releases/latest`, so the bridge
	 * offered is the one this version was built and tested with. A version
	 * not released yet (develop on testes) has no such release.
	 *
	 * @return array{windows: string, linux: string, checksums: string}
	 */
	public static function bridgeDownloads(): array {
		$base = 'https://github.com/' . GithubUpdater::REPO . '/releases/download/v' . Plugin::VERSION . '/';
		return array(
			'windows'   => $base . sprintf( self::BRIDGE_ASSETS['windows'], Plugin::VERSION ),
			'linux'     => $base . sprintf( self::BRIDGE_ASSETS['linux'], Plugin::VERSION ),
			'checksums' => $base . sprintf( self::BRIDGE_ASSETS['checksums'], Plugin::VERSION ),
		);
	}

	/**
	 * When the waiting setup code ends, or null when none is waiting. The
	 * issuer opens its code prompt while one waits.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC seconds.
	 */
	public static function until( array $device, int $now ): ?int {
		$setup = self::waiting( $device, $now );
		return null === $setup ? null : $setup['until'];
	}

	/**
	 * Spend a setup code typed on the issuer. A wrong code counts a try, and
	 * the last allowed try spends the code; the right one spends it too.
	 *
	 * @param int    $id   The device's id.
	 * @param string $code What was typed.
	 * @param int    $now  Unix UTC seconds.
	 * @return true|WP_Error
	 */
	public static function claim( int $id, string $code, int $now ): true|WP_Error {
		$device = self::issuer( $id );
		if ( $device instanceof WP_Error ) {
			return $device;
		}
		$setup = self::waiting( $device, $now );
		if ( null === $setup ) {
			return new WP_Error( 'waitcast_print_no_code', __( 'There is no setup code for this issuer. Make one on Devices, in this issuer\'s configuration.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$stored = self::settings( $device );
		$right  = 1 === preg_match( '/^\d{' . self::CODE_LENGTH . '}$/', $code ) && hash_equals( $setup['hash'], self::hash( $id, $code ) );
		$tries  = $setup['tries'] + 1;
		if ( $right || $tries >= self::MAX_TRIES ) {
			unset( $stored[ self::SETUP ] );
		} else {
			$stored[ self::SETUP ]['tries'] = $tries;
		}
		if ( ! Devices::swapSettings( $id, $device['settings'], (string) wp_json_encode( $stored ) ) ) {
			return new WP_Error( 'waitcast_print_busy', __( 'The code was used in the meantime. Make a new one on Devices.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( $right ) {
			return true;
		}
		return $tries >= self::MAX_TRIES
			? new WP_Error( 'waitcast_print_locked', __( 'Too many wrong codes. Make a new one on Devices.', 'waitcast' ), array( 'status' => 403 ) )
			: new WP_Error( 'waitcast_print_wrong', __( 'That is not the code. Check it and try again.', 'waitcast' ), array( 'status' => 403 ) );
	}

	/**
	 * What the issuer's state carries of printing.
	 *
	 * @param array<string, mixed>      $device   The device's row.
	 * @param array<string, mixed>|null $location Its location's row.
	 * @param int                       $now      Unix UTC seconds.
	 * @return array{print: bool, connection: string, width: int, codepage: string, qr: string, qr_size: string, columns: int, codepage_number: int|null, profile: string, header: list<string>, notes: array{follow: string, panel: string}, setup_until: int|null, test: array{id: string, until: int, paper: string}|null, sample: Sample|null, follow_length: int}
	 */
	public static function state( array $device, ?array $location, int $now ): array {
		return self::of( $device ) + array(
			'header'        => PaperHeader::lines( $location ),
			// The two lines under the QR code (#721), the defaults when none is saved.
			'notes'         => PaperNotes::of( $location ),
			'setup_until'   => self::until( $device, $now ),
			// A test a manager asked from Devices (#605), printed once.
			'test'          => PrintTest::pending( $device, $now ),
			'sample'        => null === $location ? null : self::sample( $location ),
			// The test print's QR is as long as a follow address and in the
			// same encoding mode (`escpos.testQr()`, #719), so it is drawn at
			// the same size and density as a real ticket's.
			'follow_length' => mb_strlen( FollowPage::url( str_repeat( 'x', self::TOKEN_LENGTH ) ) ),
		);
	}

	/**
	 * What the test print shows of a ticket: the code a general ticket of
	 * the location's first active service would open with, as the issuer
	 * shows it, and that service's sector, place and name. Null when the
	 * location has no active service.
	 *
	 * @param array<string, mixed> $location The location's row.
	 * @return Sample|null
	 */
	public static function sample( array $location ): ?array {
		$id  = (int) $location['id'];
		$row = Services::where(
			array(
				'location_id' => $id,
				'active'      => true,
			),
			'position'
		)[0] ?? null;
		if ( null === $row ) {
			return null;
		}
		// As TicketService numbers it and Codes::shown() draws it: by sector
		// the queue's code opens it, set apart where several sectors meet
		// and left out where one does; by service the general letter does.
		$queue   = Locations::bySector( $location ) ? Queues::find( (int) $row['queue_id'] ) : null;
		$code    = null === $queue ? '' : (string) $queue['code'];
		$several = Sectors::several( $id );
		$sector  = $several ? Sectors::of( (int) $row['queue_id'] ) : array(
			'name'  => '',
			'place' => '',
		);
		return array(
			'prefix'  => '' === $code ? (string) $row['prefix_general'] : ( $several ? $code . ' ' : '' ),
			'sector'  => $sector['name'],
			'place'   => $sector['place'],
			'service' => (string) $row['name'],
		);
	}

	/**
	 * The waiting setup code, or null when none is or it ended.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @param int                  $now    Unix UTC seconds.
	 * @return Setup|null
	 */
	private static function waiting( array $device, int $now ): ?array {
		$setup = self::settings( $device )[ self::SETUP ] ?? null;
		if ( ! is_array( $setup ) || ! is_string( $setup['hash'] ?? null ) || ! is_int( $setup['until'] ?? null ) || ! is_int( $setup['tries'] ?? null ) ) {
			return null;
		}
		if ( $setup['until'] <= $now || $setup['tries'] >= self::MAX_TRIES ) {
			return null;
		}
		return array(
			'hash'  => $setup['hash'],
			'until' => $setup['until'],
			'tries' => $setup['tries'],
		);
	}

	/**
	 * An active issuer's row, or why it is not one.
	 *
	 * @param int $id The device's id.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function issuer( int $id ): array|WP_Error {
		$device = Devices::active( $id, Devices::KIND_ISSUER );
		if ( null === $device ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		return $device;
	}

	/**
	 * A device's settings, decoded; {@see PrintTest} keeps its request there.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return array<string, mixed>
	 */
	public static function settings( array $device ): array {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The keyed hash a code is kept as, bound to its issuer.
	 *
	 * @param int    $id   The device's id.
	 * @param string $code The code.
	 */
	private static function hash( int $id, string $code ): string {
		return Encryption::hash( $id . ':' . $code, 'printer-setup' );
	}
}
