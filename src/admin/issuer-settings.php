<?php
/**
 * WaitCast → Devices → an issuer's configuration.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Retention;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Relocation;
use WaitCast\Issuer\Booking;
use WaitCast\Issuer\Display;
use WaitCast\Issuer\Mode;
use WaitCast\Issuer\PrinterProfiles;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\Purpose;
use WaitCast\Issuer\QueueChoice;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * An issuer's configuration on the devices screen (#332): what it is for
 * ({@see Purpose}, #376), what it offers ({@see Mode}, #305), what it and the follow page of its tickets show of
 * the wait, whether it reads a booking's QR code, and which camera
 * reads a booking's code ({@see Display}). One form, saved through the two
 * models, so their rules stay theirs.
 */
final class IssuerSettings {

	/**
	 * The printer setup code made in this request (#599), shown once on
	 * the answer to the post that made it, like a pairing code.
	 *
	 * @var array{code: string, until: int}|null
	 */
	private static ?array $setup = null;

	/**
	 * A device the screen may configure: an active issuer.
	 *
	 * @param int $id Device id.
	 * @return array<string, mixed>|null The row, or null.
	 */
	public static function issuer( int $id ): ?array {
		$device = Devices::active( $id, Devices::KIND_ISSUER );
		if ( null === $device ) {
			return null;
		}
		return $device;
	}

	/**
	 * The brand the issuer's printer looks like, when it is not the brand
	 * saved (#610), with what the issuer reported of the printer; or null.
	 * The card only offers it: the form's fields change when the manager
	 * picks it, and nothing is saved until the manager saves.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @param int                  $now    Unix UTC seconds.
	 * @return array{id: string, label: string, seen: string}|null
	 */
	public static function printerSuggestion( array $device, int $now ): ?array {
		$health = DeviceHealth::describe( $device, $now )['health'];
		if ( ! is_array( $health ) ) {
			return null;
		}
		$vendor = is_int( $health['printer_vendor'] ?? null ) ? $health['printer_vendor'] : null;
		$name   = is_string( $health['printer_name'] ?? null ) ? $health['printer_name'] : null;
		$id     = PrinterProfiles::suggest( $vendor, $name );
		if ( null === $id || Printing::of( $device )['profile'] === $id ) {
			return null;
		}
		$seen = array_filter( array( (string) $name, null === $vendor ? '' : sprintf( 'USB %04X', $vendor ) ) );
		return array(
			'id'    => $id,
			'label' => PrinterProfiles::label( $id ),
			'seen'  => implode( ' · ', $seen ),
		);
	}

	/**
	 * What the issuer's Offers card says when the issuer offers bookings and
	 * has no calendar to show under "Book another day", or '' (#436). Read
	 * from what is stored, since that is what the issuer does now.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 */
	public static function bookingNotice( array $device ): string {
		if ( ! Purpose::queues( Purpose::of( $device ) ) || ! Mode::books( Mode::of( $device ) ) || Booking::offersCalendar( (int) $device['location_id'] ) ) {
			return '';
		}
		return __( 'This issuer offers bookings, but no active service of its location links a calendar that can be booked from an issuer, so it does not show "Book another day". The location\'s Queues and services tab says why for each linked calendar.', 'waitcast' );
	}

