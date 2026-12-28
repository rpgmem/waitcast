<?php
/**
 * WaitCast → Locations: a location's setup to a file and back.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Model\LocationFile;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * The export and import forms of the locations list (#742).
 *
 * A preview is a single-use key, and its transient is read again: the
 * creation claims it by deleting it, so a second post of the same preview
 * finds nothing to create.
 *
 * Export answers with the file. Import runs in two steps: the file is read
 * and checked, and the screen shows what it would create; a second post,
 * carrying a token, creates the location. The checked file waits between the
 * two in a transient of the user who sent it, for {@see self::PREVIEW_TTL}
 * seconds; it holds the setup only, never personal data.
 *
 * {@see LocationsPage::process()} checks the capability and the nonce before
 * any of this runs.
 *
 * @phpstan-import-type File from LocationFile
 * @phpstan-import-type Counts from LocationFile
 * @phpstan-type Preview array{token: string, name: string, counts: Counts, calendars: array<string, string>, notes: list<string>}
 * @phpstan-type Download array{filename: string, body: string}
 */
final class LocationTransfer {

	/**
	 * The actions this class answers.
	 */
	public const ACTIONS = array( self::EXPORT, self::PREVIEW, self::CREATE );

	/**
	 * Download a location's file.
	 */
	public const EXPORT = 'export_location';

	/**
	 * Read an uploaded file and show what it creates.
	 */
	public const PREVIEW = 'import_preview';

	/**
	 * Create the location the preview showed.
	 */
	public const CREATE = 'import_location';

	/**
	 * The upload field, and the post key handle() fills with its text.
	 */
	public const FIELD = 'waitcast_file';

	/**
	 * How long a preview waits for its confirmation, in seconds.
	 */
	public const PREVIEW_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * The transient prefix of a waiting preview.
	 */
	private const TRANSIENT = 'waitcast_import_';

	/**
	 * The file an export answers with, for this request only.
	 *
	 * @var Download|null
	 */
	private static ?array $download = null;

	/**
	 * The preview of a file just read, for this request only.
	 *
	 * @var Preview|null
	 */
	private static ?array $preview = null;

	/**
	 * Run one of {@see self::ACTIONS}.
	 *
	 * @param string                $action   The action.
	 * @param int                   $location The location, for an export.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param array<string, string> $errors   Field => reason, by reference.
	 * @return string|null Where to go on success, or null to show the screen.
	 */
	public static function process( string $action, int $location, array $post, array &$errors ): ?string {
		self::$download = null;
		self::$preview  = null;
		return match ( $action ) {
			self::EXPORT  => self::export( $location ),
			self::PREVIEW => self::preview( $post, $errors ),
			self::CREATE  => self::create( $post, $errors ),
			default       => null,
		};
	}

	/**
	 * The file an export of this request answers with.
	 *
	 * @return Download|null
	 */
	public static function download(): ?array {
		return self::$download;
	}

	/**
	 * The preview of a file read in this request.
	 *
	 * @return Preview|null
	 */
	public static function shown(): ?array {
		return self::$preview;
	}

	/**
	 * Send the export and end the request. Called by
	 * {@see LocationsPage::handle()} before anything is printed.
	 *
	 * @param array $file The file.
	 * @phpstan-param Download $file
	 * @codeCoverageIgnore Headers and exit; the file itself is tested through download().
	 */
	public static function send( array $file ): never {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, encoded by wp_json_encode().
		exit;
	}

