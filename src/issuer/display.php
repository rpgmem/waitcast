<?php
/**
 * What an issuer, and the follow page of its tickets, show of the wait.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Model\Devices;
use WP_Error;

/**
 * Five switches per issuer (#332): the people ahead and the estimated wait,
 * each on the issuer and on the follow page its tickets' QR opens, and the
 * reading of a booking's QR code, which a registered booking source
 * otherwise always offers.
 *
 * They belong to the device, as its mode does, because one reception may
 * want the wait shown at one totem and not at another. They are kept in the
 * device's `settings` JSON beside `mode`, and a switch never saved reads as
 * on, which is how every issuer behaved before. A switch that is off means
 * the server leaves the figure out of its answer, never that a screen hides
 * what it was sent. A ticket records its issuer in `device_id`, so its follow
 * page obeys that issuer; a ticket from the console, or from an issuer since
 * deleted, reads {@see self::defaults()}.
 *
 * @phpstan-import-type Device from Devices
 * @phpstan-type Switches array{issuer_ahead: bool, issuer_estimate: bool, follow_ahead: bool, follow_estimate: bool, booking_card: bool}
 */
final class Display {

	/**
	 * The issuer's "N people ahead" on the issued ticket.
	 */
	public const ISSUER_AHEAD = 'issuer_ahead';

	/**
	 * The issuer's estimated wait, on the service list and the issued ticket.
	 */
	public const ISSUER_ESTIMATE = 'issuer_estimate';

	/**
	 * The follow page's people ahead.
	 */
	public const FOLLOW_AHEAD = 'follow_ahead';

	/**
	 * The follow page's estimated wait.
	 */
	public const FOLLOW_ESTIMATE = 'follow_estimate';

	/**
	 * The issuer's reading of a booking's QR code ("I have a booking"), which
	 * turns it into a ticket (#60). Off, the issuer also refuses a booking's code, so a
	 * handheld reader cannot reach what the screen no longer offers.
	 */
	public const BOOKING_CARD = 'booking_card';

	/**
	 * Every switch, in the order the screen shows them.
	 */
	public const KEYS = array( self::ISSUER_AHEAD, self::ISSUER_ESTIMATE, self::BOOKING_CARD, self::FOLLOW_AHEAD, self::FOLLOW_ESTIMATE );

	/**
	 * Which camera reads a booking's QR code: `environment` (the back one,
	 * the default) or `user` (the front one, for a totem facing the public).
	 * The values are the browser's `facingMode`, passed to `SitePwa.scan()`.
	 */
	public const CAMERA = 'camera';

	/**
	 * The cameras an issuer may use, the default first.
	 */
	public const CAMERAS = array( 'environment', 'user' );

	/**
	 * Whether the camera dialog shows a button that turns to the device's
	 * other camera for that reading. Off unless saved on: the issuer opens
	 * the camera chosen above, and the button is only a way out for the
	 * person in front of it.
	 */
	public const CAMERA_SWITCH = 'camera_switch';

	/**
	 * The heading of the issuer's closed screen (#342), plain text. Not
	 * saved, or saved empty, the issuer shows its translated default.
	 */
	public const CLOSED_TITLE = 'closed_title';

	/**
	 * The longest closed screen title, in characters.
	 */
	public const CLOSED_TITLE_MAX = 80;

	/**
	 * Every switch on.
	 *
	 * @return Switches
	 */
	public static function defaults(): array {
		return array_fill_keys( self::KEYS, true );
	}

