<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Privacy\Encryption;
use WP_UnitTestCase;

/**
 * The name is kept encrypted and authenticated, and a rotation keeps the
 * previous key readable.
 *
 * @covers \WaitCast\Privacy\Encryption
 */
final class EncryptionTest extends WP_UnitTestCase {

	public function test_a_value_round_trips_and_never_appears_in_clear(): void {
		$value = Encryption::encrypt( 'Maria Silva Oliveira' );

		self::assertStringStartsWith( 'v1:', $value );
		self::assertStringNotContainsString( 'Maria', $value );
		self::assertNotSame( $value, Encryption::encrypt( 'Maria Silva Oliveira' ), 'A fresh IV each time.' );
		self::assertSame( 'Maria Silva Oliveira', Encryption::decrypt( $value ) );
	}

	public function test_an_altered_or_foreign_value_reads_as_nothing(): void {
		$value = Encryption::encrypt( 'Maria' );
		$raw   = base64_decode( substr( $value, 3 ), true );
		self::assertIsString( $raw );
		$raw[ strlen( $raw ) - 1 ] = chr( ord( $raw[ strlen( $raw ) - 1 ] ) ^ 1 );

		self::assertNull( Encryption::decrypt( 'v1:' . base64_encode( $raw ) ), 'The tag refuses a changed byte.' );
		self::assertNull( Encryption::decrypt( 'Maria' ) );
		self::assertNull( Encryption::decrypt( 'v1:not base64!' ) );
		self::assertNull( Encryption::decrypt( 'v1:' . base64_encode( 'short' ) ) );
	}

	public function test_the_hash_is_keyed_and_kept_apart_by_context(): void {
		$hash = Encryption::hash( 'maria', 'name' );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
		self::assertSame( $hash, Encryption::hash( 'maria', 'name' ) );
		self::assertNotSame( $hash, Encryption::hash( 'maria', 'other' ) );
		self::assertNotSame( hash( 'sha256', 'maria' ), $hash );
	}

	/**
	 * One test, because a constant cannot be undefined: it walks the rotation
	 * from the salt to the plugin's own key, then to a second key, in the
	 * order an administrator does.
	 */
	public function test_the_own_key_replaces_the_salt_and_older_secrets_still_read(): void {
		self::assertSame( array( 'own' => false, 'previous' => false, 'ignored' => array() ), Encryption::keyStatus() );
		$salted = Encryption::encrypt( 'Maria' );
		$hash   = Encryption::hash( 'maria', 'name' );

		define( 'WAITCAST_ENCRYPTION_KEY', 'fake-waitcast-encryption-key-0123456789' );
		self::assertTrue( Encryption::hasOwnKey() );
		self::assertSame( array( 'own' => true, 'previous' => false, 'ignored' => array() ), Encryption::keyStatus() );
		self::assertSame( 'Maria', Encryption::decrypt( $salted ), 'A name kept under the salt still opens: adopting an own key loses nothing.' );
		self::assertNotSame( $hash, Encryption::hash( 'maria', 'name' ) );
		self::assertSame( 'Ana', Encryption::decrypt( Encryption::encrypt( 'Ana' ) ) );

		$older = self::encryptedUnder( 'Rita', 'fake-waitcast-previous-key-0123456789' );
		self::assertNull( Encryption::decrypt( $older ), 'A secret nobody names opens nothing.' );
		define( 'WAITCAST_ENCRYPTION_KEY_PREVIOUS', 'fake-waitcast-previous-key-0123456789' );
		self::assertSame( array( 'own' => true, 'previous' => true, 'ignored' => array() ), Encryption::keyStatus() );
		self::assertSame( 'Rita', Encryption::decrypt( $older ) );
		self::assertSame( 'Maria', Encryption::decrypt( $salted ) );
	}

	/**
	 * A value in the plugin's format under a given secret, as an earlier key
	 * wrote it.
	 *
	 * @param string $plain  The value.
	 * @param string $secret The secret.
	 */
	private static function encryptedUnder( string $plain, string $secret ): string {
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = (string) openssl_encrypt( $plain, 'aes-256-gcm', hash_hmac( 'sha256', 'waitcast-encryption', $secret, true ), OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		return 'v1:' . base64_encode( $iv . $tag . $cipher );
	}
}
