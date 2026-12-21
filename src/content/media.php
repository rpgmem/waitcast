<?php
/**
 * The files a panel can play.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WP_Error;
use WP_Post;

/**
 * The format rules of the epic's decision 6 (#32), checked against a Media
 * Library attachment: its MIME type, its size, and for a video what WordPress
 * read from the file when it was uploaded (codec, length, frame size).
 *
 * A panel is often an Android TV box, which decodes H.264 everywhere and
 * HEVC only sometimes, so a video is MP4 with H.264 and nothing else; a video
 * whose codec WordPress could not read is refused too, since nothing says it
 * would play. Each refusal names the rule, so a manager knows what to change.
 *
 * An image is uploaded at up to {@see self::IMAGE_UPLOAD_BYTES}, and a panel
 * downloads one of the versions WordPress made of it, the smallest that
 * covers its screen (#98): {@see self::IMAGE_BYTES} binds that version, so
 * {@see self::sources()} offers only the versions within it.
 *
 * @phpstan-type Source array{url: string, width: int, height: int, bytes: int}
 */
final class Media {

	public const MB = 1048576;

	/**
	 * The largest version of an image a panel downloads.
	 */
	public const IMAGE_BYTES = 2 * self::MB;

	/**
	 * The largest image file a manager can choose, as uploaded.
	 */
	public const IMAGE_UPLOAD_BYTES = 15 * self::MB;

	public const VIDEO_BYTES = 50 * self::MB;

	public const MUSIC_BYTES = 20 * self::MB;

	/**
	 * The largest PDF converted into pages (#650).
	 */
	public const PDF_BYTES = 20 * self::MB;

	public const VIDEO_SECONDS = 240;

	/**
	 * The longest side of a video: 1080p in either orientation.
	 */
	public const VIDEO_SIDE = 1920;

	public const IMAGE_SECONDS = 10;

	public const PAGE_SECONDS = 30;

	/**
	 * How long an online video plays at most by default (#652): the safety
	 * net for one that ends with the video, the length of one that does not.
	 */
	public const STREAM_SECONDS = 300;

	/**
	 * How long each post of a posts item shows by default (#100).
	 */
	public const POST_SECONDS = 15;

	/**
	 * The MIME types each kind accepts.
	 */
	public const TYPES = array(
		ContentItems::KIND_IMAGE => array( 'image/jpeg', 'image/png', 'image/webp' ),
		ContentItems::KIND_VIDEO => array( 'video/mp4' ),
		ContentItems::KIND_PDF   => array( 'application/pdf' ),
		ContentItems::KIND_MUSIC => array( 'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/m4a' ),
	);

	private const H264 = '/avc|h\.?264/i';

	private const HEVC = '/hevc|hvc1|hev1|h\.?265/i';

	/**
	 * The post meta that keeps a video's codec when WordPress did not store
	 * one: read once from the file, never again for each manifest.
	 */
	public const CODEC_META = '_waitcast_video_codec';

	/**
	 * Whether an attachment can play as an item of a kind. A PDF is
	 * converted into its pages here when they are missing or stale
	 * ({@see PdfPages::ensure()}), so a refusal names why it cannot play.
	 *
	 * @param int    $attachment Attachment id.
	 * @param string $kind       An item kind other than page.
	 * @return true|WP_Error
	 */
	public static function check( int $attachment, string $kind ): true|WP_Error {
		$post = get_post( $attachment );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || ! isset( self::TYPES[ $kind ] ) ) {
			return self::refuse( 'waitcast_media_missing', __( 'The file is not in the Media Library.', 'waitcast' ) );
		}
		if ( ! in_array( (string) $post->post_mime_type, self::TYPES[ $kind ], true ) ) {
			return self::refuse(
				'waitcast_media_type',
				array(
					ContentItems::KIND_IMAGE => __( 'An image must be a JPG, PNG or WebP file.', 'waitcast' ),
					ContentItems::KIND_VIDEO => __( 'A video must be an MP4 file.', 'waitcast' ),
					ContentItems::KIND_PDF   => __( 'A PDF item must be a PDF file.', 'waitcast' ),
					ContentItems::KIND_MUSIC => __( 'Music must be an MP3 or M4A file.', 'waitcast' ),
				)[ $kind ] ?? ''
			);
		}

		if ( ContentItems::KIND_IMAGE === $kind ) {
			return self::image( $attachment );
		}

