<?php
/**
 * The page capture at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\PageCapture;
use WaitCast\Content\PagePreview;
use WP_UnitTestCase;

/**
 * What a captured picture (#910) is refused for, each with its own reason:
 * a type that is not an image, and an image empty or too large.
 *
 * @covers \WaitCast\Content\PageCapture
 */
final class PageCaptureRulesTest extends WP_UnitTestCase {

	public function test_each_refusal_says_its_own_reason(): void {
		self::assertSame( 'A capture must be a JPG, PNG or WebP image.', PageCapture::save( 'fake-body', 'text/plain', 'https://news.example/' )->get_error_message() );
		self::assertSame( sprintf( 'A capture must be an image of at most %s.', size_format( PagePreview::IMAGE_BYTES ) ), PageCapture::save( '', 'image/png', 'https://news.example/' )->get_error_message() );
	}
}
