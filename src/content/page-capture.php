<?php
/**
 * A picture of a page, captured in the manager's browser.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Settings;
use WP_Error;

/**
 * Keeps a picture the manager's browser captured of a page (#154) in the
 * Media Library, so a page's card can show it.
 *
 * The capture runs in the browser (`getDisplayMedia`), never on the server,
 * which would need a headless browser or a screenshot service. What arrives
 * is checked as an image of its own: one of {@see self::TYPES}, at most
 * {@see PagePreview::IMAGE_BYTES}, whose bytes say the type the request
 * claims. Only then is it written, through `media_handle_sideload()`, and
 * held to the same rule as any image a panel plays ({@see Media::check()}).
 *
 * A capture is marked ({@see self::META}) so it can be let go: once nothing
 * shows it any more, because a newer picture replaced it or its item was
 * removed, {@see self::release()} deletes it, and the Media Library does not
 * fill with pictures of the same page. An image the manager chose from the
 * library carries no mark and is never deleted.
 */
final class PageCapture {

	/**
	 * The types a capture may arrive as, with the extension it keeps.
	 */
	public const TYPES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);

	/**
	 * The post meta that marks an attachment as a capture WaitCast made.
	 */
	public const META = '_waitcast_capture';

	/**
	 * Add a captured picture to the Media Library.
	 *
	 * @param string $body The image's bytes.
	 * @param string $type The type the request says it is.
	 * @param string $page The captured page's address, which names it.
	 * @return int|WP_Error The attachment's id, or why it was refused.
	 */
	public static function save( string $body, string $type, string $page ): int|WP_Error {
		$type = strtolower( trim( explode( ';', $type )[0] ) );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return self::refuse( __( 'A capture must be a JPG, PNG or WebP image.', 'waitcast' ) );
		}
		if ( '' === $body || strlen( $body ) > PagePreview::IMAGE_BYTES ) {
			/* translators: %s: the largest size allowed, such as "5 MB". */
			return self::refuse( sprintf( __( 'A capture must be an image of at most %s.', 'waitcast' ), size_format( PagePreview::IMAGE_BYTES ) ) );
		}
		$size = @getimagesizefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken image warns; the false answer is the check.
		if ( false === $size || $size['mime'] !== $type || $size[0] < 1 || $size[1] < 1 ) {
			return self::refuse( __( 'The capture is not a whole image of the type it claims.', 'waitcast' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$host = (string) wp_parse_url( $page, PHP_URL_HOST );
		$name = sanitize_file_name( 'waitcast-capture-' . ( '' === $host ? 'page' : $host ) . '-' . wp_date( 'Ymd-His' ) . '.' . self::TYPES[ $type ] );
		$tmp  = wp_tempnam( $name );
		if ( '' === $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file media_handle_sideload() moves into uploads.
			return self::refuse( __( 'The capture could not be saved.', 'waitcast' ), 500 );
		}
		$title = '' === $host
			? __( 'Page capture', 'waitcast' )
			/* translators: %s: the captured page's site, such as "example.com". */
			: sprintf( __( 'Capture of %s', 'waitcast' ), $host );
		$id = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $tmp,
			),
			0,
			$title
		);
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		if ( is_wp_error( $id ) ) {
			return self::refuse( $id->get_error_message(), 500 );
		}
		$check = Media::check( $id, ContentItems::KIND_IMAGE );
		if ( $check instanceof WP_Error ) {
			wp_delete_attachment( $id, true );
			return self::refuse( $check->get_error_message() );
		}
		update_post_meta( $id, self::META, 1 );
		return $id;
	}

	/**
	 * Delete a capture nothing shows any more: no content item's card or file,
	 * and neither the panels' logo nor the posts' fallback picture. Anything
	 * else, an image the manager chose from the library included, is left.
	 *
	 * @param int $id The attachment's id.
	 * @return bool Whether it was deleted.
	 */
	public static function release( int $id ): bool {
		if ( $id <= 0 || ! get_post_meta( $id, self::META, true ) || self::inUse( $id ) ) {
			return false;
		}
		return false !== wp_delete_attachment( $id, true );
	}

	/**
	 * Whether anything WaitCast shows uses an attachment.
	 *
	 * @param int $id The attachment's id.
	 */
	private static function inUse( int $id ): bool {
		$settings = Settings::all();
		return $id === $settings['logo']
			|| $id === $settings['post_image']
			|| array() !== ContentItems::where( array( 'card_image' => $id ) )
			|| array() !== ContentItems::where( array( 'attachment_id' => $id ) );
	}

	/**
	 * A refusal with its status.
	 *
	 * @param string $message What the screen says.
	 * @param int    $status  The HTTP status.
	 */
	private static function refuse( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'waitcast_capture', $message, array( 'status' => $status ) );
	}
}
