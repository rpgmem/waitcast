<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Capture;
use WaitCast\Content\Media;
use WaitCast\Content\PagePreview;
use WaitCast\Content\Schedule;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A page's card picture (#154): a Media Library image chosen for the card,
 * or a frame the manager's browser captured and the site kept, in place of
 * the picture the page offers.
 *
 * @covers \WaitCast\Content\Capture
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Rest\ContentController
 */
final class CardPictureTest extends WP_UnitTestCase {

	private const PAGE = 'https://news.test/story/';

	private const TODAY = '2026-12-07';

	private int $location;

	private int $image;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( PagePreview::OPTION );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->image    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_set_current_user( 0 );
	}

	private static function jpeg( int $width = 320, int $height = 180 ): string {
		$image = imagecreatetruecolor( $width, $height );
		ob_start();
		imagejpeg( $image );
		return (string) ob_get_clean();
	}

	private static function png(): string {
		$image = imagecreatetruecolor( 40, 20 );
		ob_start();
		imagepng( $image );
		return (string) ob_get_clean();
	}

	/**
	 * A page item.
	 *
	 * @param array<string, mixed> $extra More columns.
	 */
	private function page( array $extra = array() ): int|WP_Error {
		return ContentItems::insert(
			array_merge(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_PAGE,
					'url'         => self::PAGE,
				),
				$extra
			)
		);
	}

	private function manager(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	private function capture( string $body, string $type, string $page = self::PAGE ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content/capture' );
		$request->set_query_params( array( 'page' => $page ) );
		$request->set_header( 'Content-Type', $type );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	/**
	 * Mark the item's page as refusing the frame, so it plays as a card.
	 */
	private function refused( int $id ): void {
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
	}

	public function test_only_a_page_takes_a_card_picture_and_only_an_image_of_the_kinds_a_panel_plays(): void {
		self::assertIsInt( $this->page( array( 'card_image' => $this->image ) ) );
		self::assertIsInt( $this->page( array( 'card_image' => null ) ) );

		$image = ContentItems::insert(
			array(
				'location_id'   => $this->location,
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $this->image,
				'card_image'    => $this->image,
			)
		);
		self::assertInstanceOf( WP_Error::class, $image );
		self::assertSame( 'card_image', $image->get_error_data()['column'] ?? '' );

		$text    = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		$refused = $this->page( array( 'card_image' => $text ) );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'card_image', $refused->get_error_data()['column'] ?? '' );
	}

	public function test_the_chosen_picture_draws_the_card_until_it_is_gone(): void {
		$id = (int) $this->page( array( 'card_image' => $this->image ) );
		$this->refused( $id );

		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertSame( ContentItems::KIND_POST, $entry['kind'] );
		$urls = array_column( Media::sources( $this->image ), 'url' );
		self::assertContains( $entry['url'], $urls, 'The card draws the chosen picture.' );

		wp_delete_attachment( $this->image, true );
		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertNotContains( $entry['url'], $urls, 'A deleted picture leaves the page\'s own, or WaitCast\'s.' );
	}

	public function test_the_rules_save_a_picture_and_an_empty_one_goes_back_to_the_page_s(): void {
		$this->manager();
		$id = (int) $this->page();

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content/' . $id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'card_image' => $this->image ) ) );
		self::assertSame( 200, rest_do_request( $request )->get_status() );
		self::assertSame( $this->image, (int) ContentItems::find( $id )['card_image'] );

		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_query_params( array( 'location_id' => $this->location ) );
		$items = rest_do_request( $request )->get_data()['items'];
		self::assertSame( wp_get_attachment_image_url( $this->image, 'medium' ), $items[0]['card_image_url'] );

		foreach ( array( 0, '', '0' ) as $empty ) {
			$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content/' . $id );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'card_image' => $empty ) ) );
			self::assertSame( 200, rest_do_request( $request )->get_status() );
			self::assertNull( ContentItems::find( $id )['card_image'], var_export( $empty, true ) );
		}
	}

	public function test_a_capture_is_kept_in_the_media_library_named_by_its_site(): void {
		$this->manager();
		$response = $this->capture( self::jpeg(), 'image/jpeg' );
		self::assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		self::assertSame( 'image/jpeg', get_post_mime_type( $data['id'] ) );
		self::assertSame( 'Capture of news.test', get_the_title( $data['id'] ) );
		self::assertSame( wp_get_attachment_image_url( $data['id'], 'medium' ), $data['url'] );

		$png = Capture::save( self::png(), 'image/png; charset=binary', '' );
		self::assertIsInt( $png );
		self::assertSame( 'Page capture', get_the_title( $png ) );
	}

	public function test_a_capture_that_is_not_what_it_claims_is_refused(): void {
		$this->manager();
		self::assertSame( 400, $this->capture( self::jpeg(), 'image/gif' )->get_status(), 'A type a panel does not play.' );
		self::assertSame( 400, $this->capture( self::png(), 'image/jpeg' )->get_status(), 'A body of another type.' );
		self::assertSame( 400, $this->capture( 'not an image', 'image/jpeg' )->get_status() );
		self::assertSame( 400, $this->capture( '', 'image/jpeg' )->get_status() );

		$large = Capture::save( str_repeat( 'x', PagePreview::IMAGE_BYTES + 1 ), 'image/jpeg', self::PAGE );
		self::assertInstanceOf( WP_Error::class, $large );
		self::assertSame( 400, $large->get_error_data()['status'] );
		self::assertSame( 0, count( get_posts( array( 'post_type' => 'attachment', 'post_mime_type' => 'image/png', 'fields' => 'ids' ) ) ), 'Nothing refused was kept.' );
	}

	public function test_only_a_content_manager_captures(): void {
		self::assertSame( 401, $this->capture( self::jpeg(), 'image/jpeg' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 403, $this->capture( self::jpeg(), 'image/jpeg' )->get_status() );
	}
}