	/**
	 * The text of the uploaded file, or '' when none arrived intact.
	 *
	 * @param array<string, mixed> $upload One entry of $_FILES.
	 */
	public static function uploaded( array $upload ): string {
		$path = is_string( $upload['tmp_name'] ?? null ) ? $upload['tmp_name'] : '';
		if ( UPLOAD_ERR_OK !== ( $upload['error'] ?? null ) || '' === $path || ! is_uploaded_file( $path ) ) {
			return '';
		}
		if ( (int) ( $upload['size'] ?? 0 ) > LocationFile::MAX_BYTES ) {
			// Too large: let the reader refuse it by size, without reading it whole.
			return str_repeat( ' ', LocationFile::MAX_BYTES ) . 'x';
		}
		$text = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload in PHP's temporary directory, checked by is_uploaded_file().
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Prepare a location's file.
	 *
	 * @param int $location The location.
	 */
	private static function export( int $location ): null {
		$file = LocationFile::export( $location, (string) wp_date( 'Y-m-d' ) );
		$row  = Locations::find( $location );
		if ( null === $file || null === $row ) {
			return null;
		}
		$slug           = sanitize_title( (string) $row['name'] );
		self::$download = array(
			'filename' => 'waitcast-location-' . ( '' === $slug ? (string) $location : $slug ) . '.json',
			'body'     => (string) wp_json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
		return null;
	}

	/**
	 * Read an uploaded file and keep it for its confirmation.
	 *
	 * @param array<string, mixed>  $post   The post, with the file's text under {@see self::FIELD}.
	 * @param array<string, string> $errors Field => reason, by reference.
	 */
	private static function preview( array $post, array &$errors ): null {
		$body = is_string( $post[ self::FIELD ] ?? null ) ? $post[ self::FIELD ] : '';
		if ( '' === $body ) {
			$errors['import'] = __( 'Choose a location file to import.', 'waitcast' );
			return null;
		}
		$file = LocationFile::read( $body );
		if ( $file instanceof WP_Error ) {
			$errors['import'] = $file->get_error_message();
			return null;
		}
		$token = strtolower( wp_generate_password( 20, false ) );
		set_transient( self::key( $token ), $file, self::PREVIEW_TTL );
		self::$preview = self::previewOf( $token, $file, (string) ( $file['location']['name'] ?? '' ) );
		return null;
	}

	/**
	 * What the screen shows of a file waiting for its confirmation.
	 *
	 * @param string $token The preview's token.
	 * @param array  $file  The file.
	 * @phpstan-param File $file
	 * @param string $name  The name offered for the new location.
	 * @return Preview
	 */
	private static function previewOf( string $token, array $file, string $name ): array {
		return array(
			'token'     => $token,
			'name'      => $name,
			'counts'    => LocationFile::counts( $file ),
			'calendars' => LocationFile::calendars( $file ),
			'notes'     => LocationFile::notes( $file ),
		);
	}

	/**
	 * Create the location a preview showed.
	 *
	 * @param array<string, mixed>  $post   The post.
	 * @param array<string, string> $errors Field => reason, by reference.
	 */
	private static function create( array $post, array &$errors ): ?string {
		$token = is_string( $post['token'] ?? null ) ? sanitize_key( $post['token'] ) : '';
		$file  = '' === $token ? false : get_transient( self::key( $token ) );
		if ( ! is_array( $file ) ) {
			$errors['import'] = __( 'The preview is no longer kept. Choose the file again.', 'waitcast' );
			return null;
		}
		// The delete is the claim: of two posts of one preview, only the one
		// that removed it creates the location (#742).
		if ( ! delete_transient( self::key( $token ) ) ) {
			$errors['import'] = __( 'The preview is no longer kept. Choose the file again.', 'waitcast' );
			return null;
		}
		$name = LocationsPage::text( $post['name'] ?? '' );
		/**
		 * The file this class checked and stored.
		 *
		 * @var File $file
		 */
		$id = LocationFile::import( $file, $name );
		if ( $id instanceof WP_Error ) {
			$errors['import'] = $id->get_error_message();
			// The preview stays, so the name can be changed and sent again.
			set_transient( self::key( $token ), $file, self::PREVIEW_TTL );
			self::$preview = self::previewOf( $token, $file, $name );
			return null;
		}
		return LocationsPage::url( $id, LocationsPage::TAB_GENERAL, array( 'done' => 'imported' ) );
	}

	/**
	 * A preview's transient key: the user's, so one cannot confirm another's.
	 *
	 * @param string $token The preview's token.
	 */
	private static function key( string $token ): string {
		return self::TRANSIENT . get_current_user_id() . '_' . $token;
	}
}
