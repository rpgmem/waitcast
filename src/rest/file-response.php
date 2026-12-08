<?php
/**
 * A REST answer that is a file.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WP_REST_Response;

/**
 * A file the REST server sends as it is, instead of as JSON: the status and
 * the headers go out as for any answer, and {@see self::serve()}, on
 * `rest_pre_serve_request`, writes the file's bytes in place of the body.
 * A panels-only file reaches a panel this way (#255).
 */
final class FileResponse extends WP_REST_Response {

	/**
	 * The file to send.
	 *
	 * @var string
	 */
	public string $path;

	/**
	 * A file, with its type, its size and no caching on the way.
	 *
	 * @param string $path The file.
	 * @param string $type Its MIME type.
	 */
	public function __construct( string $path, string $type ) {
		parent::__construct( null, 200 );
		$this->path = $path;
		$this->header( 'Content-Type', '' === $type ? 'application/octet-stream' : $type );
		$this->header( 'Content-Length', (string) filesize( $path ) );
		$this->header( 'Cache-Control', 'no-store' );
		$this->header( 'X-Content-Type-Options', 'nosniff' );
	}

	/**
	 * Hook the sending: `rest_pre_serve_request` (10) runs after the status
	 * and headers are sent and before the body is encoded, the one place a
	 * REST answer can be written raw.
	 */
	public static function register(): void {
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve' ), 10, 2 );
	}

	/**
	 * Write the file of a file answer, and say it was served.
	 *
	 * @param bool  $served Whether something already served the answer.
	 * @param mixed $result The answer.
	 */
	public static function serve( bool $served, mixed $result ): bool {
		if ( $served || ! $result instanceof self ) {
			return $served;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a file the route already checked, without holding it in memory.
		readfile( $result->path );
		return true;
	}
}
