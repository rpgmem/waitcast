<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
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
 * A location's content (#32): the format rules, the item model, the routes a
 * manager uses and the manifest a panel downloads from.
 *
 * The videos under tests/fixtures/media are real one-second files (H.264,
 * HEVC, and H.264 at 1440p), so the codec, length and size are the ones
 * WordPress reads from the file at upload, not values a test wrote.
 *
 * @covers \WaitCast\Content\Media
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Admin\ContentPage
 */
final class ContentTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;
	private int $panel;
	private string $token;
	private int $image;
	private int $video;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location               = (int) Locations::insert( array( 'name' => 'Reception' ) );
		[ $this->panel, $this->token ] = $this->pair( Devices::KIND_PANEL, $this->location );
		$this->image                  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$this->video                  = $this->upload( 'h264.mp4' );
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
	 * Upload one of the test's media files.
	 */
	private function upload( string $name ): int {
		return self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/' . $name );
	}

	/**
	 * A plain attachment of a MIME type, with a size, and no file.
	 */
	private function attachment( string $mime, int $bytes, array $meta = array() ): int {
		$id = self::factory()->attachment->create( array( 'post_mime_type' => $mime ) );
		wp_update_attachment_metadata( $id, array_merge( array( 'filesize' => $bytes ), $meta ) );
		return $id;
	}

	/**
	 * Add an item.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data ): int {
		$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $data ) );
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * Send a request as the current user.
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Ask the manifest as a panel.
	 */
	private function manifest( string $token, string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel/content' );
		$request->set_header( DeviceAuth::HEADER, $token );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_do_request( $request );
	}

	public function test_a_file_must_fit_its_kind(): void {
		self::assertTrue( Media::check( $this->image, ContentItems::KIND_IMAGE ) );
		self::assertTrue( Media::check( $this->video, ContentItems::KIND_VIDEO ) );
		self::assertTrue( Media::check( $this->attachment( 'audio/mpeg', 3 * Media::MB ), ContentItems::KIND_MUSIC ) );
		self::assertTrue( Media::check( $this->attachment( 'audio/x-m4a', 3 * Media::MB ), ContentItems::KIND_MUSIC ) );

		$refusals = array(
			'waitcast_media_missing'    => array( 999999, ContentItems::KIND_IMAGE ),
			'waitcast_media_type'       => array( $this->video, ContentItems::KIND_IMAGE ),
			'waitcast_media_size'       => array( $this->attachment( 'image/png', Media::IMAGE_UPLOAD_BYTES + 1 ), ContentItems::KIND_IMAGE ),
			'waitcast_media_versions'   => array( $this->attachment( 'image/png', Media::IMAGE_BYTES + 1 ), ContentItems::KIND_IMAGE ),
			'waitcast_media_codec'      => array( $this->upload( 'hevc.mp4' ), ContentItems::KIND_VIDEO ),
			'waitcast_media_resolution' => array( $this->upload( 'big.mp4' ), ContentItems::KIND_VIDEO ),
			'waitcast_media_length'     => array(
				$this->attachment(
					'video/mp4',
					Media::MB,
					array(
						'codec'  => 'H.264/MPEG-4 AVC',
						'length' => Media::VIDEO_SECONDS + 1,
					)
				),
				ContentItems::KIND_VIDEO,
			),
		);
		foreach ( $refusals as $code => [ $attachment, $kind ] ) {
			$error = Media::check( $attachment, $kind );
			self::assertWPError( $error, $code );
			self::assertSame( $code, $error->get_error_code() );
			self::assertSame( 400, $error->get_error_data()['status'] );
		}

		// Four minutes is the longest a video may last (#285).
		self::assertSame( 240, Media::VIDEO_SECONDS );
		self::assertTrue( Media::check( $this->attachment( 'video/mp4', Media::MB, array( 'codec' => 'H.264/MPEG-4 AVC', 'length' => 240 ) ), ContentItems::KIND_VIDEO ) );

		$hevc = Media::check( $this->upload( 'hevc.mp4' ), ContentItems::KIND_VIDEO );
		self::assertStringContainsString( 'HEVC', $hevc->get_error_message(), 'The refusal names the rule.' );
		$unknown = Media::check( $this->attachment( 'video/mp4', Media::MB ), ContentItems::KIND_VIDEO );
		self::assertSame( 'waitcast_media_codec', $unknown->get_error_code(), 'A codec nothing read is refused.' );
		self::assertSame( 'waitcast_media_missing', Media::check( $this->image, ContentItems::KIND_PAGE )->get_error_code() );
	}

	public function test_an_image_offers_its_versions_within_the_download_limit(): void {
		$meta  = wp_get_attachment_metadata( $this->image );
		$file  = wp_basename( (string) get_attached_file( $this->image ) );
		$base  = trailingslashit( dirname( (string) wp_get_attachment_url( $this->image ) ) );
		$sized = static fn( string $name, int $width, int $height, int $bytes, string $mime = 'image/jpeg' ): array => array(
			'file'      => $name,
			'width'     => $width,
			'height'    => $height,
			'mime-type' => $mime,
			'filesize'  => $bytes,
		);
		wp_update_attachment_metadata(
			$this->image,
			array(
				'width'    => 2560,
				'height'   => 1440,
				'file'     => $meta['file'],
				'filesize' => 3 * Media::MB,
				'sizes'    => array(
					'thumbnail' => $sized( 'p-150x150.jpg', 150, 150, 5000 ),
					'large'     => $sized( 'p-1024x576.jpg', 1024, 576, 300000 ),
					'medium'    => $sized( 'p-300x169.jpg', 300, 169, 20000 ),
					'1536x1536' => $sized( 'p-1536x864.jpg', 1536, 864, 900000 ),
					'2048x2048' => $sized( 'p-2048x1152.jpg', 2048, 1152, (int) ( 2.5 * Media::MB ) ),
					'odd'       => $sized( 'p-800x450.gif', 800, 450, 1000, 'image/gif' ),
					'broken'    => array( 'width' => 10 ),
				),
			)
		);

		$sources = Media::sources( $this->image );
		self::assertSame(
			array( 'p-300x169.jpg', 'p-1024x576.jpg', 'p-1536x864.jpg' ),
			array_map( static fn( array $one ): string => wp_basename( $one['url'] ), $sources ),
			'Narrowest first; no crop, nothing above the limit, no other format.'
		);
		self::assertSame( $base . 'p-1536x864.jpg', $sources[2]['url'] );
		self::assertSame( array( 1536, 864, 900000 ), array( $sources[2]['width'], $sources[2]['height'], $sources[2]['bytes'] ) );
		self::assertTrue( Media::check( $this->image, ContentItems::KIND_IMAGE ), 'The 3 MB file passes: a version fits.' );
		self::assertNotContains( $base . $file, array_column( $sources, 'url' ), 'The served file is above the limit.' );

		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$entry = Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['items'][0];
		self::assertSame( $sources, $entry['sources'] );
		self::assertSame( $base . 'p-1536x864.jpg', $entry['url'], 'The entry names the largest version.' );
		self::assertSame( 900000, $entry['bytes'] );

		self::assertSame( array(), Media::sources( 999999 ) );
		wp_update_attachment_metadata( $this->image, array( 'file' => $meta['file'] ) );
		self::assertSame( array(), Media::sources( $this->image ), 'Without its dimensions an image offers nothing.' );
	}

	public function test_a_large_upload_offers_the_scaled_file_and_the_original(): void {
		$path  = get_temp_dir() . 'waitcast-wide.jpg';
		$image = imagecreatetruecolor( 3000, 1500 );
		for ( $x = 0; $x < 3000; $x += 50 ) {
			imagefilledrectangle( $image, $x, 0, $x + 49, 1499, (int) imagecolorallocate( $image, $x % 256, 120, 200 ) );
		}
		imagejpeg( $image, $path, 80 );
		imagedestroy( $image );
		$id = self::factory()->attachment->create_upload_object( $path );
		unlink( $path );

		$names = array_map( static fn( array $one ): string => wp_basename( $one['url'] ), Media::sources( $id ) );
		self::assertContains( wp_basename( (string) get_attached_file( $id ) ), $names, 'The scaled file WordPress serves.' );
		self::assertStringContainsString( '-scaled', implode( ' ', $names ) );
		self::assertSame( wp_basename( (string) wp_get_original_image_path( $id ) ), end( $names ), 'The upload is the widest.' );
		$widths = array_column( Media::sources( $id ), 'width' );
		$sorted = $widths;
		sort( $sorted );
		self::assertSame( $sorted, $widths );
		self::assertTrue( Media::check( $id, ContentItems::KIND_IMAGE ) );
		wp_delete_attachment( $id, true );
	}

	public function test_the_codec_is_read_from_the_file_where_wordpress_stored_none(): void {
		// WordPress 6.8's getID3 names no codec for an MP4: strip it from the
		// upload and from the read again, so only the FourCC is left.
		$strip = static function ( array $meta ): array {
			unset( $meta['codec'] );
			return $meta;
		};
		add_filter( 'wp_read_video_metadata', $strip, 20 );
		foreach ( array( 'h264.mp4' => true, 'hevc.mp4' => 'waitcast_media_codec' ) as $name => $expected ) {
			$id   = $this->upload( $name );
			$meta = (array) wp_get_attachment_metadata( $id );
			unset( $meta['codec'] );
			wp_update_attachment_metadata( $id, $meta );

			$result = Media::check( $id, ContentItems::KIND_VIDEO );
			if ( true === $expected ) {
				self::assertTrue( $result, $name );
			} else {
				self::assertSame( $expected, $result->get_error_code(), $name );
			}
			self::assertSame( 'h264.mp4' === $name ? 'avc1' : 'hvc1', get_post_meta( $id, Media::CODEC_META, true ), 'The FourCC read is kept.' );

			// Kept, it is not read again: a changed value is what comes back.
			update_post_meta( $id, Media::CODEC_META, 'avc3' );
			self::assertSame( 'avc3', Media::codec( $id, $meta ) );
		}
		remove_filter( 'wp_read_video_metadata', $strip, 20 );
		$stored = $this->upload( 'h264.mp4' );
		self::assertSame( 'H.264/MPEG-4 AVC', Media::codec( $stored, array( 'codec' => 'H.264/MPEG-4 AVC' ) ) );
		self::assertSame( '', get_post_meta( $stored, Media::CODEC_META, true ), 'A stored codec needs no copy.' );
		self::assertSame( '', Media::codec( $this->attachment( 'video/mp4', Media::MB ), array() ), 'No file, no codec.' );
	}

	public function test_sizes_and_seconds(): void {
		self::assertSame( 3542, Media::bytes( $this->video ) );
		self::assertSame( 0, Media::bytes( 999999 ) );
		$bare = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		wp_update_attachment_metadata( $bare, array() );
		self::assertSame( (int) filesize( (string) get_attached_file( $bare ) ), Media::bytes( $bare ), 'Without the metadata, the file is measured.' );

		self::assertSame( 1, Media::seconds( array( 'kind' => 'video', 'attachment_id' => $this->video, 'duration' => 99 ) ), 'A video lasts as long as its file.' );
		self::assertSame( Media::IMAGE_SECONDS, Media::seconds( array( 'kind' => 'image', 'attachment_id' => $this->image, 'duration' => null ) ) );
		self::assertSame( 25, Media::seconds( array( 'kind' => 'image', 'attachment_id' => $this->image, 'duration' => 25 ) ) );
		self::assertSame( Media::PAGE_SECONDS, Media::seconds( array( 'kind' => 'page', 'attachment_id' => null, 'duration' => null ) ) );
		self::assertSame( Media::IMAGE_SECONDS, Media::seconds( array( 'kind' => 'music', 'attachment_id' => 999999, 'duration' => null ) ), 'A file with no length falls back.' );
	}

	public function test_an_item_is_checked_across_its_columns(): void {
		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$this->item( array( 'kind' => 'page', 'url' => 'https://example.org/news', 'reload' => 300 ) );
		$this->item(
			array(
				'kind'          => 'video',
				'attachment_id' => $this->video,
				'starts_on'     => '2026-12-01',
				'ends_on'       => '2026-12-31',
				'time_from'     => '08:00',
				'time_to'       => '12:00',
				'weekdays'      => 62,
				'panels'        => (string) $this->panel,
			)
		);

		[ $other ] = $this->pair( Devices::KIND_PANEL, (int) Locations::insert( array( 'name' => 'Annex' ) ) );
		[ $issuer ] = $this->pair( Devices::KIND_ISSUER, $this->location );
		$refusals   = array(
			'url'           => array( 'kind' => 'page' ),
			'url '          => array( 'kind' => 'page', 'url' => 'javascript:alert(1)' ),
			'url  '         => array( 'kind' => 'page', 'url' => 'https://example.org', 'attachment_id' => $this->image ),
			'attachment_id' => array( 'kind' => 'image' ),
			'attachment_id ' => array( 'kind' => 'image', 'attachment_id' => $this->image, 'url' => 'https://example.org' ),
			'ends_on'       => array( 'kind' => 'image', 'attachment_id' => $this->image, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-09' ),
			'time_to'       => array( 'kind' => 'image', 'attachment_id' => $this->image, 'time_from' => '08:00' ),
			'time_to '      => array( 'kind' => 'image', 'attachment_id' => $this->image, 'time_from' => '12:00', 'time_to' => '08:00' ),
			'panels'        => array( 'kind' => 'image', 'attachment_id' => $this->image, 'panels' => (string) $other ),
			'panels '       => array( 'kind' => 'image', 'attachment_id' => $this->image, 'panels' => (string) $issuer ),
			'panels  '      => array( 'kind' => 'image', 'attachment_id' => $this->image, 'panels' => '1;2' ),
			'weekdays'      => array( 'kind' => 'image', 'attachment_id' => $this->image, 'weekdays' => 0 ),
			'kind'          => array( 'kind' => 'audio', 'attachment_id' => $this->image ),
		);
		foreach ( $refusals as $column => $data ) {
			$error = ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $data ) );
			self::assertWPError( $error, $column );
			self::assertSame( trim( $column ), $error->get_error_data()['column'] ?? null, $column );
		}
		$media = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->image ) );
		self::assertSame( 'waitcast_media_type', $media->get_error_code(), 'A file that does not fit says why.' );
		self::assertCount( 3, ContentItems::forLocation( $this->location ) );
	}

	public function test_the_day_the_weekdays_and_the_panels_narrow_what_plays(): void {
		$always  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'position' => 2 ) );
		$first   = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video, 'position' => 1 ) );
		$weekend = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'weekdays' => 1 | 64 ) );
		$past    = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'ends_on' => '2026-12-06' ) );
		$future  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'starts_on' => '2026-12-08' ) );
		$mine    = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'position' => 3, 'panels' => (string) $this->panel ) );
		[ $second ] = $this->pair( Devices::KIND_PANEL, $this->location );
		$theirs  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'panels' => (string) $second ) );

		$ids = static fn( array $items ): array => array_column( $items, 'id' );
		self::assertSame( array( $first, $always, $mine ), $ids( Schedule::items( $this->location, $this->panel, self::MONDAY ) ) );
		self::assertSame( array( $weekend, $past, $first, $always, $mine ), $ids( Schedule::items( $this->location, $this->panel, '2026-12-06' ) ), 'Sunday.' );
		self::assertSame( array( $future, $theirs, $first, $always ), $ids( Schedule::items( $this->location, $second, '2026-12-08' ) ) );
	}

	public function test_the_manifest_carries_what_the_device_downloads(): void {
		$music = $this->attachment( 'audio/mpeg', 4 * Media::MB, array( 'length' => 185.2 ) );
		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'duration' => 15, 'time_from' => '08:00', 'time_to' => '12:30' ) );
		$this->item( array( 'kind' => 'page', 'url' => 'https://example.org/news', 'reload' => 300 ) );
		$this->item( array( 'kind' => 'music', 'attachment_id' => $music ) );
		$gone = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video ) );

		// A file deleted from the Media Library is left out.
		$removed = $this->upload( 'h264.mp4' );
		$this->item( array( 'kind' => 'video', 'attachment_id' => $removed ) );
		wp_delete_attachment( $removed, true );

		$device   = (array) Devices::find( $this->panel );
		$manifest = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( self::MONDAY, $manifest['day'] );
		self::assertCount( 3, $manifest['items'] );
		self::assertCount( 1, $manifest['music'] );

		[ $image, $page, $video ] = $manifest['items'];
		self::assertSame( wp_get_attachment_url( $this->image ), $image['url'] );
		self::assertSame( Media::bytes( $this->image ), $image['bytes'] );
		self::assertSame( 15, $image['seconds'] );
		self::assertSame( '08:00', $image['from'] );
		self::assertSame( '12:30', $image['to'] );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $image['version'] );
		self::assertSame( html_entity_decode( get_the_title( $this->image ), ENT_QUOTES, 'UTF-8' ), $image['title'] );
		self::assertNotSame( '', $image['title'] );
		self::assertSame( '', $page['title'] );
		self::assertSame( 0, $page['bytes'] );
		self::assertSame( 300, $page['reload'] );
		self::assertNull( $page['from'] );
		self::assertSame( $gone, $video['id'] );
		self::assertSame( 186, $manifest['music'][0]['seconds'] );
		self::assertSame( Media::bytes( $this->image ) + 4 * Media::MB + 3542, $manifest['bytes'] );
		self::assertFalse( $manifest['over_limit'] );
		// How each kind counts comes from its descriptor (#649).
		self::assertSame( Kinds::names(), array_keys( $manifest['counts'] ) );
		self::assertSame( Kinds::COUNTS_TIME, $manifest['counts']['ticker'] );
		self::assertSame( Kinds::COUNTS_POST, $manifest['counts']['post'] );
		self::assertSame( Kinds::COUNTS_PLAYS, $manifest['counts']['video'] );

		// A schedule past the limit says so.
		$big = $this->attachment( 'audio/mpeg', 19 * Media::MB );
		for ( $i = 0; $i < 54; $i++ ) {
			$this->item( array( 'kind' => 'music', 'attachment_id' => $big ) );
		}
		self::assertTrue( Schedule::manifest( $device, self::MONDAY )['over_limit'] );
	}

	public function test_a_paused_item_plays_nowhere_and_keeps_its_file(): void {
		$music  = $this->attachment( 'audio/mpeg', 4 * Media::MB, array( 'length' => 185.2 ) );
		$image  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$video  = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video, 'duration' => 20 ) );
		$track  = $this->item( array( 'kind' => 'music', 'attachment_id' => $music ) );
		$ticker = $this->item(
			array(
				'kind'          => ContentItems::KIND_TICKER,
				'post_count'    => 3,
				'ticker_source' => ContentItems::TICKER_POSTS,
			)
		);
		$device = (array) Devices::find( $this->panel );
		$before = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( array(), $before['kept'] );

		foreach ( array( $video, $track, $ticker ) as $id ) {
			ContentItems::update( $id, array( 'paused' => 1 ) );
		}
		$after = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( array( $image ), array_column( $after['items'], 'id' ), 'A paused item leaves the screen list (#1040).' );
		self::assertSame( array(), $after['music'], 'And the music.' );
		self::assertSame( array(), $after['tickers'], 'And the tickers.' );
		self::assertSame( array( $video, $track ), array_column( $after['kept'], 'id' ), 'Its files stay listed, so the panel keeps them.' );
		self::assertSame( $before['bytes'], $after['bytes'], 'They still count toward the total.' );
		self::assertSame( 20, ContentItems::find( $video )['duration'], 'Pausing changes no rule.' );
	}

	public function test_a_panel_keeps_what_plays_on_a_later_day_and_drops_what_ended(): void {
		[ $second ] = $this->pair( Devices::KIND_PANEL, $this->location );
		$today  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$soon   = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video, 'starts_on' => '2027-03-10' ) );
		// Tuesday only: 1 << 2.
		$off    = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'weekdays' => 4 ) );
		$ended  = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video, 'ends_on' => '2026-12-01' ) );
		$other  = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'starts_on' => '2027-03-10', 'panels' => (string) $second ) );
		$paused = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'paused' => 1 ) );
		$device = (array) Devices::find( $this->panel );

		$manifest = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( array( $today ), array_column( $manifest['items'], 'id' ), 'Only today\'s items play (#1049).' );
		self::assertSame( array( $paused, $soon, $off ), array_column( $manifest['kept'], 'id' ), 'Paused, not yet started and other weekdays are kept; not what ended, nor another panel\'s.' );
		self::assertNotContains( $ended, array_column( $manifest['kept'], 'id' ) );
		self::assertNotContains( $other, array_column( $manifest['kept'], 'id' ) );
		self::assertSame( array_sum( array_column( array_merge( $manifest['items'], $manifest['kept'] ), 'bytes' ) ), $manifest['bytes'], 'What it keeps counts.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$list  = $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_data();
		$bytes = array_sum( array_column( array_filter( $list['items'], static fn( array $item ): bool => $item['id'] !== $ended ), 'bytes' ) );
		self::assertSame( $bytes, $list['bytes'], 'The storage figure leaves an ended item out, as panels do.' );
	}

	public function test_a_manager_pauses_and_resumes_an_item_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'duration' => 12 ) );

		$paused = $this->call( 'POST', '/content/' . $id, array( 'paused' => true ) );
		self::assertSame( 200, $paused->get_status() );
		self::assertTrue( $paused->get_data()['paused'] );
		self::assertSame( 12, ContentItems::find( $id )['duration'], 'Only the state changes.' );

		$this->call( 'POST', '/content/' . $id, array( 'duration' => 30 ) );
		self::assertTrue( ContentItems::find( $id )['paused'], 'Saving the rules does not resume it.' );

		self::assertFalse( $this->call( 'POST', '/content/' . $id, array( 'paused' => false ) )->get_data()['paused'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->call( 'POST', '/content/' . $id, array( 'paused' => true ) )->get_status(), 'Only who edits content pauses it.' );
		self::assertFalse( ContentItems::find( $id )['paused'] );
	}

	public function test_an_items_dates_and_weekdays_say_what_holds_it_on_a_day(): void {
		update_option( 'date_format', 'd/m/Y' );
		update_option( 'time_format', 'H:i' );
		$every = ContentItems::EVERY_DAY;
		$item  = static fn( array $data ): array => array_merge(
			array(
				'starts_on' => null,
				'ends_on'   => null,
				'weekdays'  => $every,
				'time_from' => null,
				'time_to'   => null,
			),
			$data
		);
		$state = static fn( array $data ): array => ContentController::today( $item( $data ), self::MONDAY );

		self::assertSame( array( 'state' => '', 'label' => '' ), $state( array() ), 'An item that plays all day says nothing (#1046).' );
		self::assertSame( array( 'state' => ContentItems::DAY_SOON, 'label' => 'Scheduled: starts on 08/12/2026' ), $state( array( 'starts_on' => '2026-12-08' ) ) );
		self::assertSame( ContentItems::DAY_PLAYS, ContentItems::dayState( $item( array( 'starts_on' => self::MONDAY ) ), self::MONDAY ), 'It plays on its start date.' );
		self::assertSame( array( 'state' => ContentItems::DAY_ENDED, 'label' => 'Ended on 06/12/2026' ), $state( array( 'ends_on' => '2026-12-06' ) ) );
		self::assertSame( ContentItems::DAY_PLAYS, ContentItems::dayState( $item( array( 'ends_on' => self::MONDAY ) ), self::MONDAY ), 'And on its end date.' );
		// Tuesday, Thursday and Saturday: 1 << 2, 1 << 4, 1 << 6.
		self::assertSame( array( 'state' => ContentItems::DAY_OFF, 'label' => 'Not today: only Tue, Thu, and Sat' ), $state( array( 'weekdays' => 84 ) ) );
		self::assertSame( ContentItems::DAY_PLAYS, ContentItems::dayState( $item( array( 'weekdays' => 2 ) ), self::MONDAY ), 'Monday is bit 1.' );
		self::assertSame(
			array( 'state' => 'hours', 'label' => 'Today from 14:00 to 16:00' ),
			$state( array( 'time_from' => '14:00:00', 'time_to' => '16:00:00' ) ),
			'A time window is told, and the item still plays that day.'
		);
		self::assertSame( 'Today from 14:00', $state( array( 'time_from' => '14:00:00' ) )['label'] );
		self::assertSame( 'Today until 16:00', $state( array( 'time_to' => '16:00:00' ) )['label'] );
		self::assertSame( ContentItems::DAY_SOON, $state( array( 'starts_on' => '2026-12-08', 'time_from' => '14:00:00' ) )['state'], 'A date that holds it wins over its hours.' );

		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'starts_on' => '2026-12-08' ) );
		self::assertSame( array(), Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['items'], 'The panel reads the same rule.' );
		self::assertCount( 1, Schedule::manifest( (array) Devices::find( $this->panel ), '2026-12-08' )['items'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$listed = $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_data()['items'][0];
		self::assertArrayHasKey( 'today', $listed, 'The list carries it.' );
	}

	public function test_a_replaced_file_changes_its_version(): void {
		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$device = (array) Devices::find( $this->panel );
		$before = Schedule::manifest( $device, self::MONDAY )['items'][0]['version'];
		// The Media Library's "Replace" plugins keep the id and change the date.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2030-01-01 00:00:00' ), array( 'ID' => $this->image ) );
		clean_post_cache( $this->image );
		self::assertNotSame( $before, Schedule::manifest( $device, self::MONDAY )['items'][0]['version'] );
	}

	public function test_an_image_carries_its_fit_and_text(): void {
		$plain = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$found = ContentItems::find( $plain );
		self::assertSame( 'contain', $found['image_fit'] ?? null, 'Whole by default: what panels did before.' );
		self::assertSame( 'bottom', $found['caption_place'] ?? null );

		$device = (array) Devices::find( $this->panel );
		$before = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( 'contain', $before['fit'] );
		self::assertArrayNotHasKey( 'caption', $before, 'No text, no caption.' );

		ContentItems::update(
			$plain,
			array(
				'image_fit'     => 'cover',
				'caption_title' => 'Enrolment is <b>open</b>',
				'caption_text'  => 'Bring an ID & proof of address.',
				'caption_place' => 'top',
			)
		);
		$after = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( 'cover', $after['fit'] );
		self::assertSame(
			array(
				'title'  => 'Enrolment is open',
				'text'   => 'Bring an ID & proof of address.',
				'place'  => 'top',
				'ground' => 'band',
			),
			$after['caption'],
			'Plain text: tags are stripped on the way in.'
		);
		self::assertSame( $before['version'], $after['version'], 'The file did not change, so nothing downloads again.' );

		// The same background, reused with another message, keeps its own text.
		$again = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image, 'caption_text' => 'Closed on Friday.' ) );
		$items = Schedule::manifest( $device, self::MONDAY )['items'];
		self::assertSame( array( 'title' => '', 'text' => 'Closed on Friday.', 'place' => 'bottom', 'ground' => 'band' ), $items[1]['caption'] );
		self::assertSame( $again, $items[1]['id'] );

		$refusals = array(
			array( 'image_fit' => 'stretch' ),
			array( 'caption_place' => 'left' ),
			array( 'caption_title' => str_repeat( 'a', ContentItems::CAPTION_TITLE_MAX + 1 ) ),
			array( 'caption_text' => str_repeat( 'a', ContentItems::CAPTION_TEXT_MAX + 1 ) ),
		);
		foreach ( $refusals as $case ) {
			self::assertWPError( ContentItems::update( $plain, $case ), (string) wp_json_encode( $case ) );
		}
		$others = array(
			array( 'kind' => 'video', 'attachment_id' => $this->video, 'caption_place' => 'top' ),
			array( 'kind' => 'image', 'attachment_id' => $this->image, 'image_fit' => 'blur' ),
			array( 'kind' => 'page', 'url' => 'https://example.org/', 'caption_place' => 'top' ),
			array( 'kind' => 'page', 'url' => 'https://example.org/', 'image_fit' => 'cover' ),
		);
		foreach ( $others as $case ) {
			$error = ContentItems::insert( array( 'location_id' => $this->location ) + $case );
			self::assertWPError( $error, 'Only an image places its text, a video alone takes the blur, and other kinds fit whole: ' . wp_json_encode( $case ) );
			self::assertSame( 'image_fit', $error->get_error_data()['column'] ?? '' );
		}
	}

	public function test_a_video_fits_over_its_blurred_copy_by_default_whole_or_cropped(): void {
		$video = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video ) );
		self::assertSame( 'blur', ContentItems::find( $video )['image_fit'] ?? null, 'A new video plays over its blurred copy (#494).' );
		$image = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		self::assertSame( 'contain', ContentItems::find( $image )['image_fit'] ?? null, 'An image keeps the whole picture.' );

		$device = (array) Devices::find( $this->panel );
		$fits   = static function () use ( $device, $video ): ?string {
			foreach ( Schedule::manifest( $device, self::MONDAY )['items'] as $entry ) {
				if ( $video === $entry['id'] ) {
					return $entry['fit'] ?? null;
				}
			}
			return null;
		};
		self::assertSame( 'blur', $fits() );
		foreach ( array( 'contain', 'cover', 'frame', 'blur' ) as $fit ) {
			self::assertTrue( ContentItems::update( $video, array( 'image_fit' => $fit ) ) );
			self::assertSame( $fit, $fits(), 'The panel receives the video\'s fit.' );
		}
		self::assertWPError( ContentItems::update( $video, array( 'image_fit' => 'stretch' ) ) );

		$chosen = $this->item( array( 'kind' => 'video', 'attachment_id' => $this->video, 'image_fit' => 'contain' ) );
		self::assertSame( 'contain', ContentItems::find( $chosen )['image_fit'] ?? null, 'A fit named on insert is kept.' );
		self::assertSame( array( 'blur', 'frame', 'contain', 'cover' ), ContentItems::fits( ContentItems::KIND_VIDEO ) );
		self::assertSame( array( 'contain', 'cover' ), ContentItems::fits( ContentItems::KIND_IMAGE ) );
		self::assertWPError( ContentItems::update( $image, array( 'image_fit' => 'frame' ) ), 'An image has no video\'s background.' );
		self::assertSame( array( 'contain' ), ContentItems::fits( ContentItems::KIND_PAGE ) );
	}

	public function test_a_manager_names_an_image_by_its_caption_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $this->call(
			'POST',
			'/content',
			array(
				'location_id'   => $this->location,
				'kind'          => 'image',
				'attachment_id' => $this->image,
				'image_fit'     => 'cover',
				'caption_title' => 'Enrolment',
				'caption_text'  => 'Until Friday.',
				'caption_place' => 'middle',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'middle', $data['caption_place'] );
		self::assertSame( get_the_title( $this->image ) . ' — Enrolment', $data['title'] );
	}

	public function test_a_link_card_plays_its_text_and_the_qr_of_its_address(): void {
		$device = (array) Devices::find( $this->panel );
		$card   = $this->item(
			array(
				'kind'          => ContentItems::KIND_LINK,
				'url'           => 'https://forms.example.org/survey?id=7',
				'caption_title' => 'How was <i>your</i> visit?',
				'caption_text'  => 'Two questions, one minute.',
			)
		);
		$entry  = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( $card, $entry['id'] );
		self::assertSame( 'post', $entry['kind'], 'Played like a post\'s card, so the panel needs nothing new.' );
		self::assertSame( 0, $entry['post'] );
		self::assertSame( '', $entry['url'], 'No picture: a card of text alone.' );
		self::assertSame( 0, $entry['bytes'] );
		self::assertArrayNotHasKey( 'sources', $entry );
		self::assertSame( Media::POST_SECONDS, $entry['seconds'] );
		self::assertSame(
			array(
				'title'    => 'How was your visit?',
				'excerpt'  => 'Two questions, one minute.',
				'date'     => null,
				'category' => null,
				'link'     => 'https://forms.example.org/survey?id=7',
				'address'  => 'forms.example.org/survey?id=7',
			),
			$entry['card']
		);

		ContentItems::update( $card, array( 'card_image' => $this->image, 'caption_text' => '' ) );
		$pictured = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertNotSame( '', $pictured['url'] );
		self::assertNotEmpty( $pictured['sources'] );
		self::assertNull( $pictured['card']['excerpt'], 'No text, no excerpt.' );
		self::assertNotSame( $entry['version'], $pictured['version'], 'Another picture or text is shown anew.' );

		$refusals = array(
			'url'           => array(
				array( 'caption_title' => 'Survey' ),
				array( 'caption_title' => 'Survey', 'url' => 'ftp://example.org/' ),
				array( 'caption_title' => 'Survey', 'url' => 'https://example.org/', 'attachment_id' => $this->image ),
			),
			'caption_title' => array(
				array( 'url' => 'https://example.org/' ),
				array( 'url' => 'https://example.org/', 'caption_title' => '   ' ),
			),
			'image_fit'     => array(
				array( 'url' => 'https://example.org/', 'caption_title' => 'Survey', 'image_fit' => 'cover' ),
				array( 'url' => 'https://example.org/', 'caption_title' => 'Survey', 'caption_place' => 'top' ),
			),
			'card_image'    => array(
				array( 'url' => 'https://example.org/', 'caption_title' => 'Survey', 'card_image' => $this->video ),
			),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_LINK ) + $case );
				self::assertWPError( $error, (string) wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}
		$picture = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => 'image', 'attachment_id' => $this->image, 'card_image' => $this->image ) );
		self::assertWPError( $picture, 'An image takes no card picture.' );
	}

	public function test_a_manager_adds_a_link_card_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $this->call(
			'POST',
			'/content',
			array(
				'location_id'   => $this->location,
				'kind'          => 'link',
				'url'           => 'https://example.org/wifi',
				'caption_title' => 'Free Wi-Fi',
				'caption_text'  => 'Scan to join.',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'Free Wi-Fi', $data['title'], 'The list names it by its title.' );
		self::assertSame( Media::POST_SECONDS, $data['seconds'] );
		self::assertFalse( $data['card'], 'Not a page shown as a card.' );

		$changed = $this->call( 'POST', '/content/' . $data['id'], array( 'url' => 'https://example.org/wifi-guest', 'caption_title' => 'Guest Wi-Fi', 'card_image' => $this->image ) );
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( 'Guest Wi-Fi', $changed->get_data()['title'] );
		self::assertNotSame( '', $changed->get_data()['card_image_url'] );

		$empty = $this->call( 'POST', '/content/' . $data['id'], array( 'caption_title' => '' ) );
		self::assertSame( 400, $empty->get_status() );
		self::assertSame( 'caption_title', $empty->get_data()['data']['column'] ?? '' );
	}

	public function test_todays_figures_play_their_title_and_nothing_else(): void {
		$device  = (array) Devices::find( $this->panel );
		$figures = $this->item( array( 'kind' => ContentItems::KIND_FIGURES ) );
		$entry   = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( $figures, $entry['id'] );
		self::assertSame( 'figures', $entry['kind'] );
		self::assertSame( '', $entry['url'], 'The numbers come with the board, not a file.' );
		self::assertSame( '', $entry['title'] );
		self::assertSame( 0, $entry['bytes'] );
		self::assertSame( Media::POST_SECONDS, $entry['seconds'] );
		self::assertArrayNotHasKey( 'card', $entry );

		ContentItems::update( $figures, array( 'caption_title' => 'Our day so far' ) );
		$titled = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( 'Our day so far', $titled['title'] );
		self::assertNotSame( $entry['version'], $titled['version'], 'A new title is shown anew.' );

		$refusals = array(
			'attachment_id' => array(
				array( 'url' => 'https://example.org/' ),
				array( 'attachment_id' => $this->image ),
			),
			'image_fit'     => array(
				array( 'caption_text' => 'More' ),
				array( 'image_fit' => 'cover' ),
			),
			'card_image'    => array(
				array( 'card_image' => $this->image ),
			),
			'post_id'       => array(
				array( 'post_count' => 3 ),
			),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_FIGURES ) + $case );
				self::assertWPError( $error, (string) wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}
	}

	public function test_a_manager_adds_todays_figures_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $this->call(
			'POST',
			'/content',
			array(
				'location_id' => $this->location,
				'kind'        => 'figures',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( "Today's figures", $data['title'], 'Untitled, the list names it by its kind.' );
		self::assertSame( Media::POST_SECONDS, $data['seconds'] );

		$changed = $this->call( 'POST', '/content/' . $data['id'], array( 'caption_title' => 'Our day' ) );
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( 'Our day', $changed->get_data()['title'] );
	}

	public function test_a_countdown_counts_to_a_wall_clock_moment_and_then_leaves(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$device    = (array) Devices::find( $this->panel );
		$countdown = $this->item(
			array(
				'kind'           => ContentItems::KIND_COUNTDOWN,
				'caption_title'  => 'Enrolment opens',
				'caption_text'   => 'Bring your documents.',
				'countdown_at'   => '2099-01-10T08:00',
				'countdown_show' => ContentItems::COUNTDOWN_MINUTES,
			)
		);
		self::assertSame( '2099-01-10 08:00:00', ContentItems::find( $countdown )['countdown_at'] ?? null, 'Stored as the wall clock a person picked.' );

		$entry = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( $countdown, $entry['id'] );
		self::assertSame( 'countdown', $entry['kind'] );
		self::assertSame( '', $entry['url'] );
		self::assertSame( 'Enrolment opens', $entry['title'] );
		self::assertSame( 0, $entry['bytes'] );
		self::assertSame( Media::POST_SECONDS, $entry['seconds'] );
		$target = ( new \DateTimeImmutable( '2099-01-10 08:00:00', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
		self::assertSame(
			array(
				'target' => $target,
				'show'   => 'dhm',
				'text'   => 'Bring your documents.',
			),
			$entry['countdown'],
			'The target is the instant of that wall clock in the site\'s timezone.'
		);

		self::assertArrayNotHasKey( 'sources', $entry, 'No background, nothing to download.' );

		ContentItems::update( $countdown, array( 'countdown_show' => ContentItems::COUNTDOWN_CLOCK ) );
		$clock = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertNotSame( $entry['version'], $clock['version'], 'A new choice is drawn anew.' );

		self::assertTrue( ContentItems::update( $countdown, array( 'card_image' => $this->image ) ) );
		$pictured = Schedule::manifest( $device, self::MONDAY )['items'][0];
		$sources  = Media::sources( $this->image );
		self::assertNotSame( array(), $sources );
		self::assertSame( $sources, $pictured['sources'], 'Its background is downloaded like any picture.' );
		$largest = end( $sources );
		self::assertSame( array( $largest['url'], $largest['bytes'] ), array( $pictured['url'], $pictured['bytes'] ) );
		self::assertNotSame( $clock['version'], $pictured['version'], 'A new background is drawn anew.' );
		self::assertSame( 'countdown', $pictured['kind'] );

		ContentItems::update( $countdown, array( 'countdown_at' => '2020-01-01 00:00' ) );
		self::assertSame( array(), Schedule::manifest( $device, self::MONDAY )['items'], 'Once its moment has passed it leaves the list.' );

		$base     = array(
			'location_id'   => $this->location,
			'kind'          => ContentItems::KIND_COUNTDOWN,
			'caption_title' => 'Enrolment',
			'countdown_at'  => '2099-01-10 08:00',
		);
		$refusals = array(
			'caption_title'  => array( array( 'caption_title' => '' ) ),
			'countdown_at'   => array( array( 'countdown_at' => null ), array( 'countdown_at' => '2099-02-30 08:00' ), array( 'countdown_at' => '2099-01-10 24:00' ), array( 'countdown_at' => 'tomorrow' ) ),
			'countdown_show' => array( array( 'countdown_show' => 'weeks' ) ),
			'card_image'     => array( array( 'card_image' => $this->video ) ),
			'attachment_id'  => array( array( 'url' => 'https://example.org/' ), array( 'attachment_id' => $this->image ) ),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = ContentItems::insert( array_merge( $base, $case ) );
				self::assertWPError( $error, (string) wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}

		$figures = ContentItems::insert(
			array(
				'location_id'  => $this->location,
				'kind'         => ContentItems::KIND_FIGURES,
				'countdown_at' => '2099-01-10 08:00',
			)
		);
		self::assertWPError( $figures, 'Nothing but a countdown carries a moment.' );
		self::assertSame( 'countdown_at', $figures->get_error_data()['column'] ?? '' );
		$shown = ContentItems::insert(
			array(
				'location_id'    => $this->location,
				'kind'           => ContentItems::KIND_FIGURES,
				'countdown_show' => ContentItems::COUNTDOWN_SECONDS,
			)
		);
		self::assertWPError( $shown, 'Nor a choice of units.' );
	}

	public function test_a_manager_adds_a_countdown_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $this->call(
			'POST',
			'/content',
			array(
				'location_id'    => $this->location,
				'kind'           => 'countdown',
				'caption_title'  => 'Enrolment',
				'countdown_at'   => '2099-01-10T08:00',
				'countdown_show' => 'hms',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'Enrolment', $data['title'], 'The list names it by its title.' );
		self::assertSame( '2099-01-10 08:00:00', $data['countdown_at'] );
		self::assertSame( 'hms', $data['countdown_show'] );

		$refused = $this->call( 'POST', '/content/' . $data['id'], array( 'countdown_at' => '2099-13-01T08:00' ) );
		self::assertSame( 400, $refused->get_status() );
		self::assertSame( 'countdown_at', $refused->get_data()['data']['column'] ?? '' );
	}

	public function test_a_text_only_item_is_its_title_and_text_with_nothing_to_download(): void {
		$device = (array) Devices::find( $this->panel );
		$text   = $this->item(
			array(
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'Closed on Friday',
				'caption_text'  => 'The reception reopens on Monday at 8.',
			)
		);

		$entry = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertSame( $text, $entry['id'] );
		self::assertSame( 'text', $entry['kind'] );
		self::assertSame( '', $entry['url'] );
		self::assertSame( 0, $entry['bytes'] );
		self::assertSame( 'Closed on Friday', $entry['title'] );
		self::assertSame( 'The reception reopens on Monday at 8.', $entry['text'] );
		self::assertSame( Media::POST_SECONDS, $entry['seconds'] );
		self::assertArrayNotHasKey( 'sources', $entry, 'Nothing to download.' );

		ContentItems::update( $text, array( 'caption_text' => 'Reopens on Tuesday.' ) );
		$changed = Schedule::manifest( $device, self::MONDAY )['items'][0];
		self::assertNotSame( $entry['version'], $changed['version'], 'A new text is drawn anew.' );
		ContentItems::update( $text, array( 'caption_title' => 'Closed on Thursday' ) );
		self::assertNotSame( $changed['version'], Schedule::manifest( $device, self::MONDAY )['items'][0]['version'], 'A new title is drawn anew.' );

		$base     = array(
			'location_id'   => $this->location,
			'kind'          => ContentItems::KIND_TEXT,
			'caption_title' => 'Closed',
		);
		$refusals = array(
			'caption_title' => array( array( 'caption_title' => '' ), array( 'caption_title' => '   ' ) ),
			'attachment_id' => array( array( 'url' => 'https://example.org/' ), array( 'attachment_id' => $this->image ) ),
			'card_image'    => array( array( 'card_image' => $this->image ) ),
			'countdown_at'  => array( array( 'countdown_at' => '2099-01-10 08:00' ) ),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = ContentItems::insert( array_merge( $base, $case ) );
				self::assertWPError( $error, (string) wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}
	}

	public function test_a_manager_adds_a_text_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $this->call(
			'POST',
			'/content',
			array(
				'location_id'   => $this->location,
				'kind'          => 'text',
				'caption_title' => 'Closed on Friday',
				'caption_text'  => 'Reopens on Monday.',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'Closed on Friday', $data['title'], 'The list names it by its title.' );
		self::assertSame( 'Reopens on Monday.', $data['caption_text'] );

		$refused = $this->call( 'POST', '/content/' . $data['id'], array( 'caption_title' => '' ) );
		self::assertSame( 400, $refused->get_status() );
		self::assertSame( 'caption_title', $refused->get_data()['data']['column'] ?? '' );
	}

	public function test_an_item_carries_its_play_rule_to_the_panel(): void {
		$device = (array) Devices::find( $this->panel );
		$plain  = $this->item( array( 'kind' => ContentItems::KIND_FIGURES ) );
		$busy   = $this->item(
			array(
				'kind'        => ContentItems::KIND_FIGURES,
				'play_when'   => ContentItems::PLAY_BUSY,
				'waiting_min' => 5,
			)
		);
		$items  = array_column( Schedule::manifest( $device, self::MONDAY )['items'], null, 'id' );
		self::assertSame( 'always', $items[ $plain ]['when'], 'An item plays always unless told otherwise.' );
		self::assertSame( 0, $items[ $plain ]['waiting'] );
		self::assertSame( 'busy', $items[ $busy ]['when'] );
		self::assertSame( 5, $items[ $busy ]['waiting'] );

		foreach ( array( array( 'play_when' => ContentItems::PLAY_BUSY ), array( 'waiting_min' => 3 ), array( 'play_when' => ContentItems::PLAY_OPEN, 'waiting_min' => 3 ), array( 'play_when' => ContentItems::PLAY_BUSY, 'waiting_min' => 100 ) ) as $case ) {
			$error = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_FIGURES ) + $case );
			self::assertWPError( $error, (string) wp_json_encode( $case ) );
			self::assertSame( 'waiting_min', $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
		}
		self::assertWPError( ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_FIGURES, 'play_when' => 'sometimes' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$changed = $this->call( 'POST', '/content/' . $plain, array( 'play_when' => 'closed' ) );
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( 'closed', $changed->get_data()['play_when'] );
	}

	public function test_an_item_carries_its_frequency_to_the_panel_and_the_music_takes_none(): void {
		$device = (array) Devices::find( $this->panel );
		$plain  = $this->item( array( 'kind' => ContentItems::KIND_FIGURES ) );
		$often  = $this->item(
			array(
				'kind'            => ContentItems::KIND_IMAGE,
				'attachment_id'   => $this->image,
				'frequency'       => ContentItems::FREQUENCY_MORE,
				'frequency_every' => 20,
			)
		);
		$post   = self::factory()->post->create( array( 'post_title' => 'News' ) );
		$posts  = $this->item(
			array(
				'kind'            => ContentItems::KIND_POST,
				'post_id'         => $post,
				'frequency'       => ContentItems::FREQUENCY_LESS,
				'frequency_every' => 10,
			)
		);
		$items  = array_column( Schedule::manifest( $device, self::MONDAY )['items'], null, 'id' );
		self::assertSame( array( 'mode' => 'normal', 'every' => 0 ), $items[ $plain ]['frequency'], 'Once a round unless told otherwise.' );
		self::assertSame( array( 'mode' => 'more', 'every' => 20 ), $items[ $often ]['frequency'] );
		self::assertSame( array( 'mode' => 'less', 'every' => 10 ), $items[ $posts ]['frequency'], 'A post carries its item\'s rule.' );

		$music  = $this->attachment( 'audio/mpeg', Media::MB );
		$cases  = array(
			'frequency_every' => array(
				array( 'frequency_every' => 3 ),
				array( 'frequency' => ContentItems::FREQUENCY_MORE ),
				array( 'frequency' => ContentItems::FREQUENCY_MORE, 'frequency_every' => 1 ),
				array( 'frequency' => ContentItems::FREQUENCY_LESS, 'frequency_every' => 11 ),
				array( 'frequency' => ContentItems::FREQUENCY_MORE, 'frequency_every' => 21 ),
			),
			'frequency'       => array(
				array( 'frequency' => 'sometimes', 'frequency_every' => 3 ),
				array( 'kind' => ContentItems::KIND_MUSIC, 'attachment_id' => $music, 'frequency' => ContentItems::FREQUENCY_LESS, 'frequency_every' => 3 ),
			),
		);
		foreach ( $cases as $column => $list ) {
			foreach ( $list as $case ) {
				$error = ContentItems::insert( array_merge( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_FIGURES ), $case ) );
				self::assertWPError( $error, (string) wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}
		self::assertIsInt( $this->item( array( 'kind' => ContentItems::KIND_MUSIC, 'attachment_id' => $music ) ), 'Music stays once a round.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$changed = $this->call(
			'POST',
			'/content/' . $plain,
			array(
				'frequency'       => 'less',
				'frequency_every' => 4,
			)
		);
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( array( 'less', 4 ), array( $changed->get_data()['frequency'], $changed->get_data()['frequency_every'] ) );
		$refused = $this->call( 'POST', '/content/' . $plain, array( 'frequency_every' => 15 ) );
		self::assertSame( 400, $refused->get_status(), 'Less often stops at ten rounds.' );
		self::assertSame( 'frequency_every', $refused->get_data()['data']['column'] ?? '' );
	}

	public function test_a_video_carries_a_lower_third_and_says_when_it_shows(): void {
		$device = (array) Devices::find( $this->panel );
		$plain  = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video ) );
		$start  = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video, 'caption_title' => 'Enrolment', 'caption_text' => 'Until Friday.', 'caption_ground' => ContentItems::GROUND_FADE ) );
		$card   = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video, 'caption_title' => 'Welcome', 'caption_show' => ContentItems::SHOW_CARD ) );
		$quiet  = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video, 'caption_show' => ContentItems::SHOW_WHOLE ) );
		$items  = array_column( Schedule::manifest( $device, self::MONDAY )['items'], null, 'id' );
		self::assertArrayNotHasKey( 'caption', $items[ $plain ], 'A video without text carries none.' );
		self::assertArrayNotHasKey( 'caption', $items[ $quiet ], 'When it shows means nothing without a text.' );
		self::assertSame(
			array( 'title' => 'Enrolment', 'text' => 'Until Friday.', 'place' => 'bottom', 'ground' => 'fade', 'show' => 'start' ),
			$items[ $start ]['caption'],
			'Its first seconds by default, at the bottom.'
		);
		self::assertSame( 'card', $items[ $card ]['caption']['show'] );
		self::assertSame( $items[ $plain ]['seconds'], $items[ $card ]['seconds'], 'The manifest keeps the file\'s time; the panel adds the card.' );

		$error = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image, 'caption_show' => ContentItems::SHOW_CARD ) );
		self::assertWPError( $error, 'Only a video says when its text shows.' );
		self::assertSame( 'caption_show', $error->get_error_data()['column'] ?? '' );
		self::assertWPError( ContentItems::update( $start, array( 'caption_show' => 'later' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$changed = $this->call( 'POST', '/content/' . $plain, array( 'caption_title' => 'News', 'caption_show' => ContentItems::SHOW_WHOLE ) );
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( 'whole', $changed->get_data()['caption_show'] );
	}

	public function test_a_video_may_play_its_sound_and_nothing_else_may(): void {
		$device = (array) Devices::find( $this->panel );
		$muted  = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video ) );
		$loud   = $this->item( array( 'kind' => ContentItems::KIND_VIDEO, 'attachment_id' => $this->video, 'video_sound' => true ) );
		$image  = $this->item( array( 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image ) );
		$items  = array_column( Schedule::manifest( $device, self::MONDAY )['items'], null, 'id' );
		self::assertFalse( $items[ $muted ]['sound'], 'A video plays muted unless told otherwise.' );
		self::assertTrue( $items[ $loud ]['sound'] );
		self::assertArrayNotHasKey( 'sound', $items[ $image ] );

		$error = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $this->image, 'video_sound' => 1 ) );
		self::assertWPError( $error );
		self::assertSame( 'video_sound', $error->get_error_data()['column'] ?? '' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$changed = $this->call( 'POST', '/content/' . $muted, array( 'video_sound' => 1 ) );
		self::assertSame( 200, $changed->get_status(), (string) wp_json_encode( $changed->get_data() ) );
		self::assertSame( 1, (int) $changed->get_data()['video_sound'] );
	}

	public function test_the_panel_route_answers_its_manifest_and_304(): void {
		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$first = $this->manifest( $this->token );
		self::assertSame( 200, $first->get_status() );
		self::assertSame( 'no-store', $first->get_headers()['Cache-Control'] );
		$etag = $first->get_headers()['ETag'];
		self::assertCount( 1, $first->get_data()['items'] );

		self::assertSame( 304, $this->manifest( $this->token, $etag )->get_status() );
		$this->item( array( 'kind' => 'page', 'url' => 'https://example.org/' ) );
		$changed = $this->manifest( $this->token, $etag );
		self::assertSame( 200, $changed->get_status() );
		self::assertNotSame( $etag, $changed->get_headers()['ETag'] );

		[ , $issuer ] = $this->pair( Devices::KIND_ISSUER, $this->location );
		self::assertSame( 403, $this->manifest( $issuer )->get_status() );
		self::assertSame( 401, $this->manifest( 'fake-token-unknown' )->get_status() );

		$annex           = (int) Locations::insert( array( 'name' => 'Annex' ) );
		[ , $elsewhere ] = $this->pair( Devices::KIND_PANEL, $annex );
		self::assertSame( array(), $this->manifest( $elsewhere )->get_data()['items'], 'A panel sees its own location only.' );
	}

	public function test_a_manager_adds_changes_orders_and_removes_items(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );

		$created = $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'image', 'attachment_id' => $this->image, 'duration' => '', 'panels' => array( $this->panel ) ) );
		self::assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$a = $created->get_data();
		self::assertSame( 0, $a['position'] );
		self::assertNull( $a['duration'] );
		self::assertSame( (string) $this->panel, $a['panels'] );
		self::assertSame( 'image/jpeg', $a['mime'] );
		self::assertSame( Media::IMAGE_SECONDS, $a['seconds'] );

		$b = $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'page', 'url' => 'https://example.org/' ) )->get_data();
		self::assertSame( 1, $b['position'] );
		self::assertSame( 'https://example.org/', $b['title'] );

		$refused = $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->upload( 'hevc.mp4' ) ) );
		self::assertSame( 400, $refused->get_status() );
		self::assertSame( 'waitcast_media_codec', $refused->get_data()['code'] );

		$changed = $this->call( 'PATCH', '/content/' . $a['id'], array( 'duration' => 20, 'location_id' => 999 ) );
		self::assertSame( 200, $changed->get_status() );
		self::assertSame( 20, $changed->get_data()['duration'] );
		self::assertSame( $this->location, $changed->get_data()['location_id'], 'An item never moves to another location.' );
		self::assertSame( 400, $this->call( 'PATCH', '/content/' . $a['id'], array( 'weekdays' => 200 ) )->get_status() );

		$order = $this->call( 'POST', '/content/order', array( 'location_id' => $this->location, 'ids' => array( $b['id'] ) ) );
		self::assertSame( array( $b['id'], $a['id'] ), $order->get_data() );
		self::assertSame( 400, $this->call( 'POST', '/content/order', array( 'location_id' => $this->location, 'ids' => array( 999999 ) ) )->get_status() );

		$list = $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_data();
		self::assertSame( array( $b['id'], $a['id'] ), array_column( $list['items'], 'id' ) );
		self::assertSame( Media::bytes( $this->image ), $list['bytes'] );
		self::assertSame( Schedule::LIMIT_BYTES, $list['limit'] );
		self::assertFalse( $list['over_limit'] );

		self::assertSame( 204, $this->call( 'DELETE', '/content/' . $a['id'] )->get_status() );
		self::assertSame( 404, $this->call( 'DELETE', '/content/' . $a['id'] )->get_status() );
		self::assertSame( 404, $this->call( 'PATCH', '/content/' . $a['id'], array( 'duration' => 5 ) )->get_status() );
		self::assertNotNull( get_post( $this->image ), 'The file stays in the Media Library.' );
	}

	public function test_a_location_s_play_orders_are_saved_and_carried_to_its_panels(): void {
		$device   = (array) Devices::find( $this->panel );
		$manifest = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( array( Locations::ORDER_SEQUENTIAL, Locations::ORDER_SEQUENTIAL ), array( $manifest['order'], $manifest['music_order'] ), 'A location plays both lists in order by default.' );
		self::assertSame( Locations::ORDER_SEQUENTIAL, ContentPage::data()['locations'][0]['order'] );
		self::assertSame( Locations::ORDER_SEQUENTIAL, ContentPage::data()['locations'][0]['music'] );

		$body = array(
			'location_id' => $this->location,
			'play_order'  => Locations::ORDER_RANDOM,
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 403, $this->call( 'POST', '/content/play-order', $body )->get_status(), 'An operator does not set what plays.' );
		self::assertSame( Locations::ORDER_SEQUENTIAL, Locations::find( $this->location )['play_order'] ?? null );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$saved = $this->call( 'POST', '/content/play-order', $body );
		self::assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		self::assertSame(
			array(
				'play_order'  => Locations::ORDER_RANDOM,
				'music_order' => Locations::ORDER_SEQUENTIAL,
			),
			$saved->get_data(),
			'The screen list changes alone.'
		);
		$music = $this->call(
			'POST',
			'/content/play-order',
			array(
				'location_id' => $this->location,
				'music_order' => Locations::ORDER_RANDOM,
			)
		);
		self::assertSame( 200, $music->get_status() );
		self::assertSame( Locations::ORDER_RANDOM, $music->get_data()['music_order'] );
		$manifest = Schedule::manifest( $device, self::MONDAY );
		self::assertSame( array( Locations::ORDER_RANDOM, Locations::ORDER_RANDOM ), array( $manifest['order'], $manifest['music_order'] ) );
		self::assertSame( Locations::ORDER_RANDOM, ContentPage::data()['locations'][0]['music'] );

		self::assertSame( 400, $this->call( 'POST', '/content/play-order', array_merge( $body, array( 'play_order' => 'backwards' ) ) )->get_status() );
		self::assertSame( 400, $this->call( 'POST', '/content/play-order', array( 'location_id' => $this->location ) )->get_status(), 'A request names at least one list.' );
		self::assertSame( 404, $this->call( 'POST', '/content/play-order', array_merge( $body, array( 'location_id' => 999999 ) ) )->get_status() );
		self::assertSame( Locations::ORDER_RANDOM, Locations::find( $this->location )['play_order'] ?? null, 'A refused value saves nothing.' );
		self::assertInstanceOf( WP_Error::class, Locations::update( $this->location, array( 'music_order' => 'backwards' ) ) );
	}

	public function test_a_track_s_name_artist_and_album_are_corrected_in_the_media_library(): void {
		$music = $this->attachment( 'audio/mpeg', 4 * Media::MB, array( 'length' => 120, 'artist' => 'Band' ) );
		wp_update_post(
			array(
				'ID'         => $music,
				'post_title' => 'track-01',
			)
		);
		$id    = $this->item( array( 'kind' => 'music', 'attachment_id' => $music ) );
		$image = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );

		// A manager who may not edit the file is refused, and nothing is saved.
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$listed = $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_data()['items'][0];
		self::assertSame( array( 'track-01', 'Band', '' ), array( $listed['track_title'], $listed['track_artist'], $listed['track_album'] ) );
		$refused = $this->call( 'PATCH', '/content/' . $id, array( 'weekdays' => 2, 'track_title' => 'Song' ) );
		self::assertSame( 403, $refused->get_status() );
		self::assertSame( ContentItems::EVERY_DAY, ContentItems::find( $id )['weekdays'] ?? null );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$empty = $this->call( 'PATCH', '/content/' . $id, array( 'weekdays' => 2, 'track_title' => '  ' ) );
		self::assertSame( 400, $empty->get_status() );
		self::assertSame( 'track_title', $empty->get_data()['data']['column'] );
		self::assertSame( ContentItems::EVERY_DAY, ContentItems::find( $id )['weekdays'] ?? null, 'A refused name saves nothing.' );
		self::assertSame( 400, $this->call( 'PATCH', '/content/' . $id, array( 'track_title' => 'Song', 'track_album' => str_repeat( 'a', Media::TRACK_MAX + 1 ) ) )->get_status() );
		self::assertSame( 400, $this->call( 'PATCH', '/content/' . $image, array( 'track_title' => 'Song' ) )->get_status(), 'Only music has track details.' );

		$saved = $this->call( 'PATCH', '/content/' . $id, array( 'weekdays' => 2, 'track_title' => ' Song <b>(live)</b> ', 'track_artist' => '', 'track_album' => 'Tour' ) );
		self::assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		self::assertSame( 'Song (live)', $saved->get_data()['track_title'] );
		self::assertSame( 'Song (live)', get_the_title( $music ), 'The title is the file\'s own.' );
		self::assertSame( 2, $saved->get_data()['weekdays'] );
		self::assertSame( array( 'title' => 'Song (live)', 'artist' => '', 'album' => 'Tour' ), Media::track( $music ) );
		self::assertSame( 120, wp_get_attachment_metadata( $music )['length'], 'The rest of the metadata stays.' );

		$entry = Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['music'][0];
		self::assertSame( array( 'Song (live)', '', 'Tour' ), array( $entry['title'], $entry['artist'], $entry['album'] ) );
	}

	public function test_only_a_content_manager_reaches_the_routes(): void {
		$id = $this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		foreach ( array( 0, self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) ) as $user ) {
			wp_set_current_user( $user );
			self::assertContains( $this->call( 'GET', '/content', array( 'location_id' => $this->location ) )->get_status(), array( 401, 403 ) );
			self::assertContains( $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'page', 'url' => 'https://example.org/' ) )->get_status(), array( 401, 403 ) );
			self::assertContains( $this->call( 'DELETE', '/content/' . $id )->get_status(), array( 401, 403 ) );
			self::assertContains( $this->call( 'POST', '/content/order', array( 'location_id' => $this->location, 'ids' => array( $id ) ) )->get_status(), array( 401, 403 ) );
		}
		self::assertNotNull( ContentItems::find( $id ) );

		$manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		self::assertTrue( user_can( $manager, Roles::MANAGE_CONTENT ) );
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => 'administrator' ) ), Roles::MANAGE_CONTENT ) );
	}

	public function test_deleting_a_location_takes_its_content_only(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->item( array( 'kind' => 'image', 'attachment_id' => $this->image ) );
		$kept = ContentItems::insert( array( 'location_id' => $annex, 'kind' => 'image', 'attachment_id' => $this->image ) );
		self::assertIsInt( $kept );
		Locations::delete( $this->location );
		self::assertSame( array(), ContentItems::forLocation( $this->location ) );
		self::assertNotNull( ContentItems::find( $kept ) );
	}
}
