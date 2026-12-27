<?php
/**
 * The content REST controller's rules, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionMethod;
use WaitCast\Access\Roles;
use WaitCast\Content\PagePreview;
use WaitCast\Content\Schedule;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\ContentController;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the content routes (#850) do at their edges: the order route's
 * location, the last place in a long list, a page's card and an item that
 * is no page, what an item says of itself, a title of one day, a ticker's
 * feeds as written, the manifest's ETag, and who may make a file panels
 * only.
 *
 * @covers \WaitCast\Rest\ContentController
 */
final class ContentControllerRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A route answered as JSON.
	 *
	 * @param array<string, mixed> $body The request's body.
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * An item of the location.
	 *
	 * @param array<string, mixed> $data The item's fields.
	 */
	private function item( array $data ): int {
		$id = ContentItems::insert( $data + array( 'location_id' => $this->location ) );
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * A private method of the controller, called.
	 *
	 * @param mixed ...$args Its arguments.
	 */
	private static function private( string $name, mixed ...$args ): mixed {
		return ( new ReflectionMethod( ContentController::class, $name ) )->invoke( null, ...$args );
	}

	public function test_the_order_route_needs_its_location(): void {
		self::assertSame( 400, $this->call( 'POST', '/content/order', array( 'ids' => array() ) )->get_status() );
	}

	public function test_a_new_item_after_the_last_place_keeps_the_last_place(): void {
		$this->item(
			array(
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'Last',
				'position'      => 65535,
			)
		);
		$response = $this->call(
			'POST',
			'/content',
			array(
				'location_id'   => $this->location,
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'After',
			)
		);
		self::assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		self::assertSame( 65535, (int) ContentItems::find( (int) $response->get_data()['id'] )['position'] );
	}

	public function test_a_page_that_refuses_frames_plays_its_card_and_one_that_does_not_plays_itself(): void {
		$deny = true;
		add_filter(
			'pre_http_request',
			static function () use ( &$deny ): array {
				return array(
					'headers'  => $deny ? array( 'x-frame-options' => 'DENY' ) : array(),
					'body'     => '<html><head><title>News</title></head></html>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);
		$page = array(
			'id'   => 41,
			'kind' => ContentItems::KIND_PAGE,
			'url'  => 'https://news.example.org/',
		);

		$refused = self::private( 'framing', $page );
		self::assertSame( array( 'refused', true, false ), array( $refused['framing'], $refused['card'], $refused['embed'] ) );

		$deny  = false;
		$shown = self::private( 'framing', $page );
		self::assertSame( array( '', false, false ), array( $shown['framing'], $shown['card'], $shown['embed'] ) );
	}

	public function test_an_item_that_is_no_page_forgets_its_preview_and_asks_nothing(): void {
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array(),
				'body'     => '<html></html>',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			)
		);
		PagePreview::refresh( 42, 'https://news.example.org/' );
		self::assertNotNull( PagePreview::get( 42, 'https://news.example.org/' ) );

		$item = self::private(
			'framing',
			array(
				'id'   => 42,
				'kind' => ContentItems::KIND_TEXT,
				'url'  => '',
			)
		);
		self::assertSame( '', $item['framing'] );
		self::assertArrayNotHasKey( 'card', $item );
		self::assertNull( PagePreview::get( 42, 'https://news.example.org/' ) );
	}

	public function test_a_picture_says_neither_card_embed_nor_track(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$id    = $this->item(
			array(
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $image,
			)
		);
		$shown = self::private( 'describe', ContentItems::find( $id ) );
		self::assertFalse( $shown['card'] );
		self::assertFalse( $shown['embed'] );
		self::assertArrayNotHasKey( 'track_title', $shown );
		self::assertSame( 'image/jpeg', $shown['mime'] );
	}

	public function test_a_page_that_refused_frames_is_listed_as_its_card(): void {
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array( 'x-frame-options' => 'DENY' ),
				'body'     => '<html><head><title>News</title></head></html>',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			)
		);
		$id = $this->item(
			array(
				'kind' => ContentItems::KIND_PAGE,
				'url'  => 'https://news.example.org/',
			)
		);
		PagePreview::refresh( $id, 'https://news.example.org/' );
		$shown = self::private( 'describe', ContentItems::find( $id ) );
		self::assertTrue( $shown['card'] );
		self::assertFalse( $shown['embed'] );
	}

	public function test_a_list_of_one_day_says_so(): void {
		$id   = $this->item(
			array(
				'kind'       => ContentItems::KIND_POST,
				'post_count' => 3,
				'post_days'  => 1,
			)
		);
		$item = ContentItems::find( $id );
		self::assertSame( 'The latest 3 posts, of the last 1 day', self::private( 'postsTitle', $item ) );
	}

	public function test_a_ticker_s_feeds_are_written_as_typed(): void {
		self::assertSame(
			'[{"url":"https://news.example.org/feed/","name":"Notícias"}]',
			self::private(
				'feedsJson',
				array(
					array(
						'url'  => ' https://news.example.org/feed/ ',
						'name' => 'Notícias',
					),
					array( 'url' => '' ),
				)
			)
		);
	}

	public function test_the_manifest_s_etag_is_the_first_sixteen_of_its_hash(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel/content' );
		$request->set_header( DeviceAuth::HEADER, $claim['token'] );
		$response = rest_do_request( $request );
		$manifest = Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( '"' . substr( md5( (string) wp_json_encode( $manifest ) ), 0, 16 ) . '"', $response->get_headers()['ETag'] ?? null );
	}

	public function test_who_may_make_a_file_panels_only(): void {
		$post = self::factory()->post->create();
		self::assertSame( 'waitcast_not_found', ContentController::protect( self::protectRequest( $post ) )->get_error_code() );

		add_role( 'fake-uploader', 'Uploader', array( 'upload_files' => true ) );
		$uploader = self::factory()->user->create( array( 'role' => 'fake-uploader' ) );
		$own      = self::factory()->attachment->create( array( 'post_author' => $uploader ) );
		wp_set_current_user( $uploader );
		self::assertSame( 'waitcast_no_file', ContentController::protect( self::protectRequest( $own ) )->get_error_code(), 'Its uploader may.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$done  = ContentController::protect( self::protectRequest( $image ) );
		self::assertInstanceOf( WP_REST_Response::class, $done, $done instanceof WP_Error ? $done->get_error_message() : '' );
		self::assertSame( array( 'id' => $image ), $done->get_data(), 'An editor of the file may, and is told which.' );
		remove_role( 'fake-uploader' );
	}

	/**
	 * A request to make a file panels only.
	 */
	private static function protectRequest( int $id ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content/media/' . $id . '/protect' );
		$request->set_url_params( array( 'id' => $id ) );
		return $request;
	}
}