	/**
	 * A device's switches, read leniently: a missing or unreadable one is on.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return Switches
	 */
	public static function of( array $device ): array {
		$stored   = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$stored   = is_array( $stored ) ? $stored : array();
		$switches = self::defaults();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $stored ) && is_bool( $stored[ $key ] ) ) {
				$switches[ $key ] = $stored[ $key ];
			}
		}
		return $switches;
	}

	/**
	 * The camera an issuer reads a booking's code with.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return string One of {@see self::CAMERAS}.
	 */
	public static function camera( array $device ): string {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$camera = is_array( $stored ) ? ( $stored[ self::CAMERA ] ?? null ) : null;
		return in_array( $camera, self::CAMERAS, true ) ? $camera : self::CAMERAS[0];
	}

	/**
	 * Whether an issuer's camera dialog offers the switch: off unless saved
	 * on.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function cameraSwitch( array $device ): bool {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		return is_array( $stored ) && true === ( $stored[ self::CAMERA_SWITCH ] ?? null );
	}

	/**
	 * The heading an issuer's closed screen shows, or '' for the default.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function closedTitle( array $device ): string {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$title  = is_array( $stored ) ? ( $stored[ self::CLOSED_TITLE ] ?? null ) : null;
		return is_string( $title ) ? $title : '';
	}

	/**
	 * The switches a ticket obeys: its issuer's, or every one on when no
	 * issuer issued it or the issuer is gone.
	 *
	 * @param int|null $device The ticket's `device_id`.
	 * @return Switches
	 */
	public static function forTicket( ?int $device ): array {
		$row = null === $device ? null : Devices::find( $device );
		return null === $row ? self::defaults() : self::of( $row );
	}

	/**
	 * A wait with what the switches leave out set to null.
	 *
	 * @param array{ahead: int|null, minutes: int|null} $wait     The wait.
	 * @param bool                                      $ahead    Whether the people ahead are shown.
	 * @param bool                                      $estimate Whether the estimate is shown.
	 * @return array{ahead: int|null, minutes: int|null}
	 */
	public static function filter( array $wait, bool $ahead, bool $estimate ): array {
		return array(
			'ahead'   => $ahead ? $wait['ahead'] : null,
			'minutes' => $estimate ? $wait['minutes'] : null,
		);
	}

	/**
	 * The switches a form posted: a checkbox not posted is off.
	 *
	 * @param array<string, mixed> $post The post.
	 * @return Switches
	 */
	public static function input( array $post ): array {
		$switches = array();
		foreach ( self::KEYS as $key ) {
			$switches[ $key ] = in_array( $post[ $key ] ?? null, array( true, 1, '1', 'on' ), true );
		}
		/**
		 * Every key of KEYS, each a bool.
		 *
		 * @var Switches $switches
		 */
		return $switches;
	}

	/**
	 * Save an issuer's switches, keeping whatever else its settings hold.
	 *
	 * @param int                 $id       The device's id.
	 * @param array<string, bool> $switches The switches; one left out keeps its value.
	 * @param string|null         $camera   One of {@see self::CAMERAS}, or null to keep it.
	 * @param bool|null           $turn     Whether the camera dialog offers the switch, or null to keep it.
	 * @param string|null         $title    The closed screen's title, '' for the default, or null to keep it.
	 * @return true|WP_Error
	 */
	public static function save( int $id, array $switches, ?string $camera = null, ?bool $turn = null, ?string $title = null ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( null !== $camera && ! in_array( $camera, self::CAMERAS, true ) ) {
			return new WP_Error( 'waitcast_camera_invalid', __( 'Choose the back or the front camera.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( null !== $title && mb_strlen( $title ) > self::CLOSED_TITLE_MAX ) {
			/* translators: %d: the most characters the title may have. */
			return new WP_Error( 'waitcast_closed_title_long', sprintf( __( 'Write the title in %d characters or fewer.', 'waitcast' ), self::CLOSED_TITLE_MAX ), array( 'status' => 400 ) );
		}
		$stored = is_string( $device['settings'] ) ? json_decode( $device['settings'], true ) : null;
		$stored = is_array( $stored ) ? $stored : array();
		if ( null !== $title ) {
			$title = trim( sanitize_text_field( $title ) );
			if ( '' === $title ) {
				unset( $stored[ self::CLOSED_TITLE ] );
			} else {
				$stored[ self::CLOSED_TITLE ] = $title;
			}
		}
		if ( null !== $camera ) {
			$stored[ self::CAMERA ] = $camera;
		}
		if ( null !== $turn ) {
			$stored[ self::CAMERA_SWITCH ] = $turn;
		}
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $switches ) ) {
				$stored[ $key ] = (bool) $switches[ $key ];
			}
		}
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $stored ) ) );
	}
}
