<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\PageCapture;
use WaitCast\Content\LocationCopy;
use WaitCast\Content\PagePreview;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Copying a location's content to other locations (#500).
 *
 * @covers \WaitCast\Content\LocationCopy
 * @covers \WaitCast\Rest\ContentController
 */
final class LocationCopyTest extends WP_UnitTestCase {

	private int $source;
	private int $target;
	private int $image;
	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		// A page is asked when it is copied; the test answers for the web.
		add_filter( 'pre_http_request', array( $this, 'web' ), 10, 3 );
		$this->source = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->target = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->image  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$pairing      = Pairing::create( 'panel', $this->source, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Answer every outgoing request with a page that refuses frames.
	 *
	 * @param false|array<string, mixed> $pre  Short-circuit.
	 * @param array<string, mixed>       $args Request arguments.
	 * @param string                     $url  The address.
	 * @return array<string, mixed>
	 */
	public function web( $pre, array $args, string $url ): array {
		unset( $pre, $args, $url );
		return array(
			'headers'  => array(
				'content-type'    => 'text/html',
				'x-frame-options' => 'DENY',
			),
			'body'     => '<html><head><title>News</title></head></html>',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Add an item to a location.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( int $location, array $data ): int {
		$id = ContentItems::insert( array_merge( array( 'location_id' => $location ), $data ) );
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * The source's items: an image narrowed to one panel with a caption and a
	 * schedule, and a page.
	 */
	private function stock(): void {
		$this->item(
			$this->source,
			array(
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $this->image,
				'position'      => 0,
				'duration'      => 12,
				'panels'        => (string) $this->panel,
				'caption_title' => 'Welcome',
				'starts_on'     => '2026-12-01',
				'weekdays'      => 62,
			)
		);
		$this->item(
			$this->source,
			array(
				'kind'     => ContentItems::KIND_PAGE,
				'url'      => 'https://news.example/',
				'position' => 1,
			)
		);
	}

	/**
	 * Send the copy route as the current user.
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	private function copy( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content/copy' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * A location's items without the columns a copy makes its own.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function shape( int $location ): array {
		return array_map(
			static fn( array $item ): array => array_diff_key( $item, array_flip( array( 'id', 'location_id', 'position', 'panels' ) ) ),
			ContentItems::forLocation( $location )
		);
	}

	public function test_add_puts_the_copies_after_what_the_target_has_on_every_panel(): void {
		$this->stock();
		$own = $this->item(
			$this->target,
			array(
				'kind'     => ContentItems::KIND_TEXT,
				'caption_title' => 'Ours',
				'caption_text'  => 'Kept',
				'position' => 4,
			)
		);

		$response = $this->copy(
			array(
				'location_id' => $this->source,
				'to'          => array( $this->target ),
			)
		);

		self::assertSame( 200, $response->get_status() );
		self::assertSame( array( array( 'location_id' => $this->target, 'items' => 2 ) ), $response->get_data()['copied'] );
		$items = ContentItems::forLocation( $this->target );
		self::assertSame( array( $own ), array( $items[0]['id'] ), 'What the target had stays first.' );
		self::assertSame( array( 5, 6 ), array( $items[1]['position'], $items[2]['position'] ) );
		self::assertSame( array( '', '' ), array( $items[1]['panels'], $items[2]['panels'] ), 'The source\'s panels do not travel.' );
		self::assertSame( $this->shape( $this->source ), array_slice( $this->shape( $this->target ), 1 ), 'Every rule and the schedule travel.' );
		self::assertSame( (string) $this->panel, ContentItems::forLocation( $this->source )[0]['panels'], 'The source is left as it was.' );
		self::assertTrue( PagePreview::get( $items[2]['id'], 'https://news.example/' )['refused'] ?? false, 'The copied page was asked.' );
	}

	public function test_replace_removes_what_the_target_had_and_keeps_a_shared_capture(): void {
		$capture = PageCapture::save( (string) file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ), 'image/jpeg', 'https://news.example/' );
		self::assertIsInt( $capture );
		$this->item(
			$this->source,
			array(
				'kind'       => ContentItems::KIND_PAGE,
				'url'        => 'https://news.example/',
				'card_image' => $capture,
			)
		);
		self::assertIsArray( LocationCopy::copy( $this->source, array( $this->target ), LocationCopy::MODE_ADD, false ) );
		$first = ContentItems::forLocation( $this->target )[0]['id'];

		$response = $this->copy(
			array(
				'location_id' => $this->source,
				'to'          => array( $this->target ),
				'mode'        => LocationCopy::MODE_REPLACE,
			)
		);

		self::assertSame( 200, $response->get_status() );
		$items = ContentItems::forLocation( $this->target );
		self::assertCount( 1, $items );
		self::assertNotSame( $first, $items[0]['id'], 'The earlier copy was removed.' );
		self::assertSame( 0, $items[0]['position'] );
		self::assertNotNull( get_post( $capture ), 'The capture the copies still show is kept.' );
		self::assertNull( PagePreview::get( $first, 'https://news.example/' ), 'The removed item\'s preview is forgotten.' );
	}

	public function test_a_refused_copy_leaves_the_target_as_it_was(): void {
		$capture = PageCapture::save( (string) file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ), 'image/jpeg', 'https://news.example/' );
		self::assertIsInt( $capture );
		$this->item(
			$this->source,
			array(
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $this->image,
				'position'      => 0,
			)
		);
		$this->item(
			$this->source,
			array(
				'kind'       => ContentItems::KIND_PAGE,
				'url'        => 'https://news.example/',
				'card_image' => $capture,
				'position'   => 1,
			)
		);
		$own = $this->item(
			$this->target,
			array(
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'Ours',
				'caption_text'  => 'Kept',
			)
		);
		// The second item can no longer be saved: its card's file is gone.
		wp_delete_attachment( $capture, true );

		$done = LocationCopy::copy( $this->source, array( $this->target ), LocationCopy::MODE_REPLACE, false );

		self::assertInstanceOf( WP_Error::class, $done );
		self::assertSame( array( $own ), array_column( ContentItems::forLocation( $this->target ), 'id' ) );
	}

	public function test_the_play_orders_travel_only_when_asked(): void {
		$this->stock();
		Locations::update(
			$this->source,
			array(
				'play_order'  => Locations::ORDER_RANDOM,
				'music_order' => Locations::ORDER_RANDOM,
			)
		);

		LocationCopy::copy( $this->source, array( $this->target ), LocationCopy::MODE_ADD, false );
		self::assertSame( Locations::ORDER_SEQUENTIAL, Locations::find( $this->target )['play_order'] );

		$response = $this->copy(
			array(
				'location_id' => $this->source,
				'to'          => array( $this->target ),
				'orders'      => true,
			)
		);
		self::assertSame( 200, $response->get_status() );
		$target = Locations::find( $this->target );
		self::assertSame( Locations::ORDER_RANDOM, $target['play_order'] );
		self::assertSame( Locations::ORDER_RANDOM, $target['music_order'] );
	}

	public function test_a_copy_is_refused_without_a_source_a_target_or_anything_to_copy(): void {
		$none = (int) Locations::insert( array( 'name' => 'Empty' ) );
		$this->stock();
		$cases = array(
			'unknown source'   => array( array( 'location_id' => 999999, 'to' => array( $this->target ) ), 404 ),
			'no target'        => array( array( 'location_id' => $this->source, 'to' => array() ), 400 ),
			'itself'           => array( array( 'location_id' => $this->source, 'to' => array( $this->target, $this->source ) ), 400 ),
			'unknown target'   => array( array( 'location_id' => $this->source, 'to' => array( 999999 ) ), 404 ),
			'nothing to copy'  => array( array( 'location_id' => $none, 'to' => array( $this->target ) ), 400 ),
			'an unknown mode'  => array( array( 'location_id' => $this->source, 'to' => array( $this->target ), 'mode' => 'merge' ), 400 ),
		);
		foreach ( $cases as $case => [ $body, $status ] ) {
			self::assertSame( $status, $this->copy( $body )->get_status(), $case );
		}
		self::assertSame( array(), ContentItems::forLocation( $this->target ), 'A refused copy wrote nothing.' );
		self::assertInstanceOf( WP_Error::class, LocationCopy::copy( $this->source, array( $this->target ), 'merge', false ) );
	}

	public function test_only_a_content_manager_copies(): void {
		$this->stock();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );

		$response = $this->copy(
			array(
				'location_id' => $this->source,
				'to'          => array( $this->target ),
			)
		);

		self::assertSame( 403, $response->get_status() );
		self::assertSame( array(), ContentItems::forLocation( $this->target ) );
	}
}
