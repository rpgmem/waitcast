<?php
/**
 * Where a visitor's photo is kept.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Content\PrivateMedia;
use WaitCast\Privacy\Encryption;

/**
 * A visitor's photo (#377), encrypted with the name's key and written under
 * a random name to `uploads/waitcast-access`, behind the same deny rule as
 * the panels-only files. The file holds ciphertext only, so even a server
 * that ignores the rule serves nothing readable; it is never a Media Library
 * attachment and has no address.
 */
final class PhotoStore {

	/**
	 * The folder under uploads.
	 */
	public const FOLDER = 'waitcast-access';

	/**
	 * The largest photo accepted, in bytes, before encryption. A tablet's
	 * camera frame at the size the issuer takes it is far below.
	 */
	public const MAX_BYTES = 1048576;

	/**
	 * The largest side accepted, in pixels.
	 */
	public const MAX_SIDE = 2048;

	/**
	 * The folder's path.
	 */
	public static function path(): string {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * Whether bytes are a JPEG photo the store accepts.
	 *
	 * @param string $bytes The decoded photo.
	 */
	public static function acceptable( string $bytes ): bool {
		if ( '' === $bytes || strlen( $bytes ) > self::MAX_BYTES || ! str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return false;
		}
		$size = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a malformed upload is answered as refused, not as a warning.
		return is_array( $size ) && IMAGETYPE_JPEG === $size[2] && $size[0] > 0 && $size[1] > 0 && $size[0] <= self::MAX_SIDE && $size[1] <= self::MAX_SIDE;
	}

	/**
	 * Encrypt and write a photo.
	 *
	 * @param string $bytes The photo, already checked by {@see acceptable()}.
	 * @return string|null The file's name, or null when it could not be written.
	 */
	public static function write( string $bytes ): ?string {
		$folder = self::path();
		PrivateMedia::protect( $folder );
		if ( ! is_dir( $folder ) ) {
			return null;
		}
		$name = bin2hex( random_bytes( 20 ) ) . '.bin';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the plugin's own protected folder, holding ciphertext only.
		$written = file_put_contents( $folder . '/' . $name, Encryption::encrypt( $bytes ) );
		return false === $written ? null : $name;
	}

	/**
	 * A photo, decrypted.
	 *
	 * @param string $name The file's name.
	 * @return string|null The photo, or null when it is gone or no key opens it.
	 */
	public static function read( string $name ): ?string {
		$file = self::file( $name );
		if ( null === $file ) {
			return null;
		}
		$stored = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the plugin's own folder.
		return false === $stored ? null : Encryption::decrypt( $stored );
	}

	/**
	 * Delete a photo.
	 *
	 * @param string $name The file's name.
	 */
	public static function delete( string $name ): void {
		$file = self::file( $name );
		if ( null !== $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * A stored file's path, only for a name this store could have made.
	 *
	 * @param string $name The file's name.
	 */
	public static function file( string $name ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{40}\.bin$/', $name ) ) {
			return null;
		}
		$file = self::path() . '/' . $name;
		return is_file( $file ) ? $file : null;
	}
}