		$limit = array(
			ContentItems::KIND_VIDEO => self::VIDEO_BYTES,
			ContentItems::KIND_PDF   => self::PDF_BYTES,
			ContentItems::KIND_MUSIC => self::MUSIC_BYTES,
		)[ $kind ];
		if ( self::bytes( $attachment ) > $limit ) {
			/* translators: %s: the largest size allowed, such as "2 MB". */
			return self::refuse( 'waitcast_media_size', sprintf( __( 'The file is larger than %s.', 'waitcast' ), size_format( $limit ) ) );
		}

		if ( ContentItems::KIND_VIDEO === $kind ) {
			return self::video( $attachment );
		}
		if ( ContentItems::KIND_PDF === $kind ) {
			// Its pages, converted now when they are missing or older than the file.
			return PdfPages::ensure( $attachment );
		}
		return true;
	}

	/**
	 * The versions of an image a panel may download, narrowest first: the
	 * sizes WordPress made with the image's own proportions, the file it
	 * serves (which is "-scaled" for a large upload) and the upload itself,
	 * each a JPG, PNG or WebP of at most {@see self::IMAGE_BYTES}. A cropped
	 * size (a square thumbnail) is left out, because it shows less of the
	 * picture than the manager chose.
	 *
	 * @param int $attachment Attachment id.
	 * @return list<Source>
	 */
	public static function sources( int $attachment ): array {
		$url  = wp_get_attachment_url( $attachment );
		$file = get_attached_file( $attachment );
		$meta = wp_get_attachment_metadata( $attachment );
		if ( ! is_string( $url ) || ! is_string( $file ) || ! is_array( $meta ) ) {
			return array();
		}
		$width  = (int) ( $meta['width'] ?? 0 );
		$height = (int) ( $meta['height'] ?? 0 );
		if ( $width <= 0 || $height <= 0 ) {
			return array();
		}
		$base = trailingslashit( dirname( $url ) );
		$dir  = trailingslashit( dirname( $file ) );

		$found = array(
			array(
				'name'   => wp_basename( $file ),
				'width'  => $width,
				'height' => $height,
				'bytes'  => self::bytes( $attachment ),
				'mime'   => (string) get_post_mime_type( $attachment ),
			),
		);
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$found[] = array(
					'name'   => wp_basename( $size['file'] ),
					'width'  => (int) ( $size['width'] ?? 0 ),
					'height' => (int) ( $size['height'] ?? 0 ),
					'bytes'  => isset( $size['filesize'] ) && is_numeric( $size['filesize'] ) ? (int) $size['filesize'] : self::fileBytes( $dir . wp_basename( $size['file'] ) ),
					'mime'   => (string) ( $size['mime-type'] ?? '' ),
				);
			}
		}
		if ( is_string( $meta['original_image'] ?? null ) && '' !== $meta['original_image'] ) {
			$original = wp_get_original_image_path( $attachment );
			$sizes    = is_string( $original ) && is_readable( $original ) ? wp_getimagesize( $original ) : false;
			if ( is_array( $sizes ) ) {
				$found[] = array(
					'name'   => wp_basename( $meta['original_image'] ),
					'width'  => (int) $sizes[0],
					'height' => (int) $sizes[1],
					'bytes'  => self::fileBytes( (string) $original ),
					'mime'   => (string) ( $sizes['mime'] ?? '' ),
				);
			}
		}

		$sources = array();
		foreach ( $found as $one ) {
			$keep = $one['width'] > 0 && $one['height'] > 0
				&& $one['bytes'] > 0 && $one['bytes'] <= self::IMAGE_BYTES
				&& in_array( $one['mime'], self::TYPES[ ContentItems::KIND_IMAGE ], true )
				// The same proportions, give or take the pixel a resize rounds.
				&& abs( $one['width'] * $height - $one['height'] * $width ) <= $width + $height;
			if ( $keep ) {
				$sources[ $one['name'] ] = array(
					'url'    => $base . rawurlencode( $one['name'] ),
					'width'  => $one['width'],
					'height' => $one['height'],
					'bytes'  => $one['bytes'],
				);
			}
		}
		$sources = array_values( $sources );
		usort( $sources, static fn( array $a, array $b ): int => array( $a['width'], $a['bytes'] ) <=> array( $b['width'], $b['bytes'] ) );
		return $sources;
	}

	/**
	 * The longest a track's name, artist or album may be.
	 */
	public const TRACK_MAX = 200;

	/**
	 * A piece of music as the Media Library names it (#121): its title, and
	 * the artist and album WordPress read from the file or a manager typed.
	 *
	 * @param int $attachment Attachment id.
	 * @return array{title: string, artist: string, album: string}
	 */
	public static function track( int $attachment ): array {
		$meta = wp_get_attachment_metadata( $attachment );
		$meta = is_array( $meta ) ? $meta : array();
		return array(
			'title'  => html_entity_decode( get_the_title( $attachment ), ENT_QUOTES, 'UTF-8' ),
			'artist' => is_string( $meta['artist'] ?? null ) ? $meta['artist'] : '',
			'album'  => is_string( $meta['album'] ?? null ) ? $meta['album'] : '',
		);
	}

	/**
	 * A track's name, artist and album as they may be saved: plain text of
	 * up to TRACK_MAX characters, the name required.
	 *
	 * @param string $title  The name.
	 * @param string $artist The artist.
	 * @param string $album  The album.
	 * @return array{title: string, artist: string, album: string}|WP_Error
	 */
	public static function cleanTrack( string $title, string $artist, string $album ): array|WP_Error {
		$values = array(
			'title'  => sanitize_text_field( $title ),
			'artist' => sanitize_text_field( $artist ),
			'album'  => sanitize_text_field( $album ),
		);
		foreach ( $values as $key => $value ) {
			if ( mb_strlen( $value ) > self::TRACK_MAX || ( 'title' === $key && '' === $value ) ) {
				return new WP_Error(
					'waitcast_invalid',
					__( 'Give the track a name of up to 200 characters; the artist and the album take up to 200 too.', 'waitcast' ),
					array(
						'status' => 400,
						'column' => 'track_' . $key,
					)
				);
			}
		}
		return $values;
	}

	/**
	 * Correct a track's name, artist and album in the Media Library, where
	 * every use of the file reads them: the title is the attachment's, the
	 * artist and album its metadata, the fields WordPress's own edit screen
	 * writes.
	 *
	 * @param int                                                 $attachment Attachment id.
	 * @param array{title: string, artist: string, album: string} $track   From {@see cleanTrack()}.
	 */
	public static function saveTrack( int $attachment, array $track ): true|WP_Error {
		$done = wp_update_post(
			array(
				'ID'         => $attachment,
				'post_title' => $track['title'],
			),
			true
		);
		if ( $done instanceof WP_Error ) {
			return $done;
		}
		$meta           = wp_get_attachment_metadata( $attachment );
		$meta           = is_array( $meta ) ? $meta : array();
		$meta['artist'] = $track['artist'];
		$meta['album']  = $track['album'];
		wp_update_attachment_metadata( $attachment, $meta );
		return true;
	}

	/**
	 * The size of an attachment's file in bytes, 0 when it is gone.
	 *
	 * @param int $attachment Attachment id.
	 */
	public static function bytes( int $attachment ): int {
		$meta = wp_get_attachment_metadata( $attachment );
		if ( is_array( $meta ) && isset( $meta['filesize'] ) && is_numeric( $meta['filesize'] ) ) {
			return (int) $meta['filesize'];
		}
		$file = get_attached_file( $attachment );
		return is_string( $file ) && is_readable( $file ) ? (int) filesize( $file ) : 0;
	}

	/**
	 * How long an item plays, in seconds: the duration it was given, or the
	 * default of its kind; a video or a piece of music plays its whole file.
	 *
	 * @param array<string, mixed> $item The item.
	 */
	public static function seconds( array $item ): int {
		$kind = (string) $item['kind'];
		if ( Kinds::can( $kind, 'measured' ) ) {
			$meta = wp_get_attachment_metadata( (int) $item['attachment_id'] );
			$long = is_array( $meta ) && isset( $meta['length'] ) && is_numeric( $meta['length'] ) ? (int) ceil( (float) $meta['length'] ) : 0;
			if ( $long > 0 ) {
				return $long;
			}
		}
		if ( is_int( $item['duration'] ?? null ) ) {
			return $item['duration'];
		}
		return (int) Kinds::value( $kind, 'seconds', self::IMAGE_SECONDS );
	}

	/**
	 * The image rules: the upload is at most IMAGE_UPLOAD_BYTES, and at least
	 * one version of it is at most IMAGE_BYTES.
	 *
	 * @param int $attachment Attachment id.
	 * @return true|WP_Error
	 */
	private static function image( int $attachment ): true|WP_Error {
		$original = wp_get_original_image_path( $attachment );
		$uploaded = max( self::bytes( $attachment ), is_string( $original ) ? self::fileBytes( $original ) : 0 );
		if ( $uploaded > self::IMAGE_UPLOAD_BYTES ) {
			/* translators: %s: the largest size allowed, such as "15 MB". */
			return self::refuse( 'waitcast_media_size', sprintf( __( 'The file is larger than %s.', 'waitcast' ), size_format( self::IMAGE_UPLOAD_BYTES ) ) );
		}
		if ( array() === self::sources( $attachment ) ) {
			return self::refuse(
				'waitcast_media_versions',
				/* translators: %s: the largest size a panel downloads, such as "2 MB". */
				sprintf( __( 'No version of this image is %s or smaller, so a panel could not download it. Save it at a lower quality, or let WordPress make its smaller sizes.', 'waitcast' ), size_format( self::IMAGE_BYTES ) )
			);
		}
		return true;
	}

	/**
	 * The size of a file in bytes, 0 when it cannot be read.
	 *
	 * @param string $path The file.
	 */
	private static function fileBytes( string $path ): int {
		return is_readable( $path ) ? (int) filesize( $path ) : 0;
	}

	/**
	 * The video rules: H.264, never HEVC; up to VIDEO_SECONDS; up to 1080p.
	 *
	 * @param int $attachment Attachment id.
	 * @return true|WP_Error
	 */
	private static function video( int $attachment ): true|WP_Error {
		$meta  = wp_get_attachment_metadata( $attachment );
		$meta  = is_array( $meta ) ? $meta : array();
		$codec = self::codec( $attachment, $meta );
		if ( 1 === preg_match( self::HEVC, $codec ) ) {
			return self::refuse( 'waitcast_media_codec', __( 'This video is HEVC (H.265), which many panels cannot play. Export it as MP4 with H.264.', 'waitcast' ) );
		}
		if ( 1 !== preg_match( self::H264, $codec ) ) {
			return self::refuse( 'waitcast_media_codec', __( 'This video could not be read as H.264. Export it as MP4 with H.264 and AAC.', 'waitcast' ) );
		}
		$length = isset( $meta['length'] ) && is_numeric( $meta['length'] ) ? (float) $meta['length'] : 0.0;
		if ( $length > self::VIDEO_SECONDS + 0.5 ) {
			/* translators: %d: the longest video allowed, in seconds. */
			return self::refuse( 'waitcast_media_length', sprintf( __( 'A video can last up to %d seconds.', 'waitcast' ), self::VIDEO_SECONDS ) );
		}
		$side = max( (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ) );
		if ( $side > self::VIDEO_SIDE ) {
			return self::refuse( 'waitcast_media_resolution', __( 'A video can be up to 1080p (1920×1080 or 1080×1920).', 'waitcast' ) );
		}
		return true;
	}

	/**
	 * A video's codec: what WordPress stored at upload, or else what reading
	 * the file again gives, its codec or its FourCC (`avc1`, `hvc1`), kept in
	 * {@see CODEC_META}. The getID3 of WordPress 6.8 names no codec for an
	 * MP4, and WordPress keeps no FourCC, so the file is the one place to ask.
	 *
	 * @param int                  $attachment Attachment id.
	 * @param array<string, mixed> $meta       The attachment's metadata.
	 */
	public static function codec( int $attachment, array $meta ): string {
		if ( is_string( $meta['codec'] ?? null ) && '' !== $meta['codec'] ) {
			return $meta['codec'];
		}
		$kept = get_post_meta( $attachment, self::CODEC_META, true );
		if ( is_string( $kept ) && '' !== $kept ) {
			return $kept;
		}
		$file = get_attached_file( $attachment );
		if ( ! is_string( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		if ( ! function_exists( 'wp_read_video_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		// WordPress hands its filter the whole getID3 analysis, FourCC
		// included; the filter is added for this one read and removed after it.
		$fourcc = '';
		$catch  = static function ( mixed $metadata, mixed $file, mixed $format, mixed $data ) use ( &$fourcc ): mixed {
			unset( $file, $format );
			if ( is_array( $data ) && is_array( $data['video'] ?? null ) && is_string( $data['video']['fourcc'] ?? null ) ) {
				$fourcc = $data['video']['fourcc'];
			}
			return $metadata;
		};
		add_filter( 'wp_read_video_metadata', $catch, 10, 4 );
		$read = wp_read_video_metadata( $file );
		remove_filter( 'wp_read_video_metadata', $catch, 10 );
		$codec = is_array( $read ) && is_string( $read['codec'] ?? null ) && '' !== $read['codec'] ? $read['codec'] : $fourcc;
		$codec = sanitize_text_field( $codec );
		if ( '' !== $codec ) {
			update_post_meta( $attachment, self::CODEC_META, $codec );
		}
		return $codec;
	}

	/**
	 * A refusal a REST answer carries as a 400.
	 *
	 * @param string $code    Error code.
	 * @param string $message What is wrong.
	 */
	private static function refuse( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
