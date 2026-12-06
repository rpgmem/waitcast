<?php
/**
 * Recognising a paired device by its token.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WaitCast\Model\Devices;
use WP_Error;

/**
 * Finds the device a token belongs to, and rotates the token as it goes.
 *
 * Once a token is `ROTATE_AFTER` seconds old, each answer offers the next one,
 * an HMAC of the current token keyed with the site's `auth` salt. Being
 * derived, it is the same for every request that overlaps, and offering it
 * again after a lost answer changes nothing. The device's first request with
 * the next token promotes it; the replaced token still works for `GRACE`
 * seconds, for the requests that were already on their way, and is refused
 * afterwards.
 *
 * A token used after its grace is only refused, never taken as a reason to
 * revoke: without a signature on the request, whoever holds an old token
 * could otherwise end the device that replaced it.
 *
 * @phpstan-import-type Device from Devices
 */
final class DeviceAuth {

	/**
	 * The request header that carries the token.
	 */
	public const HEADER = 'X-WaitCast-Device';

	/**
	 * The response header that offers the next token.
	 */
	public const NEXT_HEADER = 'X-WaitCast-Device-Next';

	/**
	 * Seconds a token lives before its replacement is offered.
	 */
	public const ROTATE_AFTER = DAY_IN_SECONDS;

	/**
	 * Seconds the replaced token is still accepted after the promotion.
	 */
	public const GRACE = 120;

	/**
	 * The device a token belongs to.
	 *
	 * @param string $token The token the request carries.
	 * @param int    $now   Unix UTC timestamp.
	 * @return array{device: Device, next: string|null}|WP_Error The device, and the token to switch to when one is offered.
	 */
	public static function authenticate( string $token, int $now ): array|WP_Error {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return self::unknown();
		}
		$hash = hash( 'sha256', $token );

		$device = self::by( 'token_hash', $hash );
		if ( null !== $device ) {
			if ( null !== $device['revoked_at'] ) {
				return self::revoked();
			}
			$next = null;
			if ( $now - $device['rotated_at'] >= self::ROTATE_AFTER ) {
				$next = self::next( $token );
				Devices::offer( $device['id'], hash( 'sha256', $next ) );
			}
			return array(
				'device' => $device,
				'next'   => $next,
			);
		}

		$device = self::by( 'next_token_hash', $hash );
		if ( null !== $device ) {
			if ( null !== $device['revoked_at'] ) {
				return self::revoked();
			}
			// Losing the race means another request promoted it a moment ago;
			// either way the token is now the current one.
			Devices::promote( $device['id'], $hash, $now );
			$device = self::by( 'token_hash', $hash );
			return null === $device ? self::unknown() : array(
				'device' => $device,
				'next'   => null,
			);
		}

		$device = self::by( 'previous_token_hash', $hash );
		if ( null !== $device && $now - $device['rotated_at'] <= self::GRACE ) {
			return null !== $device['revoked_at'] ? self::revoked() : array(
				'device' => $device,
				'next'   => null,
			);
		}

		return self::unknown();
	}

	/**
	 * The token that follows a token.
	 *
	 * @param string $token The current token.
	 */
	public static function next( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	}

	/**
	 * The device whose column holds a hash.
	 *
	 * @param string $column `token_hash`, `next_token_hash` or `previous_token_hash`.
	 * @param string $hash   The hash.
	 * @return Device|null
	 */
	private static function by( string $column, string $hash ): ?array {
		/**
		 * At most one row: token hashes are 256 bits.
		 *
		 * @var list<Device> $rows
		 */
		$rows = Devices::where( array( $column => $hash ) );
		return $rows[0] ?? null;
	}

	/**
	 * The answer to a token no device holds.
	 */
	private static function unknown(): WP_Error {
		return new WP_Error( 'waitcast_device_unknown', __( 'This device is not paired.', 'waitcast' ), array( 'status' => 401 ) );
	}

	/**
	 * The answer to a revoked device's token.
	 */
	private static function revoked(): WP_Error {
		return new WP_Error( 'waitcast_device_revoked', __( 'This device was removed by a manager. Pair it again to use it.', 'waitcast' ), array( 'status' => 401 ) );
	}
}
