<?php
/**
 * A file answer's headers.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Rest\FileResponse;
use WP_UnitTestCase;

/**
 * A file answered raw tells the browser not to sniff its type (#890).
 *
 * @covers \WaitCast\Rest\FileResponse
 */
final class FileResponseRulesTest extends WP_UnitTestCase {

	public function test_a_file_answer_forbids_sniffing(): void {
		$path = (string) wp_tempnam( 'fake-file' );
		file_put_contents( $path, 'abc' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a scratch file for the test.
		$headers = ( new FileResponse( $path, 'text/plain' ) )->get_headers();
		wp_delete_file( $path );
		self::assertSame( 'nosniff', $headers['X-Content-Type-Options'] ?? '' );
	}
}
