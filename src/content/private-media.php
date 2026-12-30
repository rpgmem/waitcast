<?php
/**
 * Files that reach the panels without being public on the internet.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Access\Roles;
use WP_Error;
use WP_Post;
use WP_REST_Response;

/**
 * A Media Library file marked "Panels only" (#255): it lives in
 * {@see self::FOLDER} under uploads, under a random name, behind a rule that
 * refuses the web server's direct answer, and a panel downloads it through
 * the authenticated `panel/media` route instead of its address.
 *
 * WordPress keeps the attachment, so the picker, the sizes and the metadata
 * work as for any other file; {@see self::META} marks it, written when the
 * attachment is added from the folder. The mark hides it from the media
 * listings and the REST API of anyone who cannot manage content.
 *
 * The deny rule is an `.htaccess`, which Apache reads and nginx ignores, so
 * the protection is measured, never assumed: {@see self::check()} asks the
 * site for a file of the folder without credentials, and
 * {@see self::state()} says what it answered.
 *
 * @phpstan-import-type Entry from Schedule
 * @phpstan-type Check array{state: string, at: int}
 */
final class PrivateMedia {

	/**
	 * The folder under uploads.
	 */
	public const FOLDER = 'waitcast-private';

	/**
	 * The post meta that marks a panels-only attachment.
	 */
	public const META = '_waitcast_panels_only';

	/**
	 * The upload parameter that asks for the folder.
	 */
	public const PARAM = 'waitcast_panels_only';

	/**
	 * The last measure of the folder's protection, not autoloaded.
	 */
	public const CHECK_OPTION = 'waitcast_private_media_check';

	/**
	 * How long a measure holds before the next admin view measures again.
	 */
	public const CHECK_EVERY = 12 * HOUR_IN_SECONDS;

	/**
	 * The file the measure asks for.
	 */
	public const PROBE = 'waitcast-probe.txt';

	public const PROTECTED = 'protected';
	public const EXPOSED   = 'exposed';
	public const UNKNOWN   = 'unknown';

	/**
	 * What the folder's `.htaccess` says: Apache 2.4, and 2.2 through
	 * mod_access_compat.
	 */
	private const HTACCESS = "# WaitCast: files here are served by the plugin, never directly.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

