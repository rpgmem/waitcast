<?php
/**
 * Pairing and revoking devices.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WaitCast\Model\DevicePairings;
use WaitCast\Model\Devices;
use WaitCast\Privacy\Encryption;
use WP_Error;

/**
 * A manager creates a pairing; the device claims it with the code and leaves
 * with a token.
 *
 * The code is typed on a kiosk or read from a QR, so it is short (8
 * characters from an alphabet without look-alikes), lives 10 minutes and is
 * spent once. Only a keyed hash of it is stored, so a copy of the table names
 * no code. Guessing is bounded by the lockout: an address that sends
 * `MAX_FAILURES` wrong codes waits out the rest of the hour, which leaves
 * about 10^11 codes against 10 tries.
 *
 * The token is 256 random bits, returned once, and stored as a plain SHA-256:
 * nothing can enumerate a space that size, so a key would add nothing.
 *
 * @phpstan-import-type Device from Devices
 */
final class Pairing {

	/**
	 * Seconds a pairing code is valid.
	 */
	public const CODE_TTL = 600;

	/**
	 * Characters of a pairing code.
	 */
	public const CODE_LENGTH = 8;

	/**
	 * Wrong codes an address may send in `LOCKOUT_WINDOW` seconds.
	 */
	public const MAX_FAILURES = 10;

	/**
	 * Seconds a lockout window lasts, from the first wrong code.
	 */
	public const LOCKOUT_WINDOW = 3600;

	/**
	 * The code's alphabet: no 0/O, 1/I/L, so a code read aloud or typed from
	 * a screen is not mistaken.
	 */
	public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/**
	 * The prefix of a lockout transient; uninstall.php deletes them by it.
	 */
	public const LOCKOUT_PREFIX = 'waitcast_pair_';

