<?php
/**
 * A video's subtitles (#474): the upload rewritten as UTF-8 WebVTT, the cues,
 * the link by the video's name, the rules and the manifest.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Schedule;
use WaitCast\Content\Subtitles;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \WaitCast\Content\Subtitles
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Rest\ContentController
 */
final class SubtitlesTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private const SRT = "1\r\n00:00:01,000 --> 00:00:03,500\r\n<i>Welcome</i> to the\r\nreception\r\n\r\n2\r\n00:00:04,000 --> 00:00:06,000\r\n{\\an8}Take a ticket\r\n";

	private int $location;

	private int $video;

	/**
	 * Temporary files a test wrote.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->video    = self::factory()->attachment->create_upload_object( dirname( __DIR__ ) . '/fixtures/media/h264.mp4' );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the test's own temporary file.
			}
		}
		parent::tear_down();
	}

	/**
	 * A subtitle file of the Media Library.
	 *
	 * @param string $name  Its file name.
	 * @param string $text  Its WebVTT text.
	 */
	private function subtitle( string $name, string $text = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n" ): int {
		$dir  = wp_upload_dir()['path'];
		$path = $dir . '/' . $name;
		file_put_contents( $path, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture in the uploads folder.
		$this->files[] = $path;
		$id            = self::factory()->attachment->create_object( $path, 0, array( 'post_mime_type' => Subtitles::MIME ) );
		update_attached_file( $id, $path );
		return $id;
	}

	/**
	 * A temporary upload, as `$_FILES` holds it.
	 *
	 * @return array<string, mixed>
	 */
	private function upload( string $name, string $body ): array {
		$tmp = (string) wp_tempnam( $name );
		file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the test's own temporary file.
		$this->files[] = $tmp;
		return array(
			'name'     => $name,
			'type'     => 'text/plain',
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $body ),
		);
	}

	/**
	 * Send a request as the current user.
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	private function manager(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_an_srt_in_latin_1_becomes_utf_8_webvtt(): void {
		$vtt = Subtitles::toVtt( "\xEF\xBB\xBF" . mb_convert_encoding( self::SRT . "\r\n3\r\n00:00:07,000 --> 00:00:08,000\r\nAté já\r\n", 'Windows-1252', 'UTF-8' ) );
		self::assertIsString( $vtt );
		self::assertStringStartsWith( "WEBVTT\n\n1\n00:00:01.000 --> 00:00:03.500\n", $vtt );
		self::assertStringContainsString( 'Até já', $vtt );
		self::assertTrue( mb_check_encoding( $vtt, 'UTF-8' ) );
		self::assertStringNotContainsString( "\r", $vtt );
		self::assertSame( "WEBVTT\n\n00:01.000 --> 00:02.000\nHi\n", Subtitles::toVtt( "WEBVTT\r\n\r\n00:01.000 --> 00:02.000\r\nHi" ), 'A WebVTT file keeps its shape.' );
		self::assertNull( Subtitles::toVtt( "Just some notes\nwith no timing" ), 'A file with no cue is no subtitle.' );
	}

	public function test_a_cue_is_plain_text_of_two_lines_at_most(): void {
		$cues = Subtitles::cues( (string) Subtitles::toVtt( self::SRT . "\n3\n01:00:00,000 --> 01:00:02,250\nOne\nTwo\nThree &amp; four\n\n4\n00:00:09,000 --> 00:00:09,000\nNo time\n" ) );
		self::assertSame(
			array(
				array( 1.0, 3.5, "Welcome to the\nreception" ),
				array( 4.0, 6.0, 'Take a ticket' ),
				array( 3600.0, 3602.25, "One\nTwo Three & four" ),
			),
			$cues,
			'Tags and positioning go, a third line joins the second, and a cue that lasts nothing is left out.'
		);
	}

	public function test_a_content_manager_upload_is_rewritten_and_anyone_else_is_left_alone(): void {
		$file = $this->upload( 'class.srt', self::SRT );
		self::assertSame( $file, Subtitles::prefilter( $file ), 'Without the capability, WordPress decides.' );

		$this->manager();
		$done = Subtitles::prefilter( $file );
		self::assertSame( 'class.vtt', $done['name'] );
		self::assertSame( Subtitles::MIME, $done['type'] );
		self::assertSame( 0, $done['error'] );
		$stored = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the test's own temporary file.
		self::assertStringStartsWith( 'WEBVTT', $stored );
		self::assertSame( strlen( $stored ), $done['size'] );
		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $done['name'] );
		self::assertSame( Subtitles::MIME, $checked['type'], 'WordPress takes the rewritten file as WebVTT.' );

		self::assertSame( $this->upload( 'photo.jpg', 'x' )['name'], Subtitles::prefilter( $this->upload( 'photo.jpg', 'x' ) )['name'], 'Only subtitle files are touched.' );
		self::assertIsString( Subtitles::prefilter( $this->upload( 'notes.srt', 'no cues here' ) )['error'] );
		self::assertIsString( Subtitles::prefilter( $this->upload( 'long.vtt', str_repeat( 'a', Subtitles::MAX_BYTES + 1 ) ) )['error'], 'A file over the limit is refused.' );
	}

	public function test_the_subtitle_named_as_the_video_is_found(): void {
		$base = Subtitles::baseName( $this->video );
		self::assertNull( Subtitles::match( $this->video ) );
		$this->subtitle( 'other.vtt' );
		$older = $this->subtitle( $base . '.vtt' );
		self::assertSame( $older, Subtitles::match( $this->video ) );
		self::assertTrue( Subtitles::matches( $this->video, $older ) );
		self::assertFalse( Subtitles::matches( $this->video, $this->subtitle( 'another.vtt' ) ) );
	}

	public function test_only_a_video_takes_a_subtitle_file_and_its_choices(): void {
		$vtt = $this->subtitle( 'any.vtt' );
		$ok  = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video, 'subtitle_id' => $vtt, 'subtitle_color' => 'yellow', 'subtitle_size' => 'large', 'subtitle_when' => 'muted' ) );
		self::assertIsInt( $ok );

		$image  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$refuse = static function ( array $row ): string {
			$result = ContentItems::insert( $row );
			self::assertInstanceOf( WP_Error::class, $result, (string) wp_json_encode( $row ) );
			return (string) ( $result->get_error_data()['column'] ?? '' );
		};
		self::assertSame( 'subtitle_id', $refuse( array( 'location_id' => $this->location, 'kind' => 'image', 'attachment_id' => $image, 'subtitle_id' => $vtt ) ) );
		self::assertSame( 'subtitle_id', $refuse( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video, 'subtitle_id' => $image ) ), 'Only a WebVTT file is a subtitle.' );
		self::assertSame( 'subtitle_color', $refuse( array( 'location_id' => $this->location, 'kind' => 'image', 'attachment_id' => $image, 'subtitle_size' => 'large' ) ) );
		self::assertSame( 'subtitle_color', $refuse( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video, 'subtitle_color' => 'red' ) ) );
	}

	public function test_a_new_video_takes_its_named_subtitle_and_a_choice_by_hand_stays(): void {
		$named = $this->subtitle( Subtitles::baseName( $this->video ) . '.vtt' );
		$other = $this->subtitle( 'other.vtt' );
		$this->manager();
		$added = $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video ) );
		self::assertSame( 201, $added->get_status(), (string) wp_json_encode( $added->get_data() ) );
		self::assertSame( $named, $added->get_data()['subtitle_id'] );
		self::assertTrue( $added->get_data()['subtitle_match'], 'The form says it was found by the name.' );
		self::assertSame( basename( (string) get_attached_file( $named ) ), $added->get_data()['subtitle_name'] );

		$id      = (int) $added->get_data()['id'];
		$changed = $this->call( 'POST', '/content/' . $id, array( 'subtitle_id' => $other ) );
		self::assertSame( $other, $changed->get_data()['subtitle_id'] );
		self::assertFalse( $changed->get_data()['subtitle_match'] );
		self::assertSame( $other, $this->call( 'POST', '/content/' . $id, array( 'video_sound' => 1 ) )->get_data()['subtitle_id'] ?? null, 'A later save never links by the name again.' );

		$none = $this->call( 'POST', '/content', array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video, 'subtitle_id' => 0 ) );
		self::assertNull( $none->get_data()['subtitle_id'], 'Asking for none is kept.' );
		self::assertSame( '', $none->get_data()['subtitle_name'] );
	}

	public function test_the_manifest_carries_the_cues_and_how_to_draw_them(): void {
		$vtt  = $this->subtitle( 'cues.vtt', (string) Subtitles::toVtt( self::SRT ) );
		$item = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video, 'subtitle_id' => $vtt, 'subtitle_color' => 'yellow', 'subtitle_when' => 'muted' ) );
		$bare = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => 'video', 'attachment_id' => $this->video ) );
		self::assertIsInt( $item );
		self::assertIsInt( $bare );
		$items = array_column( Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::MONDAY )['items'], null, 'id' );
		self::assertSame(
			array(
				'cues'  => array( array( 1.0, 3.5, "Welcome to the\nreception" ), array( 4.0, 6.0, 'Take a ticket' ) ),
				'color' => 'yellow',
				'size'  => 'normal',
				'when'  => 'muted',
			),
			$items[ $item ]['subtitles']
		);
		self::assertArrayNotHasKey( 'subtitles', $items[ $bare ] );

		unlink( (string) get_attached_file( $vtt ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the test's own fixture.
		$items = array_column( Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::MONDAY )['items'], null, 'id' );
		self::assertArrayNotHasKey( 'subtitles', $items[ $item ], 'A file gone shows nothing.' );
	}
}
