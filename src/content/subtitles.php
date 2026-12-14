<?php
/**
 * A video's subtitles (#474): an `.srt` or `.vtt` in the Media Library,
 * kept as UTF-8 WebVTT, read into cues the panel draws itself.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Access\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress already accepts both extensions (`srt` as `text/plain`, `vtt` as
 * `text/vtt`). An upload by a content manager is rewritten before WordPress
 * stores it: an SRT becomes WebVTT, Latin-1 becomes UTF-8, and the file is
 * kept as `<name>.vtt`, so every subtitle in the library has one shape.
 *
 * The cues travel in the panel's manifest rather than as a second file: they
 * are small, the manifest is what a panel keeps for offline, and a panel draws
 * them itself, so no `<track>` has to load. The text of a cue is plain, its
 * tags dropped, and at most LINES lines.
 *
 * @phpstan-type Cue array{0: float, 1: float, 2: string}
 */
final class Subtitles {

	/**
	 * The largest subtitle file taken, in bytes: two hours of dense dialogue
	 * fit well under it.
	 */
	public const MAX_BYTES = 512 * 1024;

	/**
	 * The most cues a file gives a panel.
	 */
	public const MAX_CUES = 3000;

	/**
	 * The most lines a cue shows; more are joined into the last one.
	 */
	public const LINES = 2;

	public const MIME = 'text/vtt';

	/**
	 * Hook the upload.
	 *
	 * - `wp_handle_upload_prefilter` (5): before WordPress names the file, and
	 *   before PrivateMedia (10) renames a panels-only upload, so the name it
	 *   draws keeps the `.vtt` extension.
	 */
	public static function register(): void {
		add_filter( 'wp_handle_upload_prefilter', array( self::class, 'prefilter' ), 5 );
	}

