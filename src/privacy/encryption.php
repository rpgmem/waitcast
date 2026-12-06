<?php
/**
 * Encryption of the ticket's name.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Privacy;

/**
 * AES-256-GCM for the one piece of personal data the plugin keeps, and a keyed
 * hash for comparing it without decrypting.
 *
 * The secret is `WAITCAST_ENCRYPTION_KEY` in `wp-config.php` when it holds 32
 * characters or more, as Free Form Certificate does with its own constant;
 * otherwise WordPress's `secure_auth` salt, so the plugin works out of the
 * box. Both keys are derived from the secret, never the secret itself.
 *
 * Rotating needs no migration, because a ticket lives 30 days: the old secret
 * moves to `WAITCAST_ENCRYPTION_KEY_PREVIOUS`, which decryption tries second,
 * and is removed once the last ticket written with it is gone. The keyed hash
 * follows the active secret only, so a name issued before the rotation is not
 * matched by the duplicate check of the day it happens.
 */
final class Encryption {

	/**
	 * The format marker every value starts with, so a later format can be told
	 * apart.
	 */
	private const PREFIX = 'v1:';

	private const CIPHER     = 'aes-256-gcm';
	private const IV_LENGTH  = 12;
	private const TAG_LENGTH = 16;
	private const MIN_SECRET = 32;

	/**
	 * A value encrypted with the active key.
	 *
	 * @param string $plain The value.
	 */
	public static function encrypt( string $plain ): string {
		$iv     = random_bytes( self::IV_LENGTH );
		$tag    = '';
		$cipher = (string) openssl_encrypt( $plain, self::CIPHER, self::key( self::secret() ), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );
		return self::PREFIX . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the ciphertext's text form, not obfuscation.
	}

	/**
	 * A value decrypted with the active key, then the previous one.
	 *
	 * @param string $value What {@see encrypt()} returned.
	 * @return string|null The value, or null when no key opens it or it was altered.
	 */
	public static function decrypt( string $value ): ?string {
		if ( ! str_starts_with( $value, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the ciphertext's text form, not obfuscation.
		if ( false === $raw || strlen( $raw ) < self::IV_LENGTH + self::TAG_LENGTH ) {
			return null;
		}
		$iv     = substr( $raw, 0, self::IV_LENGTH );
		$tag    = substr( $raw, self::IV_LENGTH, self::TAG_LENGTH );
		$cipher = substr( $raw, self::IV_LENGTH + self::TAG_LENGTH );

		foreach ( array( self::secret(), self::previousSecret() ) as $secret ) {
			if ( null === $secret ) {
				continue;
			}
			$plain = openssl_decrypt( $cipher, self::CIPHER, self::key( $secret ), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $plain ) {
				return $plain;
			}
		}
		return null;
	}

	/**
	 * A keyed hash of a value, as 64 hex characters. The context keeps hashes
	 * of different things apart.
	 *
	 * @param string $value   The value.
	 * @param string $context What the value is, such as "name".
	 */
	public static function hash( string $value, string $context ): string {
		return hash_hmac( 'sha256', $context . '|' . $value, hash_hmac( 'sha256', 'waitcast-hash', self::secret(), true ) );
	}

	/**
	 * Whether the secret is the plugin's own constant rather than the salt.
	 */
	public static function hasOwnKey(): bool {
		return null !== self::constant( 'WAITCAST_ENCRYPTION_KEY' );
	}

	/**
	 * The encryption key derived from a secret.
	 *
	 * @param string $secret The secret.
	 */
	private static function key( string $secret ): string {
		return hash_hmac( 'sha256', 'waitcast-encryption', $secret, true );
	}

	/**
	 * The active secret.
	 */
	private static function secret(): string {
		return self::constant( 'WAITCAST_ENCRYPTION_KEY' ) ?? wp_salt( 'secure_auth' );
	}

	/**
	 * The secret before a rotation, when one is set.
	 */
	private static function previousSecret(): ?string {
		return self::constant( 'WAITCAST_ENCRYPTION_KEY_PREVIOUS' );
	}

	/**
	 * A constant's value when it is defined and long enough to be a key.
	 *
	 * @param string $name Constant name.
	 */
	private static function constant( string $name ): ?string {
		if ( ! defined( $name ) ) {
			return null;
		}
		$value = (string) constant( $name );
		return strlen( $value ) >= self::MIN_SECRET ? $value : null;
	}
}
