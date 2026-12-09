<?php
/**
 * What an issuer offers.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Bookings\Sources;
use WaitCast\Model\Devices;
use WP_Error;

/**
 * An issuer's mode (#305): tickets, bookings, or both.
 *
 * It belongs to the device, not to the location, because one reception may
 * have an issuer at the door for tickets and another in the hall for
 * bookings. It is kept as `mode` in the device's `settings` JSON, the column
 * a panel keeps its configuration in; a device never saved reads as
 * {@see self::TICKETS}, which is how every issuer behaved before.
 *
 * @phpstan-import-type Device from Devices
 */
final class Mode {

	/**
	 * Tickets only, and a booking's code turned into a ticket.
	 */
	public const TICKETS = 'tickets';

	/**
	 * Bookings for a later day only; no ticket.
	 */
	public const BOOKINGS = 'bookings';

	/**
	 * Both.
	 */
	public const BOTH = 'both';

	/**
	 * Every mode, in the order the screen offers them.
	 */
	public const ALL = array( self::TICKETS, self::BOOKINGS, self::BOTH );

	/**
	 * Each mode in words.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::TICKETS  => __( 'Tickets', 'waitcast' ),
			self::BOOKINGS => __( 'Bookings', 'waitcast' ),
			self::BOTH     => __( 'Tickets and bookings', 'waitcast' ),
		);
	}

	/**
	 * The modes the Devices screen offers for an issuer (#306): every mode
	 * while some source books, tickets alone otherwise. The issuer's current
	 * mode stays listed, so the screen never shows a mode it does not hold.
	 *
	 * @param string $current The issuer's mode.
	 * @return array<string, string>
	 */
	public static function offered( string $current ): array {
		$labels = self::labels();
		if ( Sources::books() ) {
			return $labels;
		}
		return array_intersect_key( $labels, array_flip( array_unique( array( self::TICKETS, $current ) ) ) );
	}

	/**
	 * A device's mode, read leniently.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function of( array $device ): string {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$mode   = is_array( $stored ) ? ( $stored['mode'] ?? null ) : null;
		return is_string( $mode ) && in_array( $mode, self::ALL, true ) ? $mode : self::TICKETS;
	}

	/**
	 * Whether a mode issues tickets.
	 *
	 * @param string $mode The mode.
	 */
	public static function tickets( string $mode ): bool {
		return self::BOOKINGS !== $mode;
	}

	/**
	 * Whether a mode books.
	 *
	 * @param string $mode The mode.
	 */
	public static function books( string $mode ): bool {
		return self::TICKETS !== $mode;
	}

	/**
	 * Save an issuer's mode, keeping whatever else its settings hold.
	 *
	 * @param int    $id   The device's id.
	 * @param string $mode The mode.
	 * @return true|WP_Error
	 */
	public static function save( int $id, string $mode ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! array_key_exists( $mode, self::offered( self::of( $device ) ) ) ) {
			return new WP_Error( 'waitcast_mode_invalid', __( 'Choose what this issuer offers.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$stored         = is_string( $device['settings'] ) ? json_decode( $device['settings'], true ) : null;
		$stored         = is_array( $stored ) ? $stored : array();
		$stored['mode'] = $mode;
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $stored ) ) );
	}

	/**
	 * The refusal a route answers when the issuer's mode does not offer it.
	 * 403, never 401, because a device drops its token on a 401.
	 */
	public static function refused(): WP_Error {
		return new WP_Error( 'waitcast_mode', __( 'This issuer does not offer this.', 'waitcast' ), array( 'status' => 403 ) );
	}
}