	/**
	 * Rewrite a content manager's `.srt` or `.vtt` upload as UTF-8 WebVTT.
	 * Anyone else's upload is left to WordPress, untouched. The upload's
	 * nonce is core's, checked before this runs; the capability is checked
	 * here.
	 *
	 * @param array<string, mixed> $file The upload, as `$_FILES` holds it.
	 * @return array<string, mixed>
	 */
	public static function prefilter( array $file ): array {
		$name      = (string) ( $file['name'] ?? '' );
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'srt', 'vtt' ), true ) || ! current_user_can( Roles::MANAGE_CONTENT ) ) {
			return $file;
		}
		$path = (string) ( $file['tmp_name'] ?? '' );
		$size = '' === $path || ! is_readable( $path ) ? false : filesize( $path );
		if ( false === $size || $size > self::MAX_BYTES ) {
			/* translators: %s: the largest size, such as 512 KB. */
			$file['error'] = sprintf( __( 'A subtitle file can be up to %s.', 'waitcast' ), size_format( self::MAX_BYTES ) );
			return $file;
		}
		$vtt = self::toVtt( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the upload's own temporary file.
		if ( null === $vtt ) {
			$file['error'] = __( 'This file holds no subtitles: each needs a line such as 00:00:01,000 --> 00:00:04,000 followed by its text.', 'waitcast' );
			return $file;
		}
		file_put_contents( $path, $vtt ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the upload's own temporary file, before WordPress moves it.
		$file['name'] = pathinfo( $name, PATHINFO_FILENAME ) . '.vtt';
		$file['type'] = self::MIME;
		$file['size'] = strlen( $vtt );
		return $file;
	}

	/**
	 * A subtitle file as UTF-8 WebVTT, null when it holds no cue.
	 *
	 * @param string $raw The file as uploaded: SRT or WebVTT, UTF-8 or Latin-1.
	 */
	public static function toVtt( string $raw ): ?string {
		if ( str_starts_with( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			// What a Windows editor saves an SRT in when it is not UTF-8.
			$raw = (string) mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' );
		}
		$text = trim( str_replace( array( "\r\n", "\r" ), "\n", $raw ) );
		if ( ! str_starts_with( $text, 'WEBVTT' ) ) {
			// SRT writes the milliseconds after a comma.
			$text = "WEBVTT\n\n" . (string) preg_replace( '/(\d{2}:\d{2}:\d{2}),(\d{3})/', '$1.$2', $text );
		}
		return array() === self::cues( $text ) ? null : $text . "\n";
	}

	/**
	 * The cues of a WebVTT text: start and end in seconds, and the plain text.
	 *
	 * @param string $vtt The text.
	 * @return list<Cue>
	 */
	public static function cues( string $vtt ): array {
		$cues   = array();
		$blocks = preg_split( '/\n{2,}/', trim( str_replace( array( "\r\n", "\r" ), "\n", $vtt ) ) );
		foreach ( false === $blocks ? array() : $blocks as $block ) {
			$lines = explode( "\n", $block );
			// A cue may open with an identifier line before its timing.
			while ( array() !== $lines && ! str_contains( $lines[0], '-->' ) ) {
				array_shift( $lines );
			}
			if ( array() === $lines || ! preg_match( '/^\s*((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})\s+-->\s+((?:\d+:)?\d{1,2}:\d{2}[.,]\d{1,3})/', (string) array_shift( $lines ), $time ) ) {
				continue;
			}
			$start = self::seconds( $time[1] );
			$end   = self::seconds( $time[2] );
			$text  = self::text( $lines );
			if ( $end <= $start || '' === $text ) {
				continue;
			}
			$cues[] = array( $start, $end, $text );
			if ( count( $cues ) >= self::MAX_CUES ) {
				break;
			}
		}
		return $cues;
	}

	/**
	 * A cue's lines as plain text: tags and SRT positioning dropped,
	 * entities decoded, at most LINES lines.
	 *
	 * @param string[] $lines The cue's text lines.
	 */
	private static function text( array $lines ): string {
		$clean = array();
		foreach ( $lines as $line ) {
			$line = (string) preg_replace( '/\{\\\\[^}]*\}/', '', $line );
			$line = trim( html_entity_decode( wp_strip_all_tags( $line ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}
		if ( count( $clean ) > self::LINES ) {
			$clean = array_merge( array_slice( $clean, 0, self::LINES - 1 ), array( implode( ' ', array_slice( $clean, self::LINES - 1 ) ) ) );
		}
		return implode( "\n", $clean );
	}

	/**
	 * A timestamp in seconds.
	 *
	 * @param string $stamp `hh:mm:ss.mmm` or `mm:ss.mmm`.
	 */
	private static function seconds( string $stamp ): float {
		$parts = array_reverse( explode( ':', str_replace( ',', '.', $stamp ) ) );
		return round( (float) $parts[0] + 60 * (int) ( $parts[1] ?? 0 ) + 3600 * (int) ( $parts[2] ?? 0 ), 3 );
	}

	/**
	 * Whether an attachment is a subtitle file.
	 *
	 * @param int $attachment The attachment.
	 */
	public static function is( int $attachment ): bool {
		return $attachment > 0 && 'attachment' === get_post_type( $attachment ) && self::MIME === get_post_mime_type( $attachment );
	}

	/**
	 * A subtitle attachment's cues, none when its file is gone or too large.
	 *
	 * @param int $attachment The attachment.
	 * @return list<Cue>
	 */
	public static function forAttachment( int $attachment ): array {
		$path = self::is( $attachment ) ? get_attached_file( $attachment ) : false;
		if ( ! is_string( $path ) || ! is_readable( $path ) ) {
			return array();
		}
		$size = filesize( $path );
		if ( false === $size || $size > self::MAX_BYTES ) {
			return array();
		}
		return self::cues( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of the Media Library.
	}

	/**
	 * The name a file is known by: its stored file name without the extension.
	 *
	 * @param int $attachment The attachment.
	 */
	public static function baseName( int $attachment ): string {
		$file = (string) get_post_meta( $attachment, '_wp_attached_file', true );
		return '' === $file ? '' : (string) pathinfo( $file, PATHINFO_FILENAME );
	}

	/**
	 * The subtitle file named as a video is (`class.mp4` → `class.vtt`), the
	 * newest when there are several; null for none.
	 *
	 * @param int $video The video's attachment.
	 */
	public static function match( int $video ): ?int {
		$base = self::baseName( $video );
		if ( '' === $base ) {
			return null;
		}
		global $wpdb;
		$file = $base . '.vtt';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off lookup when a video is added; WordPress has no query by attached file name.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'attachment' AND p.post_mime_type = %s AND m.meta_key = '_wp_attached_file' AND ( m.meta_value = %s OR m.meta_value LIKE %s ) ORDER BY p.ID DESC LIMIT 1",
				self::MIME,
				$file,
				'%/' . $wpdb->esc_like( $file )
			)
		);
		return null === $found ? null : (int) $found;
	}

	/**
	 * Whether a subtitle file is named as its video is, which is what the
	 * form tells the manager when it was linked by the name.
	 *
	 * @param int $video    The video's attachment.
	 * @param int $subtitle The subtitle's attachment.
	 */
	public static function matches( int $video, int $subtitle ): bool {
		$base = self::baseName( $video );
		return '' !== $base && self::baseName( $subtitle ) === $base;
	}
}