	/**
	 * Hook the upload, the listings and the attachment page.
	 *
	 * - `wp_handle_upload_prefilter` (10): the one place that sees an upload
	 *   before WordPress picks its folder and name.
	 * - `add_attachment` (10): the attachment exists and its file is known.
	 * - `ajax_query_attachments_args` (10), `rest_attachment_query` (10) and
	 *   `rest_prepare_attachment` (10): the listings a visitor can reach.
	 * - `template_redirect` (10): the attachment page, where a site has them.
	 * - `wp_prepare_attachment_for_js` (10): what the media modal draws, run
	 *   for every attachment it lists.
	 */
	public static function register(): void {
		add_filter( 'wp_handle_upload_prefilter', array( self::class, 'prefilter' ) );
		add_action( 'add_attachment', array( self::class, 'mark' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'modalQuery' ) );
		add_filter( 'rest_attachment_query', array( self::class, 'restQuery' ) );
		add_filter( 'rest_prepare_attachment', array( self::class, 'restItem' ), 10, 2 );
		add_action( 'template_redirect', array( self::class, 'attachmentPage' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( self::class, 'forModal' ), 10, 2 );
	}

	/**
	 * Whether the current user may see and upload panels-only files.
	 */
	public static function canManage(): bool {
		return current_user_can( Roles::MANAGE_CONTENT );
	}

	/**
	 * Send an upload that asks for it to the folder, under a random name.
	 * The upload's nonce is core's (`media-form`), checked before this runs;
	 * the capability is checked here.
	 *
	 * @param array<string, mixed> $file The upload, as `$_FILES` holds it.
	 * @return array<string, mixed>
	 */
	public static function prefilter( array $file ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core's async upload checked its media-form nonce before this filter.
		if ( ! isset( $_POST[ self::PARAM ] ) || '1' !== sanitize_text_field( wp_unslash( $_POST[ self::PARAM ] ) ) ) {
			return $file;
		}
		if ( ! self::canManage() ) {
			$file['error'] = __( 'You cannot upload panels-only files.', 'waitcast' );
			return $file;
		}
		$extension    = strtolower( (string) pathinfo( (string) ( $file['name'] ?? '' ), PATHINFO_EXTENSION ) );
		$file['name'] = self::randomName( $extension );
		self::divert();
		return $file;
	}

	/**
	 * A name nobody can guess.
	 *
	 * @param string $extension The file's extension, without the dot.
	 */
	public static function randomName( string $extension ): string {
		$name = bin2hex( random_bytes( 12 ) );
		return '' === $extension ? $name : $name . '.' . $extension;
	}

	/**
	 * Point this request's uploads at the folder.
	 */
	public static function divert(): void {
		add_filter( 'upload_dir', array( self::class, 'uploadDir' ) );
	}

	/**
	 * Stop pointing this request's uploads at the folder.
	 */
	public static function undivert(): void {
		remove_filter( 'upload_dir', array( self::class, 'uploadDir' ) );
	}

	/**
	 * The upload folder, moved to {@see self::FOLDER} with no year and month.
	 *
	 * @param array<string, mixed> $uploads What `wp_upload_dir()` answers.
	 * @return array<string, mixed>
	 */
	public static function uploadDir( array $uploads ): array {
		$uploads['subdir'] = '/' . self::FOLDER;
		$uploads['path']   = untrailingslashit( (string) $uploads['basedir'] ) . $uploads['subdir'];
		$uploads['url']    = untrailingslashit( (string) $uploads['baseurl'] ) . $uploads['subdir'];
		self::protect( (string) $uploads['path'] );
		return $uploads;
	}

	/**
	 * The folder's path.
	 */
	public static function path(): string {
		$uploads = wp_upload_dir( null, false );
		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * Make the folder and its deny rule, where they are missing.
	 *
	 * @param string $path The folder.
	 */
	public static function protect( string $path ): void {
		if ( ! wp_mkdir_p( $path ) ) {
			return;
		}
		$rules = $path . '/.htaccess';
		if ( ! file_exists( $rules ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the plugin's own folder under uploads, written before any request can reach it.
			file_put_contents( $rules, self::HTACCESS );
		}
		$index = $path . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an empty index, so a server that lists folders lists nothing.
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Mark an attachment whose file is in the folder, and measure the folder
	 * again on the next admin view, since it may be new.
	 *
	 * @param int $attachment Attachment id.
	 */
	public static function mark( int $attachment ): void {
		$file = get_attached_file( $attachment );
		if ( ! is_string( $file ) || ! self::inFolder( $file ) ) {
			return;
		}
		update_post_meta( $attachment, self::META, '1' );
		$check = self::lastCheck();
		if ( null === $check ) {
			return;
		}
		update_option(
			self::CHECK_OPTION,
			array(
				'state' => $check['state'],
				'at'    => 0,
			),
			false
		);
	}

	/**
	 * Whether a path is inside the folder.
	 *
	 * @param string $file A path.
	 */
	public static function inFolder( string $file ): bool {
		return str_starts_with( wp_normalize_path( $file ), wp_normalize_path( self::path() ) . '/' );
	}

	/**
	 * Whether an attachment is panels only.
	 *
	 * @param int $attachment Attachment id.
	 */
	public static function is( int $attachment ): bool {
		return $attachment > 0 && '1' === get_post_meta( $attachment, self::META, true );
	}

	/**
	 * The path of a file a panel may download for an attachment: its own
	 * file, one of its image versions, or a page of a PDF, named by its
	 * base name. Anything else is null, so the route cannot be asked for
	 * another file.
	 *
	 * @param int    $attachment Attachment id.
	 * @param string $name       The file's base name.
	 */
	public static function file( int $attachment, string $name ): ?string {
		$main = get_attached_file( $attachment );
		if ( ! self::is( $attachment ) || ! is_string( $main ) || ! self::inFolder( $main ) ) {
			return null;
		}
		$allowed = array( wp_basename( $main ) );
		foreach ( Media::sources( $attachment ) as $source ) {
			$allowed[] = rawurldecode( wp_basename( (string) wp_parse_url( $source['url'], PHP_URL_PATH ) ) );
		}
		if ( '' === $name ) {
			return null;
		}
		if ( ! in_array( $name, $allowed, true ) ) {
			// A PDF's pages are its own files too (#650).
			foreach ( PdfPages::ids( $attachment ) as $page ) {
				$path = self::file( $page, $name );
				if ( null !== $path ) {
					return $path;
				}
			}
			return null;
		}
		$path = dirname( $main ) . '/' . $name;
		return is_file( $path ) && is_readable( $path ) ? $path : null;
	}

	/**
	 * The address a panel downloads a panels-only file from.
	 *
	 * @param int    $item The content item's id.
	 * @param string $url  The file's own address, whose base name names it.
	 */
	public static function url( int $item, string $url ): string {
		$name = rawurldecode( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		return add_query_arg( 'file', rawurlencode( $name ), rest_url( 'waitcast/v1/panel/media/' . $item ) );
	}

	/**
	 * A manifest entry whose file is panels only, pointed at the route:
	 * its address and every image version's, and `auth`, which tells the
	 * player to send the device's token. Any other entry is left as it is.
	 *
	 * @param array<string, mixed> $entry      The entry.
	 * @param int                  $item       The content item's id.
	 * @param int                  $attachment The attachment it plays.
	 * @phpstan-param Entry $entry
	 * @phpstan-return Entry
	 * @return array<string, mixed>
	 */
	public static function entry( array $entry, int $item, int $attachment ): array {
		if ( ! self::is( $attachment ) || '' === $entry['url'] ) {
			return $entry;
		}
		$entry['url'] = self::url( $item, $entry['url'] );
		if ( isset( $entry['sources'] ) ) {
			foreach ( $entry['sources'] as $index => $source ) {
				$entry['sources'][ $index ]['url'] = self::url( $item, $source['url'] );
			}
		}
		$entry['auth'] = true;
		return $entry;
	}

	/**
	 * The address a manager's screen shows a panels-only file from: the
	 * `content/media` route, signed in by the session's cookie and the REST
	 * nonce in the address, because an `<img>` sends no header.
	 *
	 * @param int    $attachment Attachment id.
	 * @param string $url        The file's own address, whose base name names it.
	 */
	public static function preview( int $attachment, string $url ): string {
		$name = rawurldecode( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		return add_query_arg(
			array(
				'file'     => rawurlencode( $name ),
				'_wpnonce' => wp_create_nonce( 'wp_rest' ),
			),
			rest_url( 'waitcast/v1/content/media/' . $attachment )
		);
	}

	/**
	 * An image's address for a manager's screen at a size: its own, or the
	 * preview when it is panels only. Empty when there is none.
	 *
	 * @param int    $attachment Attachment id.
	 * @param string $size       An image size.
	 */
	public static function image( int $attachment, string $size ): string {
		$url = (string) wp_get_attachment_image_url( $attachment, $size );
		return '' !== $url && self::is( $attachment ) ? self::preview( $attachment, $url ) : $url;
	}

	/**
	 * A panels-only file as the media modal sees it: marked, so the grid
	 * draws the lock and the details name it, and every address pointed at
	 * the preview, so its thumbnails are not broken images. Only a manager
	 * of content lists it, so nobody else reaches this.
	 *
	 * @param array<string, mixed> $response What the modal receives.
	 * @param WP_Post              $post     The attachment.
	 * @return array<string, mixed>
	 */
	public static function forModal( array $response, WP_Post $post ): array {
		$id = (int) $post->ID;
		if ( ! self::is( $id ) || ! self::canManage() ) {
			return $response;
		}
		$response['waitcastPanelsOnly'] = true;
		if ( is_string( $response['url'] ?? null ) && '' !== $response['url'] ) {
			$response['url'] = self::preview( $id, $response['url'] );
		}
		if ( isset( $response['sizes'] ) && is_array( $response['sizes'] ) ) {
			foreach ( $response['sizes'] as $size => $data ) {
				if ( is_array( $data ) && is_string( $data['url'] ?? null ) ) {
					$response['sizes'][ $size ]['url'] = self::preview( $id, $data['url'] );
				}
			}
		}
		return $response;
	}

	/**
	 * Move a public file into the folder (#255, "Make panels only"): the
	 * file, every image version and the original WordPress kept, each under
	 * a random name, then the attachment's path and metadata, and the mark.
	 * Its old address stops working. A move that fails half way puts back
	 * what it moved.
	 *
	 * @param int $attachment Attachment id.
	 * @return true|WP_Error
	 */
	public static function move( int $attachment ): bool|WP_Error {
		if ( self::is( $attachment ) ) {
			return new WP_Error( 'waitcast_already_private', __( 'This file is already for panels only.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( self::EXPOSED === self::state() ) {
			return new WP_Error( 'waitcast_private_exposed', __( 'The panels-only folder is reachable from the internet, so nothing is moved into it: see Needs a look on the Overview.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$folder = self::path();
		self::protect( $folder );
		$done = self::relocate(
			$attachment,
			$folder,
			static fn( string $from ): string => $folder . '/' . self::randomName( strtolower( (string) pathinfo( $from, PATHINFO_EXTENSION ) ) )
		);
		if ( true !== $done ) {
			return $done;
		}
		update_post_meta( $attachment, self::META, '1' );
		clean_post_cache( $attachment );
		// A PDF's pages go with it (#650).
		PdfPages::follow( $attachment );
		return true;
	}

	/**
	 * Move a panels-only file back to the Media Library (#1041, "Make
	 * public"): into the uploads folder of the current month, named after
	 * the attachment's title, each image version and the original beside it.
	 * Its panels-only address stops working and the file is public again. A
	 * move that fails half way puts back what it moved.
	 *
	 * @param int $attachment Attachment id.
	 * @return true|WP_Error
	 */
	public static function release( int $attachment ): bool|WP_Error {
		if ( $attachment < 1 || ! self::is( $attachment ) ) {
			return new WP_Error( 'waitcast_already_public', __( 'This file is already public.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$uploads = wp_upload_dir();
		$folder  = (string) $uploads['path'];
		if ( '' !== (string) $uploads['error'] || ! wp_mkdir_p( $folder ) || ! wp_is_writable( $folder ) ) {
			return new WP_Error( 'waitcast_folder', __( 'The uploads folder cannot be written.', 'waitcast' ), array( 'status' => 500 ) );
		}
		$base = sanitize_file_name( (string) get_the_title( $attachment ) );
		$base = '' === $base ? 'file' : $base;
		$done = self::relocate(
			$attachment,
			$folder,
			static function ( string $from, string $suffix ) use ( $folder, $base ): string {
				$extension = strtolower( (string) pathinfo( $from, PATHINFO_EXTENSION ) );
				return $folder . '/' . wp_unique_filename( $folder, $base . $suffix . ( '' === $extension ? '' : '.' . $extension ) );
			}
		);
		if ( true !== $done ) {
			return $done;
		}
		delete_post_meta( $attachment, self::META );
		clean_post_cache( $attachment );
		PdfPages::follow( $attachment );
		return true;
	}

	/**
	 * Move an attachment's file, every image version and the original
	 * WordPress kept into a folder, under the names `$name` gives (from the
	 * old path and a suffix: empty for the file, `-WxH` for a version,
	 * `-original` for the original), then its path and metadata. A move that
	 * fails half way puts back what it moved and changes nothing.
	 *
	 * @param int                              $attachment Attachment id.
	 * @param string                           $folder     The folder.
	 * @param callable(string, string): string $name       The new path of a file.
	 * @return true|WP_Error
	 */
	private static function relocate( int $attachment, string $folder, callable $name ): bool|WP_Error {
		$main = get_attached_file( $attachment, true );
		if ( ! is_string( $main ) || ! is_file( $main ) ) {
			return new WP_Error( 'waitcast_no_file', __( 'The file of this item is missing.', 'waitcast' ), array( 'status' => 404 ) );
		}
		if ( ! is_dir( $folder ) || ! wp_is_writable( $folder ) ) {
			return new WP_Error( 'waitcast_folder', __( 'The panels-only folder cannot be written.', 'waitcast' ), array( 'status' => 500 ) );
		}
		$source  = dirname( $main );
		$meta    = wp_get_attachment_metadata( $attachment );
		$meta    = is_array( $meta ) ? $meta : array();
		$moved   = array();
		$rename  = static function ( string $from, string $suffix ) use ( $name, &$moved ): ?string {
			$to = $name( $from, $suffix );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- a move inside uploads, which WP_Filesystem would copy and delete; a refusal is answered by the caller, never printed.
			if ( ! @rename( $from, $to ) ) {
				return null;
			}
			$moved[ $to ] = $from;
			return $to;
		};
		$main_to = $rename( $main, '' );
		$failed  = null === $main_to;
		if ( ! $failed && isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size => $data ) {
				$from = is_array( $data ) && is_string( $data['file'] ?? null ) ? $source . '/' . wp_basename( $data['file'] ) : '';
				if ( '' === $from || ! is_file( $from ) ) {
					continue;
				}
				$to = $rename( $from, '-' . (int) ( $data['width'] ?? 0 ) . 'x' . (int) ( $data['height'] ?? 0 ) );
				if ( null === $to ) {
					$failed = true;
					break;
				}
				$meta['sizes'][ $size ]['file'] = wp_basename( $to );
			}
		}
		if ( ! $failed && is_string( $meta['original_image'] ?? null ) && is_file( $source . '/' . wp_basename( $meta['original_image'] ) ) ) {
			$to = $rename( $source . '/' . wp_basename( $meta['original_image'] ), '-original' );
			if ( null === $to ) {
				$failed = true;
			} else {
				$meta['original_image'] = wp_basename( $to );
			}
		}
		if ( $failed ) {
			foreach ( $moved as $to => $from ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- puts back a file this move took, best effort; the error below names the failure.
				@rename( $to, $from );
			}
			return new WP_Error( 'waitcast_move_failed', __( 'The file could not be moved; nothing changed.', 'waitcast' ), array( 'status' => 500 ) );
		}
		update_attached_file( $attachment, (string) $main_to );
		if ( array() !== $meta ) {
			if ( isset( $meta['file'] ) ) {
				$meta['file'] = _wp_relative_upload_path( (string) $main_to );
			}
			wp_update_attachment_metadata( $attachment, $meta );
		}
		return true;
	}

	/**
	 * The media modal's query, narrowed by the picker's filter
	 * (`query[waitcast_visibility]`, which core's allowlist leaves out of
	 * the arguments) and, for anyone who cannot manage content, to the
	 * public files.
	 *
	 * @param array<string, mixed> $query The attachment query.
	 * @return array<string, mixed>
	 */
	public static function modalQuery( array $query ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core's query-attachments checked the user may upload; this only narrows what it lists.
		$raw  = isset( $_REQUEST['query']['waitcast_visibility'] ) ? sanitize_key( wp_unslash( $_REQUEST['query']['waitcast_visibility'] ) ) : '';
		$view = self::canManage() ? $raw : 'public';
		return self::narrow( $query, $view );
	}

	/**
	 * The REST listing of attachments, without panels-only files for anyone
	 * who cannot manage content.
	 *
	 * @param array<string, mixed> $query The query.
	 * @return array<string, mixed>
	 */
	public static function restQuery( array $query ): array {
		return self::canManage() ? $query : self::narrow( $query, 'public' );
	}

	/**
	 * A query limited to panels-only files (`panels`), to the others
	 * (`public`), or left as it is.
	 *
	 * @param array<string, mixed> $query The query.
	 * @param string               $view  `panels`, `public` or anything else.
	 * @return array<string, mixed>
	 */
	public static function narrow( array $query, string $view ): array {
		if ( 'panels' !== $view && 'public' !== $view ) {
			return $query;
		}
		$meta                = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array();
		$meta[]              = array(
			'key'     => self::META,
			'compare' => 'panels' === $view ? 'EXISTS' : 'NOT EXISTS',
		);
		$query['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed meta key, on the media listings only.
		return $query;
	}

	/**
	 * One attachment through the REST API: a panels-only file answers 404 to
	 * anyone who cannot manage content, as if it were not there.
	 *
	 * @param WP_REST_Response $response The answer.
	 * @param WP_Post          $post     The attachment.
	 */
	public static function restItem( WP_REST_Response $response, WP_Post $post ): WP_REST_Response {
		if ( ! self::is( (int) $post->ID ) || self::canManage() ) {
			return $response;
		}
		return new WP_REST_Response(
			array(
				'code'    => 'rest_post_invalid_id',
				'message' => __( 'Invalid post ID.', 'default' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- core's own message, so the answer reads like any other missing attachment.
				'data'    => array( 'status' => 404 ),
			),
			404
		);
	}

	/**
	 * The attachment page of a panels-only file is a 404 to anyone who
	 * cannot manage content.
	 */
	public static function attachmentPage(): void {
		if ( ! is_attachment() || ! self::is( (int) get_queried_object_id() ) || self::canManage() ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
	}

	/**
	 * The last measure, or null before the first.
	 *
	 * @return Check|null
	 */
	public static function lastCheck(): ?array {
		$stored = get_option( self::CHECK_OPTION );
		if ( ! is_array( $stored ) || ! is_string( $stored['state'] ?? null ) || ! is_int( $stored['at'] ?? null ) ) {
			return null;
		}
		return array(
			'state' => $stored['state'],
			'at'    => $stored['at'],
		);
	}

	/**
	 * What the folder's protection was last measured as: `protected`,
	 * `exposed` or `unknown`, and `unknown` before the first measure.
	 */
	public static function state(): string {
		$check = self::lastCheck();
		return null === $check ? self::UNKNOWN : $check['state'];
	}

	/**
	 * Measure again when the last measure is older than
	 * {@see self::CHECK_EVERY}, and only where the folder exists, so a site
	 * that never used it makes no request.
	 *
	 * @param int $now Unix UTC timestamp.
	 */
	public static function refresh( int $now ): void {
		if ( ! is_dir( self::path() ) ) {
			return;
		}
		$check = self::lastCheck();
		if ( null !== $check && $now - $check['at'] < self::CHECK_EVERY ) {
			return;
		}
		self::check( $now );
	}

	/**
	 * Ask the site, with no credentials, for a file of the folder: an answer
	 * that carries the file means anyone on the internet gets it.
	 *
	 * @param int $now Unix UTC timestamp.
	 */
	public static function check( int $now ): string {
		$path = self::path();
		self::protect( $path );
		$token = bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the probe in the plugin's own folder, a random word and nothing else.
		$written = false !== file_put_contents( $path . '/' . self::PROBE, $token );
		$state   = self::UNKNOWN;
		if ( $written ) {
			$uploads  = wp_upload_dir( null, false );
			$response = wp_safe_remote_get(
				untrailingslashit( (string) $uploads['baseurl'] ) . '/' . self::FOLDER . '/' . self::PROBE,
				array(
					'timeout'     => 10,
					'redirection' => 0,
				)
			);
			if ( ! is_wp_error( $response ) ) {
				$open  = 200 === (int) wp_remote_retrieve_response_code( $response ) && str_contains( (string) wp_remote_retrieve_body( $response ), $token );
				$state = $open ? self::EXPOSED : self::PROTECTED;
			}
			wp_delete_file( $path . '/' . self::PROBE );
		}
		update_option(
			self::CHECK_OPTION,
			array(
				'state' => $state,
				'at'    => $now,
			),
			false
		);
		return $state;
	}
}
