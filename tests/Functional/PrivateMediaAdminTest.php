<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\MediaModal;
use WaitCast\Content\PrivateMedia;
use WaitCast\Icons;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FileResponse;
use WaitCast\Tests\Support\AssetQueues;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What a manager sees of panels-only files (#255): the authenticated
 * preview, the media modal's view of a file, the modal's script and its
 * lock, the content list's flag and "Make panels only".
 *
 * @covers \WaitCast\Content\PrivateMedia
 * @covers \WaitCast\Admin\MediaModal
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Icons
 */
final class PrivateMediaAdminTest extends WP_UnitTestCase {

	private int $location;
	private int $manager;
	private int $author;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->manager  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $this->author )->add_role( Roles::MANAGER );
		delete_option( PrivateMedia::CHECK_OPTION );
		// WordPress keeps its asset queue across tests, and a test that
		// enqueues the media modal for an administrator leaves the modal's
		// script queued, so each test starts from an empty one (#1028).
		AssetQueues::reset();
	}

	public function tear_down(): void {
		PrivateMedia::undivert();
		delete_option( PrivateMedia::CHECK_OPTION );
		wp_dequeue_script( 'waitcast-admin-media-private' );
		wp_dequeue_style( 'waitcast-admin-media-private' );
		parent::tear_down();
	}

	/**
	 * Upload a picture, into the folder when asked.
	 */
	private function image( bool $private ): int {
		if ( $private ) {
			PrivateMedia::divert();
		}
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		return $id;
	}

	/**
	 * A REST request as the current user.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 */
	private function call( string $method, string $path, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $path );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	/**
	 * The query arguments of an address.
	 *
	 * @return array<string, mixed>
	 */
	private function queryOf( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	public function test_the_preview_serves_a_panels_only_file_to_a_manager_only(): void {
		$id   = $this->image( true );
		$name = wp_basename( (string) get_attached_file( $id ) );

		wp_set_current_user( $this->manager );
		$served = $this->call( 'GET', '/content/media/' . $id, array( 'file' => $name ) );
		self::assertInstanceOf( FileResponse::class, $served );
		self::assertSame( 'image/jpeg', $served->get_headers()['Content-Type'] );

		self::assertSame( 404, $this->call( 'GET', '/content/media/' . $id, array( 'file' => 'other.jpg' ) )->get_status() );
		$public = $this->image( false );
		self::assertSame( 404, $this->call( 'GET', '/content/media/' . $public, array( 'file' => wp_basename( (string) get_attached_file( $public ) ) ) )->get_status(), 'A public file has its own address.' );

		wp_set_current_user( 0 );
		self::assertContains( $this->call( 'GET', '/content/media/' . $id, array( 'file' => $name ) )->get_status(), array( 401, 403 ) );
	}

	public function test_the_preview_address_carries_the_file_and_the_rest_nonce(): void {
		wp_set_current_user( $this->manager );
		$url   = PrivateMedia::preview( 7, 'https://example.org/wp-content/uploads/waitcast-private/a%20b.jpg' );
		$query = $this->queryOf( $url );
		self::assertStringContainsString( '/waitcast/v1/content/media/7', rawurldecode( $url ) );
		self::assertSame( 'a b.jpg', rawurldecode( (string) $query['file'] ) );
		self::assertSame( 1, wp_verify_nonce( (string) $query['_wpnonce'], 'wp_rest' ) );
	}

	public function test_an_image_address_goes_through_the_preview_only_when_panels_only(): void {
		wp_set_current_user( $this->manager );
		$private = $this->image( true );
		$public  = $this->image( false );
		self::assertStringContainsString( '/content/media/' . $private, rawurldecode( PrivateMedia::image( $private, 'medium' ) ) );
		self::assertSame( (string) wp_get_attachment_image_url( $public, 'medium' ), PrivateMedia::image( $public, 'medium' ) );
		self::assertSame( '', PrivateMedia::image( 0, 'medium' ) );
	}

	public function test_the_modal_marks_a_panels_only_file_and_points_it_at_the_preview(): void {
		wp_set_current_user( $this->manager );
		$private = wp_prepare_attachment_for_js( $this->image( true ) );
		self::assertIsArray( $private );
		self::assertTrue( $private['waitcastPanelsOnly'] );
		self::assertStringContainsString( '/content/media/', rawurldecode( (string) $private['url'] ) );
		self::assertNotEmpty( $private['sizes'] );
		foreach ( $private['sizes'] as $size ) {
			self::assertStringContainsString( '/content/media/', rawurldecode( (string) $size['url'] ) );
		}

		$public = wp_prepare_attachment_for_js( $this->image( false ) );
		self::assertIsArray( $public );
		self::assertArrayNotHasKey( 'waitcastPanelsOnly', $public );
		self::assertStringNotContainsString( '/content/media/', rawurldecode( (string) $public['url'] ) );
	}

	public function test_the_modal_leaves_a_file_alone_for_anyone_who_cannot_manage_content(): void {
		$id = $this->image( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$seen = wp_prepare_attachment_for_js( $id );
		self::assertIsArray( $seen );
		self::assertArrayNotHasKey( 'waitcastPanelsOnly', $seen );
	}

	public function test_make_panels_only_moves_every_file_and_marks_the_attachment(): void {
		wp_set_current_user( $this->manager );
		$id       = $this->image( false );
		$old      = (string) get_attached_file( $id );
		$meta     = wp_get_attachment_metadata( $id );
		$old_size = dirname( $old ) . '/' . $meta['sizes']['medium']['file'];
		self::assertFileExists( $old_size );

		$answer = $this->call( 'POST', '/content/media/' . $id . '/protect' );
		self::assertSame( 200, $answer->get_status() );

		$new = (string) get_attached_file( $id );
		self::assertTrue( PrivateMedia::inFolder( $new ) );
		self::assertTrue( PrivateMedia::is( $id ) );
		self::assertFileExists( $new );
		self::assertFileDoesNotExist( $old, 'The old address stops working.' );
		self::assertFileDoesNotExist( $old_size );
		self::assertNotSame( wp_basename( $old ), wp_basename( $new ), 'The name is random.' );

		$moved = wp_get_attachment_metadata( $id );
		self::assertSame( PrivateMedia::FOLDER . '/' . wp_basename( $new ), $moved['file'] );
		self::assertFileExists( dirname( $new ) . '/' . $moved['sizes']['medium']['file'] );
		self::assertNotNull( PrivateMedia::file( $id, $moved['sizes']['medium']['file'] ), 'The route serves the moved version.' );

		$again = $this->call( 'POST', '/content/media/' . $id . '/protect' );
		self::assertSame( 409, $again->get_status() );
	}

	public function test_make_public_moves_every_file_back_under_the_title(): void {
		wp_set_current_user( $this->manager );
		$id = $this->image( true );
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Spring Fair',
			)
		);
		$old      = (string) get_attached_file( $id );
		$meta     = wp_get_attachment_metadata( $id );
		$old_size = dirname( $old ) . '/' . $meta['sizes']['medium']['file'];
		self::assertTrue( PrivateMedia::inFolder( $old ) );

		$answer = $this->call( 'POST', '/content/media/' . $id . '/release' );
		self::assertSame( 200, $answer->get_status() );

		$new = (string) get_attached_file( $id );
		self::assertFalse( PrivateMedia::is( $id ), 'The mark goes (#1041).' );
		self::assertFalse( PrivateMedia::inFolder( $new ) );
		self::assertSame( wp_normalize_path( (string) wp_upload_dir()['path'] ), wp_normalize_path( dirname( $new ) ), 'Into this month\'s folder.' );
		self::assertMatchesRegularExpression( '/^Spring-Fair(-\\d+)?\\.jpg$/', wp_basename( $new ), 'Named after the title, numbered beside a file of that name.' );
		self::assertFileExists( $new );
		self::assertFileDoesNotExist( $old, 'The panels-only address stops working.' );
		self::assertFileDoesNotExist( $old_size );

		$moved = wp_get_attachment_metadata( $id );
		self::assertSame( _wp_relative_upload_path( $new ), $moved['file'] );
		self::assertStringStartsWith( 'Spring-Fair-', $moved['sizes']['medium']['file'] );
		self::assertFileExists( dirname( $new ) . '/' . $moved['sizes']['medium']['file'] );
		self::assertSame( wp_upload_dir()['url'] . '/' . wp_basename( $new ), wp_get_attachment_url( $id ), 'It has a public address again.' );

		self::assertSame( 409, $this->call( 'POST', '/content/media/' . $id . '/release' )->get_status(), 'Already public.' );
		self::assertSame( 200, $this->call( 'POST', '/content/media/' . $id . '/protect' )->get_status(), 'And back again.' );
		self::assertTrue( PrivateMedia::is( $id ) );
	}

	public function test_make_public_needs_the_right_to_edit_the_file(): void {
		$other = $this->image( true );
		wp_update_post(
			array(
				'ID'          => $other,
				'post_author' => $this->manager,
			)
		);
		wp_set_current_user( $this->author );
		self::assertSame( 403, $this->call( 'POST', '/content/media/' . $other . '/release' )->get_status(), 'An author cannot edit another\'s file.' );
		self::assertTrue( PrivateMedia::is( $other ) );
		wp_set_current_user( 0 );
		self::assertContains( $this->call( 'POST', '/content/media/' . $other . '/release' )->get_status(), array( 401, 403 ) );
	}

	public function test_make_panels_only_is_refused_while_the_folder_is_exposed(): void {
		wp_set_current_user( $this->manager );
		update_option(
			PrivateMedia::CHECK_OPTION,
			array(
				'state' => PrivateMedia::EXPOSED,
				'at'    => time(),
			),
			false
		);
		$id     = $this->image( false );
		$answer = PrivateMedia::move( $id );
		self::assertWPError( $answer );
		self::assertSame( 'waitcast_private_exposed', $answer->get_error_code() );
		self::assertFalse( PrivateMedia::is( $id ) );
	}

	public function test_make_panels_only_needs_the_file_and_the_right_to_edit_it(): void {
		wp_set_current_user( $this->manager );
		$id = $this->image( false );
		wp_delete_file( (string) get_attached_file( $id ) );
		$missing = PrivateMedia::move( $id );
		self::assertWPError( $missing );
		self::assertSame( 'waitcast_no_file', $missing->get_error_code() );

		self::assertSame( 404, $this->call( 'POST', '/content/media/' . self::factory()->post->create() . '/protect' )->get_status(), 'Only an attachment.' );

		$other = $this->image( false );
		wp_update_post(
			array(
				'ID'          => $other,
				'post_author' => $this->manager,
			)
		);
		wp_set_current_user( $this->author );
		self::assertTrue( current_user_can( Roles::MANAGE_CONTENT ) );
		self::assertSame( 403, $this->call( 'POST', '/content/media/' . $other . '/protect' )->get_status(), 'An author cannot edit another\'s file.' );

		wp_set_current_user( 0 );
		self::assertContains( $this->call( 'POST', '/content/media/' . $other . '/protect' )->get_status(), array( 401, 403 ) );
	}

	public function test_the_content_list_says_whether_a_file_is_panels_only(): void {
		wp_set_current_user( $this->manager );
		$private = $this->image( true );
		$public  = $this->image( false );
		foreach ( array( $private, $public ) as $attachment ) {
			ContentItems::insert(
				array(
					'location_id'   => $this->location,
					'kind'          => ContentItems::KIND_IMAGE,
					'attachment_id' => $attachment,
				)
			);
		}
		ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/page',
			)
		);
		$items = $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_data()['items'];
		$flags = array_column( $items, 'panels_only', 'attachment_id' );
		self::assertTrue( $flags[ $private ] );
		self::assertFalse( $flags[ $public ] );
		$page = array_values( array_filter( $items, static fn ( array $item ): bool => ContentItems::KIND_PAGE === $item['kind'] ) );
		self::assertNull( $page[0]['panels_only'] );
	}

	public function test_the_modal_script_loads_for_a_manager_of_content_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		MediaModal::enqueue();
		self::assertFalse( wp_script_is( 'waitcast-admin-media-private' ) );

		wp_set_current_user( $this->manager );
		MediaModal::enqueue();
		self::assertTrue( wp_script_is( 'waitcast-admin-media-private' ) );
		self::assertTrue( wp_style_is( 'waitcast-admin-media-private' ) );
		MediaModal::register();
		self::assertSame( 10, has_action( 'wp_enqueue_media', array( MediaModal::class, 'enqueue' ) ) );
		remove_action( 'wp_enqueue_media', array( MediaModal::class, 'enqueue' ) );

		$data = MediaModal::data();
		self::assertSame( PrivateMedia::PARAM, $data['param'] );
		self::assertFalse( $data['exposed'] );
		self::assertStringContainsString( 'section=overview', $data['overview'] );
		foreach ( array( 'label', 'all', 'public', 'panels', 'toPublic', 'toPanels', 'exposed', 'overview', 'details', 'lockLabel' ) as $key ) {
			self::assertNotSame( '', $data['strings'][ $key ], $key );
		}
	}

	public function test_the_lock_is_the_registry_drawing(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin-media-private.css' );
		self::assertStringContainsString( 'mask: url("' . Icons::mask( 'lock' ) . '")', $css, 'The lock is the drawing Icons holds.' );
		self::assertSame( '', Icons::mask( 'not-an-icon' ) );
	}

	public function test_the_content_list_template_carries_the_flag_and_the_warning(): void {
		$template = (string) file_get_contents( dirname( __DIR__, 2 ) . '/templates/admin/content.php' );
		foreach ( array( 'data-wc-protect', 'data-wc-protect-ask', 'data-wc-protect-yes', 'data-wc-protect-no', 'data-wc-string="protected"', 'data-wc-release', 'data-wc-release-ask', 'data-wc-release-yes', 'data-wc-release-no', 'data-wc-string="released"' ) as $hook ) {
			self::assertStringContainsString( $hook, $template );
		}
	}
}