	/**
	 * Create a pairing.
	 *
	 * @param string $kind     {@see Devices::KINDS}.
	 * @param int    $location Location id.
	 * @param string $label    What the manager calls the device.
	 * @param int    $user     Who creates it.
	 * @param int    $now      Unix UTC timestamp.
	 * @param int    $device   The device the code pairs again (#113), 0 for a new one.
	 * @return array{id: int, code: string, expires_at: int}|WP_Error The code, which is not stored and cannot be read again.
	 */
	public static function create( string $kind, int $location, string $label, int $user, int $now, int $device = 0 ): array|WP_Error {
		DevicePairings::prune( $now );
		$code = self::code();
		$id   = DevicePairings::insert(
			array(
				'location_id' => $location,
				'kind'        => $kind,
				'label'       => $label,
				'code_hash'   => self::codeHash( $code ),
				'created_by'  => $user > 0 ? $user : null,
				'created_at'  => $now,
				'expires_at'  => $now + self::CODE_TTL,
				'device_id'   => $device > 0 ? $device : null,
			)
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		return array(
			'id'         => $id,
			'code'       => $code,
			'expires_at' => $now + self::CODE_TTL,
		);
	}

	/**
	 * A code that pairs an existing device again (#113): the browser that
	 * claims it takes the device's place, with its id, name, location and
	 * panel settings, and the token the device held stops working. A revoked
	 * device comes back too, which is how one revoked for being idle returns
	 * without being configured again.
	 *
	 * @param int $device Device id.
	 * @param int $user   Who creates the code.
	 * @param int $now    Unix UTC timestamp.
	 * @return array{id: int, code: string, expires_at: int}|WP_Error
	 */
	public static function repair( int $device, int $user, int $now ): array|WP_Error {
		$row = Devices::find( $device );
		if ( null === $row ) {
			return new WP_Error( 'waitcast_not_found', __( 'This device no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		return self::create( $row['kind'], $row['location_id'], $row['label'], $user, $now, $row['id'] );
	}

	/**
	 * Claim a pairing with its code.
	 *
	 * Every way a code can fail (unknown, expired, already spent, or spent by
	 * a device a moment earlier) answers the same error, so the answer does
	 * not tell a guesser which codes exist.
	 *
	 * @param string $code    The code as typed or read; case, spaces and dashes are ignored.
	 * @param string $address The caller's address, for the lockout only.
	 * @param int    $now     Unix UTC timestamp.
	 * @return array{device: Device, token: string}|WP_Error The device and its token, which is not stored and cannot be read again.
	 */
	public static function claim( string $code, string $address, int $now ): array|WP_Error {
		if ( self::locked( $address, $now ) ) {
			return new WP_Error( 'waitcast_pair_locked', __( 'Too many wrong codes from this network. Try again later.', 'waitcast' ), array( 'status' => 429 ) );
		}

		$code    = self::normalize( $code );
		$pairing = strlen( $code ) === self::CODE_LENGTH ? ( DevicePairings::where( array( 'code_hash' => self::codeHash( $code ) ) )[0] ?? null ) : null;
		if ( null === $pairing || null !== $pairing['used_at'] || $pairing['expires_at'] <= $now || ! DevicePairings::spend( (int) $pairing['id'], $now ) ) {
			self::fail( $address, $now );
			return new WP_Error( 'waitcast_pair_invalid', __( 'The pairing code is not valid or has expired.', 'waitcast' ), array( 'status' => 400 ) );
		}

		$token = bin2hex( random_bytes( 32 ) );
		if ( null !== $pairing['device_id'] ) {
			return self::replace( (int) $pairing['device_id'], $pairing['created_by'], $token, $now );
		}
		$id = Devices::insert(
			array(
				'location_id' => $pairing['location_id'],
				'kind'        => $pairing['kind'],
				'label'       => $pairing['label'],
				'token_hash'  => hash( 'sha256', $token ),
				'rotated_at'  => $now,
				'paired_by'   => $pairing['created_by'],
				'paired_at'   => $now,
			)
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		DevicePairings::update( (int) $pairing['id'], array( 'device_id' => $id ) );

		/**
		 * The row just inserted.
		 *
		 * @var Device $device
		 */
		$device = Devices::find( $id );
		return array(
			'device' => $device,
			'token'  => $token,
		);
	}

	/**
	 * Give an existing device a new token, dropping the ones it had and any
	 * revocation. A device deleted since the code was made answers the
	 * same error as a bad code.
	 *
	 * @param int      $id    Device id.
	 * @param int|null $user  Who made the code.
	 * @param string   $token The new token.
	 * @param int      $now   Unix UTC timestamp.
	 * @return array{device: Device, token: string}|WP_Error
	 */
	private static function replace( int $id, ?int $user, string $token, int $now ): array|WP_Error {
		$done = null === Devices::find( $id ) ? false : Devices::update(
			$id,
			array(
				'token_hash'          => hash( 'sha256', $token ),
				'next_token_hash'     => null,
				'previous_token_hash' => null,
				'rotated_at'          => $now,
				'paired_by'           => $user,
				'paired_at'           => $now,
				'revoked_at'          => null,
				'revoked_by'          => null,
			)
		);
		if ( true !== $done ) {
			return new WP_Error( 'waitcast_pair_invalid', __( 'The pairing code is not valid or has expired.', 'waitcast' ), array( 'status' => 400 ) );
		}
		/**
		 * The row just updated.
		 *
		 * @var Device $device
		 */
		$device = Devices::find( $id );
		return array(
			'device' => $device,
			'token'  => $token,
		);
	}

	/**
	 * Revoke a device. Its next request is refused, which is how it learns.
	 * Revoking twice keeps the first revocation.
	 *
	 * @param int $id   Device id.
	 * @param int $user Who revokes it.
	 * @param int $now  Unix UTC timestamp.
	 * @return true|WP_Error
	 */
	public static function revoke( int $id, int $user, int $now ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		if ( null !== $device['revoked_at'] ) {
			return true;
		}
		return Devices::update(
			$id,
			array(
				'revoked_at' => $now,
				'revoked_by' => $user > 0 ? $user : null,
			)
		);
	}

	/**
	 * A random code from the alphabet.
	 */
	private static function code(): string {
		$code = '';
		for ( $i = 0; $i < self::CODE_LENGTH; $i++ ) {
			$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
		}
		return $code;
	}

	/**
	 * A code as typed, in the form it was issued: uppercase, letters and
	 * digits only.
	 *
	 * @param string $code The code as typed.
	 */
	private static function normalize( string $code ): string {
		return (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( $code ) );
	}

	/**
	 * The keyed hash a code is stored as.
	 *
	 * @param string $code A normalized code.
	 */
	private static function codeHash( string $code ): string {
		return Encryption::hash( $code, 'pairing' );
	}

	/**
	 * The transient that counts an address's wrong codes. The address is
	 * hashed with the site's key, so the options table names no address.
	 *
	 * @param string $address The caller's address.
	 */
	private static function lockoutKey( string $address ): string {
		return self::LOCKOUT_PREFIX . substr( Encryption::hash( $address, 'address' ), 0, 32 );
	}

	/**
	 * Whether an address has used up its wrong codes for the window.
	 *
	 * @param string $address The caller's address.
	 * @param int    $now     Unix UTC timestamp.
	 */
	private static function locked( string $address, int $now ): bool {
		$state = get_transient( self::lockoutKey( $address ) );
		return is_array( $state ) && (int) ( $state['since'] ?? 0 ) + self::LOCKOUT_WINDOW > $now && (int) ( $state['count'] ?? 0 ) >= self::MAX_FAILURES;
	}

	/**
	 * Count a wrong code against an address. The window opens at the first
	 * wrong code and does not move with the next ones.
	 *
	 * @param string $address The caller's address.
	 * @param int    $now     Unix UTC timestamp.
	 */
	private static function fail( string $address, int $now ): void {
		$key   = self::lockoutKey( $address );
		$state = get_transient( $key );
		if ( ! is_array( $state ) || (int) ( $state['since'] ?? 0 ) + self::LOCKOUT_WINDOW <= $now ) {
			$state = array(
				'since' => $now,
				'count' => 0,
			);
		}
		++$state['count'];
		set_transient( $key, $state, max( 1, (int) $state['since'] + self::LOCKOUT_WINDOW - $now ) );
	}
}
