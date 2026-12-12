<?php
/**
 * What an issuer is for.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Access\Identity;
use WaitCast\Model\Devices;
use WP_Error;

/**
 * An issuer's purpose (#376): the queue, access control, or both.
 *
 * It sits above {@see Mode}, which says where a queue's tickets come from
 * (tickets, bookings or both) and only matters while the purpose includes
 * the queue. Access issues no ticket, adds nothing to a queue and leaves the
 * panels alone. It is kept as `purpose` in the device's `settings` JSON; a
 * device never saved reads as {@see self::QUEUE}, which is how every issuer
 * behaved before.
 *
 * Access control needs Free Form Certificate ({@see Identity}). While its
 * contract does not answer, the access purposes are not offered, and one
 * already stored reads as {@see self::QUEUE}, so the issuer keeps giving
 * tickets instead of standing still.
 */
final class Purpose {

	/**
	 * Queue tickets only.
	 */
	public const QUEUE = 'queue';

	/**
	 * Access records only; no ticket.
	 */
	public const ACCESS = 'access';

	/**
	 * A ticket and an access record.
	 */
	public const BOTH = 'queue_access';

	/**
	 * Every purpose, in the order the screen offers them.
	 */
	public const ALL = array( self::QUEUE, self::ACCESS, self::BOTH );

	/**
	 * Each purpose in words.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::QUEUE  => __( 'Queue', 'waitcast' ),
			self::ACCESS => __( 'Access', 'waitcast' ),
			self::BOTH   => __( 'Queue and access', 'waitcast' ),
		);
	}

	/**
	 * The purposes the Devices screen offers: every one while access control
	 * is available, the queue alone otherwise.
	 *
	 * @return array<string, string>
	 */
	public static function offered(): array {
		$labels = self::labels();
		return Identity::available() ? $labels : array( self::QUEUE => $labels[ self::QUEUE ] );
	}

	/**
	 * Why access is not offered, or '' when it is.
	 */
	public static function unavailable(): string {
		return Identity::available()
			? ''
			: __( 'Access control needs Free Form Certificate, active and in a version that offers access records. Until then this issuer gives queue tickets only.', 'waitcast' );
	}

	/**
	 * The purpose a device stored, read leniently and without the runtime
	 * fallback: what the screen shows.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function stored( array $device ): string {
		$settings = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$purpose  = is_array( $settings ) ? ( $settings['purpose'] ?? null ) : null;
		return is_string( $purpose ) && in_array( $purpose, self::ALL, true ) ? $purpose : self::QUEUE;
	}

	/**
	 * The purpose a device works by: the stored one, or the queue while
	 * access control is not available.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function of( array $device ): string {
		$purpose = self::stored( $device );
		return self::QUEUE === $purpose || Identity::available() ? $purpose : self::QUEUE;
	}

	/**
	 * Whether a purpose includes the queue.
	 *
	 * @param string $purpose The purpose.
	 */
	public static function queues( string $purpose ): bool {
		return self::ACCESS !== $purpose;
	}

	/**
	 * Whether a purpose records access.
	 *
	 * @param string $purpose The purpose.
	 */
	public static function records( string $purpose ): bool {
		return self::QUEUE !== $purpose;
	}

	/**
	 * Save an issuer's purpose, keeping whatever else its settings hold.
	 *
	 * @param int    $id      The device's id.
	 * @param string $purpose The purpose.
	 * @return true|WP_Error
	 */
	public static function save( int $id, string $purpose ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! array_key_exists( $purpose, self::offered() ) ) {
			return new WP_Error( 'waitcast_purpose_invalid', __( 'Choose what this issuer is for.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$settings            = is_string( $device['settings'] ) ? json_decode( $device['settings'], true ) : null;
		$settings            = is_array( $settings ) ? $settings : array();
		$settings['purpose'] = $purpose;
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $settings ) ) );
	}

	/**
	 * The refusal a queue route answers on an access-only issuer. 403, never
	 * 401, because a device drops its token on a 401.
	 */
	public static function refused(): WP_Error {
		return new WP_Error( 'waitcast_purpose', __( 'This issuer does not give queue tickets.', 'waitcast' ), array( 'status' => 403 ) );
	}

	/**
	 * The refusal a queue route answers for this device, or null when its
	 * purpose includes the queue.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function refusesQueue( array $device ): ?WP_Error {
		return self::queues( self::of( $device ) ) ? null : self::refused();
	}
}