	/**
	 * Save a posted configuration. The mode and the camera are checked before
	 * anything is written, so a refusal leaves the issuer as it was.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with field => reason on a refusal.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( array $post, array &$errors ): ?string {
		$id     = LocationsPage::int( $post['device'] ?? 0 );
		$device = self::issuer( $id );
		if ( null === $device ) {
			$errors['form'] = __( 'This device is not an active issuer.', 'waitcast' );
			return null;
		}
		$purposes = Purpose::offered();
		$purpose  = isset( $post['purpose'] ) ? LocationsPage::text( $post['purpose'] ) : null;
		if ( null !== $purpose && ! array_key_exists( $purpose, $purposes ) ) {
			$errors['purpose'] = __( 'Choose what this issuer is for.', 'waitcast' );
		}
		$offered = Mode::offered( Mode::of( $device ) );
		$mode    = isset( $post['mode'] ) ? LocationsPage::text( $post['mode'] ) : null;
		if ( null !== $mode && ! array_key_exists( $mode, $offered ) ) {
			$errors['mode'] = __( 'Choose what this issuer offers.', 'waitcast' );
		}
		$camera = LocationsPage::text( $post['camera'] ?? Display::CAMERAS[0] );
		if ( ! in_array( $camera, Display::CAMERAS, true ) ) {
			$errors['camera'] = __( 'Choose the back or the front camera.', 'waitcast' );
		}
		$title = LocationsPage::text( $post[ Display::CLOSED_TITLE ] ?? '' );
		if ( mb_strlen( $title ) > Display::CLOSED_TITLE_MAX ) {
			/* translators: %d: the most characters the title may have. */
			$errors[ Display::CLOSED_TITLE ] = sprintf( __( 'Write the title in %d characters or fewer.', 'waitcast' ), Display::CLOSED_TITLE_MAX );
		}
		$connection = LocationsPage::text( $post[ Printing::CONNECTION ] ?? Printing::CONNECTIONS[0] );
		if ( ! in_array( $connection, Printing::CONNECTIONS, true ) ) {
			$errors[ Printing::CONNECTION ] = __( 'Choose USB, Bluetooth or the local bridge.', 'waitcast' );
		}
		$width = LocationsPage::int( $post[ Printing::WIDTH ] ?? Printing::WIDTHS[0] );
		if ( ! in_array( $width, Printing::WIDTHS, true ) ) {
			$errors[ Printing::WIDTH ] = __( 'Choose a paper of 80 mm or 58 mm.', 'waitcast' );
		}
		$codepage = LocationsPage::text( $post[ Printing::CODEPAGE ] ?? Printing::CODEPAGES[0] );
		if ( ! in_array( $codepage, Printing::CODEPAGES, true ) ) {
			$errors[ Printing::CODEPAGE ] = __( 'Choose the accents table the printer has.', 'waitcast' );
		}
		$qr = LocationsPage::text( $post[ Printing::QR ] ?? Printing::QRS[0] );
		if ( ! in_array( $qr, Printing::QRS, true ) ) {
			$errors[ Printing::QR ] = __( 'Choose how the QR code is printed.', 'waitcast' );
		}
		// Absent, the size follows the paper's default (#719).
		$size = isset( $post[ Printing::QR_SIZE ] ) ? LocationsPage::text( $post[ Printing::QR_SIZE ] ) : null;
		if ( null !== $size && ! in_array( $size, Printing::QR_SIZES, true ) ) {
			$errors[ Printing::QR_SIZE ] = __( 'Choose the QR code\'s size.', 'waitcast' );
		}
		$columns = LocationsPage::int( $post[ Printing::COLUMNS ] ?? 0 );
		if ( ! in_array( $columns, Printing::COLUMN_COUNTS, true ) ) {
			$errors[ Printing::COLUMNS ] = __( 'Choose 48, 42 or 32 characters per line, or the paper\'s.', 'waitcast' );
		}
		// Empty is a value: the maker's usual number, so the field is optional.
		$typed  = LocationsPage::text( $post[ Printing::CODEPAGE_NUMBER ] ?? '' );
		$number = '' === $typed ? null : LocationsPage::int( $typed );
		if ( '' !== $typed && ( 1 !== preg_match( '/^\d{1,3}$/', $typed ) || $number > Printing::CODEPAGE_NUMBER_MAX ) ) {
			/* translators: %d: the highest table number. */
			$errors[ Printing::CODEPAGE_NUMBER ] = sprintf( __( 'Write a table number from 0 to %d, or leave it empty.', 'waitcast' ), Printing::CODEPAGE_NUMBER_MAX );
		}
		$profile = LocationsPage::text( $post[ Printing::PROFILE ] ?? PrinterProfiles::ids()[0] );
		if ( ! in_array( $profile, PrinterProfiles::ids(), true ) ) {
			$errors[ Printing::PROFILE ] = __( 'Choose the printer\'s brand, or Custom.', 'waitcast' );
		}
		// Another location clears the queue choice (#799): the queues the form
		// listed are the old location's, so a move ignores them.
		$location = isset( $post['location'] ) ? LocationsPage::int( $post['location'] ) : $device['location_id'];
		$moving   = $location !== $device['location_id'];
		if ( $moving && null === Locations::find( $location ) ) {
			$errors['location'] = Relocation::invalid()->get_error_message();
		}
		$queues = null;
		if ( ! $moving && isset( $post['queues_posted'] ) ) {
			$queues  = array_values( array_map( array( LocationsPage::class, 'int' ), is_array( $post[ QueueChoice::KEY ] ?? null ) ? $post[ QueueChoice::KEY ] : array() ) );
			$offered = QueueChoice::offered( $device['location_id'] );
			if ( array() !== array_diff( $queues, array_keys( $offered ) ) ) {
				$errors[ QueueChoice::KEY ] = QueueChoice::invalid()->get_error_message();
			}
		}
		$capture   = count( $purposes ) > 1 ? self::capture( $post, $errors ) : null;
		$retention = null !== $capture && isset( $post[ Retention::KEY ] ) && Purpose::records( $purpose ?? Purpose::stored( $device ) ) ? self::retention( $device, $post, $errors ) : null;
		if ( array() !== $errors ) {
			return null;
		}
		if ( null !== $capture ) {
			$saved = CaptureSettings::save( $id, $capture['fields'], $capture['notice'] );
			if ( $saved instanceof WP_Error ) {
				$errors['form'] = $saved->get_error_message();
				return null;
			}
		}
		if ( null !== $retention ) {
			$saved = Retention::save( $id, $retention );
			if ( $saved instanceof WP_Error ) {
				$errors['form'] = $saved->get_error_message();
				return null;
			}
		}
		if ( null !== $purpose && count( $purposes ) > 1 ) {
			$saved = Purpose::save( $id, $purpose );
			if ( $saved instanceof WP_Error ) {
				$errors['form'] = $saved->get_error_message();
				return null;
			}
		}
		if ( null !== $mode && count( $offered ) > 1 ) {
			$saved = Mode::save( $id, $mode );
			if ( $saved instanceof WP_Error ) {
				$errors['form'] = $saved->get_error_message();
				return null;
			}
		}
		$saved = Printing::save( $id, in_array( $post[ Printing::PRINT ] ?? null, array( 1, '1', 'on' ), true ), $connection, $width, $codepage, $qr, $columns, $number, $profile, $size );
		if ( $saved instanceof WP_Error ) {
			$errors['form'] = $saved->get_error_message();
			return null;
		}
		$turn  = in_array( $post[ Display::CAMERA_SWITCH ] ?? null, array( 1, '1', 'on' ), true );
		$saved = Display::save( $id, Display::input( $post ), $camera, $turn, $title );
		if ( $saved instanceof WP_Error ) {
			$errors['form'] = $saved->get_error_message();
			return null;
		}
		// The location last, so every save above reads the issuer where it was.
		$saved = null === $queues ? true : QueueChoice::save( $id, $queues );
		$saved = true === $saved && $moving ? Relocation::move( $id, $location ) : $saved;
		if ( $saved instanceof WP_Error ) {
			$errors['form'] = $saved->get_error_message();
			return null;
		}
		return DevicesPage::url(
			array(
				'issuer' => $id,
				'done'   => 'issuer',
			)
		);
	}

	/**
	 * Make a printer setup code for an issuer (#599) and keep it for this
	 * render. It never redirects: the code must not travel in an address.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with the reason on a refusal.
	 */
	public static function setup( array $post, array &$errors ): null {
		self::$setup = null;
		$made        = Printing::setup( LocationsPage::int( $post['device'] ?? 0 ), time() );
		if ( $made instanceof WP_Error ) {
			$errors['form'] = $made->get_error_message();
			return null;
		}
		self::$setup = $made;
		return null;
	}

	/**
	 * The setup code made in this request, or null.
	 *
	 * @return array{code: string, until: int}|null
	 */
	public static function madeCode(): ?array {
		return self::$setup;
	}

	/**
	 * The posted capture settings (#377), checked; a refusal goes into
	 * `$errors` under the field's key.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with field => reason on a refusal.
	 * @return array{fields: array<string, string>, notice: string}
	 */
	private static function capture( array $post, array &$errors ): array {
		$posted = is_array( $post[ CaptureSettings::FIELDS_KEY ] ?? null ) ? $post[ CaptureSettings::FIELDS_KEY ] : array();
		$fields = array();
		foreach ( CaptureSettings::DEFAULTS as $field => $default ) {
			$state = isset( $posted[ $field ] ) ? LocationsPage::text( $posted[ $field ] ) : $default;
			if ( ! in_array( $state, CaptureSettings::STATES, true ) ) {
				$errors[ CaptureSettings::FIELDS_KEY . '-' . $field ] = __( 'Choose whether this field is asked for.', 'waitcast' );
			}
			$fields[ $field ] = $state;
		}
		$notice = CaptureSettings::cleanNotice( is_string( $post[ CaptureSettings::NOTICE_KEY ] ?? null ) ? $post[ CaptureSettings::NOTICE_KEY ] : '' );
		if ( mb_strlen( $notice ) > CaptureSettings::NOTICE_MAX ) {
			/* translators: %d: the most characters the notice may have. */
			$errors[ CaptureSettings::NOTICE_KEY ] = sprintf( __( 'Write the notice in %d characters or fewer.', 'waitcast' ), CaptureSettings::NOTICE_MAX );
		}
		return array(
			'fields' => $fields,
			'notice' => $notice,
		);
	}

	/**
	 * The posted retention (#378), checked against its bounds and the audit;
	 * lowering it asks for the confirmation, because the next night deletes
	 * what the shorter retention no longer covers.
	 *
	 * @param array<string, mixed>  $device The issuer's row.
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Filled with field => reason on a refusal.
	 * @return int|null The days, or null on a refusal.
	 */
	private static function retention( array $device, array $post, array &$errors ): ?int {
		$days = Retention::check( LocationsPage::text( $post[ Retention::KEY ] ?? '' ) );
		if ( $days instanceof WP_Error ) {
			$errors[ Retention::KEY ] = $days->get_error_message();
			return null;
		}
		if ( $days < Retention::days( $device ) && '1' !== ( $post[ Retention::CONFIRM_KEY ] ?? '' ) ) {
			$errors[ Retention::CONFIRM_KEY ] = __( 'A shorter retention deletes the older records the next night. Tick the confirmation to save it.', 'waitcast' );
			return null;
		}
		return $days;
	}

	/**
	 * What the form shows: the stored values, or what a refused post sent.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @param array<string, mixed> $old    A refused post, or nothing.
	 * @return array{location: int, queues: list<int>, purpose: string, mode: string, camera: string, camera_switch: bool, closed_title: string, switches: array<string, bool>, access_fields: array<string, string>, access_notice: string, access_retention: string, print: bool, print_connection: string, print_width: int, print_codepage: string, print_qr: string, print_qr_size: string, print_columns: int, print_codepage_number: string, print_profile: string}
	 */
	public static function values( array $device, array $old ): array {
		if ( array() === $old ) {
			return array(
				'location'              => (int) $device['location_id'],
				'queues'                => QueueChoice::of( $device ),
				'access_fields'         => CaptureSettings::fields( $device ),
				'access_notice'         => CaptureSettings::notice( $device ),
				'access_retention'      => (string) Retention::days( $device ),
				'purpose'               => Purpose::stored( $device ),
				'mode'                  => Mode::of( $device ),
				'camera'                => Display::camera( $device ),
				'camera_switch'         => Display::cameraSwitch( $device ),
				'closed_title'          => Display::closedTitle( $device ),
				'switches'              => Display::of( $device ),
				'print'                 => Printing::of( $device )['print'],
				'print_connection'      => Printing::of( $device )['connection'],
				'print_width'           => Printing::of( $device )['width'],
				'print_codepage'        => Printing::of( $device )['codepage'],
				'print_qr'              => Printing::of( $device )['qr'],
				'print_qr_size'         => Printing::of( $device )['qr_size'],
				'print_columns'         => Printing::of( $device )['columns'],
				'print_codepage_number' => (string) ( Printing::of( $device )['codepage_number'] ?? '' ),
				'print_profile'         => Printing::of( $device )['profile'],
			);
		}
		$fields = CaptureSettings::fields( $device );
		$posted = is_array( $old[ CaptureSettings::FIELDS_KEY ] ?? null ) ? $old[ CaptureSettings::FIELDS_KEY ] : array();
		foreach ( $fields as $field => $state ) {
			$fields[ $field ] = is_string( $posted[ $field ] ?? null ) ? $posted[ $field ] : $state;
		}
		return array(
			'location'              => isset( $old['location'] ) ? LocationsPage::int( $old['location'] ) : (int) $device['location_id'],
			'queues'                => isset( $old['queues_posted'] ) ? array_values( array_map( array( LocationsPage::class, 'int' ), is_array( $old[ QueueChoice::KEY ] ?? null ) ? $old[ QueueChoice::KEY ] : array() ) ) : QueueChoice::of( $device ),
			'access_fields'         => $fields,
			'access_notice'         => is_string( $old[ CaptureSettings::NOTICE_KEY ] ?? null ) ? $old[ CaptureSettings::NOTICE_KEY ] : CaptureSettings::notice( $device ),
			'access_retention'      => is_string( $old[ Retention::KEY ] ?? null ) ? $old[ Retention::KEY ] : (string) Retention::days( $device ),
			'purpose'               => is_string( $old['purpose'] ?? null ) ? $old['purpose'] : Purpose::stored( $device ),
			'mode'                  => is_string( $old['mode'] ?? null ) ? $old['mode'] : Mode::of( $device ),
			'camera'                => is_string( $old['camera'] ?? null ) ? $old['camera'] : Display::camera( $device ),
			'camera_switch'         => '1' === ( $old[ Display::CAMERA_SWITCH ] ?? '' ),
			'closed_title'          => is_string( $old[ Display::CLOSED_TITLE ] ?? null ) ? $old[ Display::CLOSED_TITLE ] : Display::closedTitle( $device ),
			'switches'              => Display::input( $old ),
			'print'                 => '1' === ( $old[ Printing::PRINT ] ?? '' ),
			'print_connection'      => is_string( $old[ Printing::CONNECTION ] ?? null ) ? $old[ Printing::CONNECTION ] : Printing::of( $device )['connection'],
			'print_width'           => LocationsPage::int( $old[ Printing::WIDTH ] ?? Printing::of( $device )['width'] ),
			'print_codepage'        => is_string( $old[ Printing::CODEPAGE ] ?? null ) ? $old[ Printing::CODEPAGE ] : Printing::of( $device )['codepage'],
			'print_qr'              => is_string( $old[ Printing::QR ] ?? null ) ? $old[ Printing::QR ] : Printing::of( $device )['qr'],
			'print_qr_size'         => is_string( $old[ Printing::QR_SIZE ] ?? null ) ? $old[ Printing::QR_SIZE ] : Printing::of( $device )['qr_size'],
			'print_columns'         => LocationsPage::int( $old[ Printing::COLUMNS ] ?? Printing::of( $device )['columns'] ),
			'print_codepage_number' => is_string( $old[ Printing::CODEPAGE_NUMBER ] ?? null ) ? LocationsPage::text( $old[ Printing::CODEPAGE_NUMBER ] ) : (string) ( Printing::of( $device )['codepage_number'] ?? '' ),
			'print_profile'         => is_string( $old[ Printing::PROFILE ] ?? null ) ? $old[ Printing::PROFILE ] : Printing::of( $device )['profile'],
		);
	}

	/**
	 * The switches in words, one row per thing a person may see, in the order
	 * the screen shows them, with the switch that acts on each screen, or
	 * null where the thing never shows there (#566).
	 *
	 * @return list<array{label: string, note: string, issuer: string|null, follow: string|null}>
	 */
	public static function labels(): array {
		return array(
			array(
				'label'  => __( 'How many people are ahead', 'waitcast' ),
				'note'   => __( 'On the issuer, on the issued ticket.', 'waitcast' ),
				'issuer' => Display::ISSUER_AHEAD,
				'follow' => Display::FOLLOW_AHEAD,
			),
			array(
				'label'  => __( 'The estimated wait', 'waitcast' ),
				'note'   => __( 'On the issuer, on the services and the issued ticket.', 'waitcast' ),
				'issuer' => Display::ISSUER_ESTIMATE,
				'follow' => Display::FOLLOW_ESTIMATE,
			),
			array(
				'label'  => __( 'Reading a booking\'s QR code ("I have a booking"), which turns it into a ticket', 'waitcast' ),
				'note'   => '',
				'issuer' => Display::BOOKING_CARD,
				'follow' => null,
			),
		);
	}
}
