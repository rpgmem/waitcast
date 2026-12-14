<?php
/**
 * A card over its picture and an image's text on a gradient (#472).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\PagePreview;
use WaitCast\Content\Posts;
use WaitCast\Content\Schedule;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_Error;
use WP_UnitTestCase;

/**
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Content\Posts
 * @covers \WaitCast\Content\Schedule
 */
final class CardStyleTest extends WP_UnitTestCase {

	private const TODAY = '2026-12-07';

	private const PAGE = 'https://news.test/story/';

	private int $location;

	private int $image;

	public function set_up(): void {
		parent::set_up();
		delete_option( PagePreview::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->image    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	/**
	 * Add an item of the location.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data ): int|WP_Error {
		return ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $data ) );
	}

	/**
	 * Today's first entry.
	 *
	 * @return array<string, mixed>
	 */
	private function entry(): array {
		return Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
	}

	/**
	 * The column a refusal names.
	 *
	 * @param int|WP_Error $result An insert's result.
	 */
	private static function refused( int|WP_Error $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) ( $result->get_error_data()['column'] ?? '' );
	}

	public function test_only_a_card_lies_over_its_picture_and_the_fallback_needs_it(): void {
		$post = array(
			'kind'       => ContentItems::KIND_POST,
			'post_count' => 1,
		);
		self::assertIsInt( $this->item( $post + array( 'card_style' => ContentItems::STYLE_OVER, 'card_fallback' => ContentItems::FALLBACK_DEFAULT ) ) );
		self::assertIsInt( $this->item( array( 'kind' => ContentItems::KIND_LINK, 'url' => self::PAGE, 'caption_title' => 'Survey', 'card_style' => ContentItems::STYLE_OVER ) ) );
		self::assertIsInt( $this->item( array( 'kind' => ContentItems::KIND_PAGE, 'url' => self::PAGE, 'card_style' => ContentItems::STYLE_OVER ) ) );

		self::assertSame( 'card_style', self::refused( $this->item( array( 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image, 'card_style' => ContentItems::STYLE_OVER ) ) ) );
		self::assertSame( 'card_fallback', self::refused( $this->item( $post + array( 'card_fallback' => ContentItems::FALLBACK_DEFAULT ) ) ) );
		self::assertSame( 'card_style', self::refused( $this->item( $post + array( 'card_style' => 'under' ) ) ) );
	}

	public function test_only_an_image_lays_its_text_on_a_gradient(): void {
		self::assertIsInt( $this->item( array( 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image, 'caption_title' => 'Open', 'caption_ground' => ContentItems::GROUND_FADE ) ) );
		self::assertSame( 'image_fit', self::refused( $this->item( array( 'kind' => ContentItems::KIND_LINK, 'url' => self::PAGE, 'caption_title' => 'Survey', 'caption_ground' => ContentItems::GROUND_FADE ) ) ) );
	}

	public function test_an_image_caption_carries_its_ground(): void {
		$this->item( array( 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image, 'caption_title' => 'Open', 'caption_ground' => ContentItems::GROUND_FADE ) );
		self::assertSame( ContentItems::GROUND_FADE, $this->entry()['caption']['ground'] );
	}

	public function test_a_post_lies_over_its_own_picture_and_over_the_default_only_when_asked(): void {
		$with = self::factory()->post->create( array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		set_post_thumbnail( $with, $this->image );
		$id = (int) $this->item( array( 'kind' => ContentItems::KIND_POST, 'post_id' => $with ) );
		self::assertArrayNotHasKey( 'style', $this->entry(), 'Beside the picture is the default.' );

		ContentItems::update( $id, array( 'card_style' => ContentItems::STYLE_OVER ) );
		self::assertSame( ContentItems::STYLE_OVER, $this->entry()['style'] );

		delete_post_thumbnail( $with );
		$entry = $this->entry();
		self::assertArrayNotHasKey( 'style', $entry, 'Without its own picture the plain card stays.' );
		self::assertSame( Posts::defaultSources(), $entry['sources'], 'The card beside keeps the default image, as before.' );

		ContentItems::update( $id, array( 'card_fallback' => ContentItems::FALLBACK_DEFAULT ) );
		$entry = $this->entry();
		self::assertSame( ContentItems::STYLE_OVER, $entry['style'] );
		self::assertSame( Posts::defaultSources(), $entry['sources'] );
	}

	public function test_a_link_without_a_picture_stays_text_or_lies_over_the_default(): void {
		$id = (int) $this->item( array( 'kind' => ContentItems::KIND_LINK, 'url' => self::PAGE, 'caption_title' => 'Survey', 'card_style' => ContentItems::STYLE_OVER ) );
		$entry = $this->entry();
		self::assertArrayNotHasKey( 'style', $entry );
		self::assertArrayNotHasKey( 'sources', $entry, 'The plain card has no picture.' );
		self::assertSame( '', $entry['url'] );

		ContentItems::update( $id, array( 'card_fallback' => ContentItems::FALLBACK_DEFAULT ) );
		$entry = $this->entry();
		self::assertSame( ContentItems::STYLE_OVER, $entry['style'] );
		self::assertSame( Posts::defaultSources(), $entry['sources'] );
		self::assertSame( end( $entry['sources'] )['url'], $entry['url'] );

		ContentItems::update( $id, array( 'card_image' => $this->image, 'card_fallback' => ContentItems::FALLBACK_PLAIN ) );
		self::assertSame( ContentItems::STYLE_OVER, $this->entry()['style'], 'Its own picture is drawn over.' );
	}

	public function test_a_page_card_without_a_picture_follows_the_fallback(): void {
		$id = (int) $this->item( array( 'kind' => ContentItems::KIND_PAGE, 'url' => self::PAGE, 'card_style' => ContentItems::STYLE_OVER ) );
		update_option(
			PagePreview::OPTION,
			array(
				$id => array(
					'url'         => self::PAGE,
					'checked'     => time(),
					'refused'     => true,
					'title'       => 'Story',
					'description' => '',
					'site'        => '',
					'image'       => null,
					'embed'       => '',
				),
			),
			false
		);
		$entry = $this->entry();
		self::assertSame( ContentItems::KIND_POST, $entry['kind'] );
		self::assertArrayNotHasKey( 'style', $entry );
		self::assertSame( Posts::defaultSources(), $entry['sources'], 'The card beside still shows the default image.' );

		ContentItems::update( $id, array( 'card_fallback' => ContentItems::FALLBACK_DEFAULT ) );
		self::assertSame( ContentItems::STYLE_OVER, $this->entry()['style'] );

		ContentItems::update( $id, array( 'card_image' => $this->image, 'card_fallback' => ContentItems::FALLBACK_PLAIN ) );
		self::assertSame( ContentItems::STYLE_OVER, $this->entry()['style'] );
	}
}
