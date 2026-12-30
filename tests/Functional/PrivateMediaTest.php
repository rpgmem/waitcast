<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\OverviewPage;
use WaitCast\Content\PrivateMedia;
use WaitCast\Content\Schedule;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FileResponse;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Files that reach the panels without being public on the internet (#255):
 * the folder and its deny rule, the mark, the listings that hide the files,
 * the manifest that points at the route, the route that serves them to a
 * panel that plays them, and the measure of the folder's protection.
 *
 * @covers \WaitCast\Content\PrivateMedia
 * @covers \WaitCast\Rest\FileResponse
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Admin\OverviewPage
 */
final class PrivateMediaTest extends WP_UnitTestCase {

	private int $location;
	private int $panel;
	private string $token;
	private int $manager;
	private int $visitor;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location               = (int) Locations::insert( array( 'name' => 'Reception' ) );
		[ $this->panel, $this->token ] = $this->pair( Devices::KIND_PANEL, $this->location );
		$this->manager                = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->visitor                = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	public function tear_down(): void {
		PrivateMedia::undivert();
		unset( $_POST[ PrivateMedia::PARAM ], $_REQUEST['query'] );
		delete_option( PrivateMedia::CHECK_OPTION );
		parent::tear_down();
	}

	/**
	 * Pair a device.
	 *
	 * @return array{0: int, 1: string} Id and token.
	 */
	private function pair( string $kind, int $location ): array {
		$pairing = Pairing::create( $kind, $location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return array( (int) $claim['device']['id'], $claim['token'] );
	}

	/**
	 * Upload a picture into the folder, as an upload that asked for it does.
	 */
	private function protectedImage(): int {
		PrivateMedia::divert();
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		return $id;
	}

	/**
	 * An image item at the location.
	 */
	private function item( int $attachment, int $location = 0 ): int {
		$id = ContentItems::insert(
			array(
				'location_id'   => 0 === $location ? $this->location : $location,
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $attachment,
			)
		);
		self::assertIsInt( $id );
		return $id;
	}

	/**
	 * Ask the route for a file as a device.
	 */
	private function media( int $item, string $file, string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel/media/' . $item );
		$request->set_query_params( array( 'file' => $file ) );
		if ( '' !== $token ) {
			$request->set_header( DeviceAuth::HEADER, $token );
		}
		return rest_do_request( $request );
	}

	/**
	 * The `file` argument of an address.
	 */
	private function fileOf( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return is_string( $query['file'] ?? null ) ? $query['file'] : '';
	}

	public function test_an_upload_into_the_folder_is_marked_and_the_folder_is_protected(): void {
		$id   = $this->protectedImage();
		$file = (string) get_attached_file( $id );

		self::assertTrue( PrivateMedia::is( $id ) );
		self::assertTrue( PrivateMedia::inFolder( $file ) );
		self::assertStringContainsString( 'Require all denied', (string) file_get_contents( PrivateMedia::path() . '/.htaccess' ) );
		self::assertFileExists( PrivateMedia::path() . '/index.php' );

		$public = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		self::assertFalse( PrivateMedia::is( $public ), 'An upload elsewhere is not marked.' );
	}

	public function test_only_an_upload_that_asks_and_may_is_sent_to_the_folder(): void {
		$file = array(
			'name'     => 'Poster.JPG',
			'tmp_name' => '/tmp/x',
		);
		self::assertSame( $file, PrivateMedia::prefilter( $file ), 'An upload that does not ask is untouched.' );

		$_POST[ PrivateMedia::PARAM ] = '1';
		wp_set_current_user( $this->visitor );
		self::assertArrayHasKey( 'error', PrivateMedia::prefilter( $file ), 'Asking without the capability is refused.' );
		self::assertFalse( has_filter( 'upload_dir', array( PrivateMedia::class, 'uploadDir' ) ) );

		wp_set_current_user( $this->manager );
		$sent = PrivateMedia::prefilter( $file );
		self::assertArrayNotHasKey( 'error', $sent );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{24}\.jpg$/', $sent['name'], 'A random name keeps the extension.' );
		self::assertSame( PrivateMedia::path(), wp_upload_dir()['path'] );
	}

	public function test_the_manifest_points_a_panels_only_file_at_the_route(): void {
		$item  = $this->item( $this->protectedImage() );
		$entry = Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) )['items'][0];

		self::assertSame( $item, $entry['id'] );
		self::assertTrue( $entry['auth'] ?? false );
		self::assertStringContainsString( 'waitcast/v1/panel/media/' . $item, rawurldecode( $entry['url'] ) );
		self::assertNotEmpty( $entry['sources'] ?? array() );
		foreach ( $entry['sources'] as $source ) {
			self::assertStringContainsString( 'waitcast/v1/panel/media/' . $item, rawurldecode( $source['url'] ) );
			self::assertNotSame( '', $this->fileOf( $source['url'] ) );
		}

		$this->item( self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' ) );
		$entries = Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) )['items'];
		self::assertCount( 2, $entries );
		self::assertArrayNotHasKey( 'auth', $entries[1], 'A public file keeps its own address.' );
		self::assertStringNotContainsString( 'panel/media', $entries[1]['url'] );
	}

	public function test_the_route_serves_a_file_the_panel_plays_and_nothing_else(): void {
		$attachment = $this->protectedImage();
		$item       = $this->item( $attachment );
		$entry      = Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) )['items'][0];

		foreach ( array_merge( array( $entry['url'] ), array_column( $entry['sources'], 'url' ) ) as $url ) {
			$response = $this->media( $item, $this->fileOf( $url ), $this->token );
			self::assertInstanceOf( FileResponse::class, $response, $url );
			self::assertSame( 200, $response->get_status() );
			self::assertTrue( PrivateMedia::inFolder( $response->path ) );
			self::assertSame( 'image/jpeg', $response->get_headers()['Content-Type'] );
			self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		}

		self::assertSame( 401, $this->media( $item, $this->fileOf( $entry['url'] ), '' )->get_status(), 'No token.' );
		self::assertSame( 404, $this->media( $item, 'other.jpg', $this->token )->get_status(), 'Another file.' );
		self::assertSame( 404, $this->media( $item, '../../wp-config.php', $this->token )->get_status(), 'A path.' );

		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		[ , $stranger ] = $this->pair( Devices::KIND_PANEL, $other );
		self::assertSame( 404, $this->media( $item, $this->fileOf( $entry['url'] ), $stranger )->get_status(), 'A panel that does not play it.' );

		[ , $issuer ] = $this->pair( Devices::KIND_ISSUER, $this->location );
		self::assertSame( 403, $this->media( $item, $this->fileOf( $entry['url'] ), $issuer )->get_status(), 'Not a panel.' );

		$public = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$open   = $this->item( $public );
		self::assertSame( 404, $this->media( $open, wp_basename( (string) get_attached_file( $public ) ), $this->token )->get_status(), 'A public file has its own address.' );
	}

	public function test_the_route_serves_a_paused_items_file_the_panel_keeps(): void {
		$attachment = $this->protectedImage();
		$item       = $this->item( $attachment );
		ContentItems::update( $item, array( 'paused' => 1 ) );
		$manifest = Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( array(), $manifest['items'] );
		$entry = $manifest['paused'][0];
		self::assertInstanceOf( FileResponse::class, $this->media( $item, $this->fileOf( $entry['url'] ), $this->token ), 'A paused item keeps its file on the panel (#1040).' );
	}

	public function test_the_route_serves_a_countdowns_own_picture(): void {
		$picture = $this->protectedImage();
		$item    = ContentItems::insert(
			array(
				'location_id'  => $this->location,
				'kind'         => ContentItems::KIND_COUNTDOWN,
				'caption_title' => 'Enrolment',
				'countdown_at' => wp_date( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
				'card_image'   => $picture,
			)
		);
		self::assertIsInt( $item );

		$response = $this->media( $item, wp_basename( (string) get_attached_file( $picture ) ), $this->token );

		self::assertInstanceOf( FileResponse::class, $response, 'A countdown has no file but its picture, which the panel downloads from its column.' );
		self::assertSame( 200, $response->get_status() );
	}

	public function test_a_file_answer_writes_the_file(): void {
		$path     = (string) get_attached_file( $this->protectedImage() );
		$response = new FileResponse( $path, 'image/jpeg' );

		self::assertSame( (string) filesize( $path ), $response->get_headers()['Content-Length'] );
		self::assertTrue( FileResponse::serve( true, $response ), 'Already served stays served.' );
		self::assertFalse( FileResponse::serve( false, new WP_REST_Response( array() ) ), 'Another answer is left to the server.' );

		ob_start();
		$served = FileResponse::serve( false, $response );
		$body   = (string) ob_get_clean();
		self::assertTrue( $served );
		self::assertSame( (string) file_get_contents( $path ), $body );
	}

	public function test_the_listings_hide_panels_only_files_from_anyone_who_cannot_manage_content(): void {
		$hidden = $this->protectedImage();
		$query  = array( 'post_type' => 'attachment' );

		wp_set_current_user( $this->visitor );
		self::assertSame( 'NOT EXISTS', PrivateMedia::restQuery( $query )['meta_query'][0]['compare'] );
		$_REQUEST['query'] = array( 'waitcast_visibility' => 'panels' );
		self::assertSame( 'NOT EXISTS', PrivateMedia::modalQuery( $query )['meta_query'][0]['compare'], 'The filter does not widen it.' );
		$answer = PrivateMedia::restItem( new WP_REST_Response( array( 'id' => $hidden ) ), get_post( $hidden ) );
		self::assertSame( 404, $answer->get_status() );

		wp_set_current_user( $this->manager );
		self::assertSame( $query, PrivateMedia::restQuery( $query ) );
		self::assertSame( 'EXISTS', PrivateMedia::modalQuery( $query )['meta_query'][0]['compare'] );
		$_REQUEST['query'] = array( 'waitcast_visibility' => 'public' );
		self::assertSame( 'NOT EXISTS', PrivateMedia::modalQuery( $query )['meta_query'][0]['compare'] );
		$_REQUEST['query'] = array();
		self::assertSame( $query, PrivateMedia::modalQuery( $query ), 'All.' );
		self::assertSame( 200, PrivateMedia::restItem( new WP_REST_Response( array( 'id' => $hidden ) ), get_post( $hidden ) )->get_status() );

		$posts = get_posts( PrivateMedia::narrow( $query + array( 'post_status' => 'inherit', 'fields' => 'ids', 'numberposts' => -1 ), 'public' ) );
		self::assertNotContains( $hidden, $posts, 'The narrowed query leaves it out.' );
	}

	public function test_the_attachment_page_is_a_404_to_a_visitor(): void {
		$hidden = $this->protectedImage();
		$this->go_to( (string) get_attachment_link( $hidden ) );
		self::assertTrue( is_attachment() );

		PrivateMedia::attachmentPage();
		self::assertTrue( is_404() );
	}

	/**
	 * Answer the probe's request with a status, echoing the probe's word when
	 * the server would serve the file.
	 *
	 * @param int|WP_Error $answer A status, or a failure.
	 */
	private function answer( int|WP_Error $answer ): void {
		add_filter(
			'pre_http_request',
			static function () use ( $answer ) {
				if ( $answer instanceof WP_Error ) {
					return $answer;
				}
				$body = 200 === $answer ? (string) file_get_contents( PrivateMedia::path() . '/' . PrivateMedia::PROBE ) : 'Forbidden';
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array( 'code' => $answer, 'message' => '' ),
					'cookies'  => array(),
				);
			}
		);
	}

	public function test_the_measure_says_whether_the_internet_reaches_the_folder(): void {
		self::assertSame( PrivateMedia::UNKNOWN, PrivateMedia::state(), 'Before the first measure.' );

		$this->answer( 403 );
		self::assertSame( PrivateMedia::PROTECTED, PrivateMedia::check( 1000 ) );
		self::assertFileDoesNotExist( PrivateMedia::path() . '/' . PrivateMedia::PROBE, 'The probe is removed.' );
		remove_all_filters( 'pre_http_request' );

		$this->answer( 200 );
		self::assertSame( PrivateMedia::EXPOSED, PrivateMedia::check( 2000 ) );
		self::assertSame( array( 'state' => PrivateMedia::EXPOSED, 'at' => 2000 ), get_option( PrivateMedia::CHECK_OPTION ) );
		remove_all_filters( 'pre_http_request' );

		$this->answer( new WP_Error( 'http_request_failed', 'down' ) );
		self::assertSame( PrivateMedia::UNKNOWN, PrivateMedia::check( 3000 ) );
	}

	public function test_a_measure_holds_until_it_is_due_or_a_file_arrives(): void {
		PrivateMedia::protect( PrivateMedia::path() );
		$this->answer( 200 );
		PrivateMedia::refresh( 5000 );
		self::assertSame( 5000, PrivateMedia::lastCheck()['at'] ?? null );

		PrivateMedia::refresh( 5000 + PrivateMedia::CHECK_EVERY - 1 );
		self::assertSame( 5000, PrivateMedia::lastCheck()['at'] ?? null, 'Not yet due.' );

		$this->protectedImage();
		self::assertSame( 0, PrivateMedia::lastCheck()['at'] ?? null, 'A new file makes it due.' );
		self::assertSame( PrivateMedia::EXPOSED, PrivateMedia::state(), 'The last answer still stands.' );
	}

	public function test_the_overview_says_when_the_folder_is_exposed(): void {
		$line = static fn(): array => array_filter(
			OverviewPage::attention( array() ),
			static fn( array $row ): bool => str_contains( $row['text'], 'Panels-only' )
		);
		wp_set_current_user( $this->manager );
		self::assertSame( array(), $line() );

		update_option( PrivateMedia::CHECK_OPTION, array( 'state' => PrivateMedia::EXPOSED, 'at' => time() ), false );
		self::assertCount( 1, $line() );

		wp_set_current_user( $this->visitor );
		self::assertSame( array(), $line(), 'Only for who manages content.' );
	}
}
