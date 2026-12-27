<?php
/**
 * Media sources, tracks, sizes and codecs at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Media;
use WP_Error;
use WP_UnitTestCase;

/**
 * What the media helpers (#898) rely on: an image without its file or its
 * size has no sources, a track's 200 characters are counted as characters,
 * a file that is gone weighs nothing, and the codec read takes WordPress's
 * name first and leaves no filter behind.
 *
 * @covers \WaitCast\Content\Media
 */
final class MediaRulesTest extends WP_UnitTestCase {

	/**
	 * An image attachment with metadata and no file.
	 *
	 * @param array<string, mixed> $meta The metadata.
	 */
	private function image( array $meta ): int {
		$id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $id, $meta );
		return $id;
	}

	/**
	 * A size WordPress made.
	 *
	 * @return array<string, mixed>
	 */
	private static function size(): array {
		return array(
			'file'      => 'photo-50x50.jpg',
			'width'     => 50,
			'height'    => 50,
			'filesize'  => 100,
			'mime-type' => 'image/jpeg',
		);
	}

	public function test_an_image_without_its_file_or_its_size_has_no_sources(): void {
		$whole = array(
			'width'    => 100,
			'height'   => 100,
			'filesize' => 100,
			'sizes'    => array( 'thumb' => self::size() ),
		);
		self::assertNotSame( array(), Media::sources( $this->image( $whole ) ), 'The control: a whole image has sources.' );

		add_filter( 'get_attached_file', '__return_false' );
		self::assertSame( array(), Media::sources( $this->image( $whole ) ), 'No file.' );
		remove_filter( 'get_attached_file', '__return_false' );

		self::assertSame( array(), Media::sources( $this->image( array_diff_key( $whole, array( 'width' => 0 ) ) ) ), 'No width.' );
		self::assertSame( array(), Media::sources( $this->image( array( 'sizes' => $whole['sizes'] ) ) ), 'Neither width nor height.' );
	}

	public function test_a_track_counts_characters_up_to_two_hundred(): void {
		self::assertIsArray( Media::cleanTrack( str_repeat( 'ç', Media::TRACK_MAX ), '', '' ) );
		$long = Media::cleanTrack( str_repeat( 'ç', Media::TRACK_MAX + 1 ), '', '' );
		self::assertInstanceOf( WP_Error::class, $long );
		self::assertSame( 400, $long->get_error_data()['status'] ?? null );
	}

	public function test_a_file_that_is_gone_weighs_nothing(): void {
		$id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_attached_file( $id, '/nowhere/fake-gone.jpg' );
		self::assertSame( 0, Media::bytes( $id ) );
	}

	public function test_the_codec_takes_wordpress_name_first_and_leaves_no_filter(): void {
		$id   = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
		$name = static function ( array $meta ): array {
			$meta['codec'] = 'fake-codec';
			return $meta;
		};
		add_filter( 'wp_read_video_metadata', $name, 20 );
		$before = has_filter( 'wp_read_video_metadata' ) ? count( $GLOBALS['wp_filter']['wp_read_video_metadata']->callbacks, COUNT_RECURSIVE ) : 0;
		self::assertSame( 'fake-codec', Media::codec( $id, array() ) );
		self::assertSame( $before, count( $GLOBALS['wp_filter']['wp_read_video_metadata']->callbacks, COUNT_RECURSIVE ), 'The read leaves no filter.' );
		remove_filter( 'wp_read_video_metadata', $name, 20 );
	}
}
