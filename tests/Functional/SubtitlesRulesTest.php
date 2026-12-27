<?php
/**
 * Subtitle files at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Subtitles;
use WP_UnitTestCase;

/**
 * What a video's subtitles (#838) rely on at their edges: an upload exactly
 * at the limit and one with no file, an extension in capitals, a file with
 * blank lines around it, timings as SRT and WebVTT write them, the cue
 * limit, entities and spaces in a line, and what counts as a subtitle file.
 *
 * @covers \WaitCast\Content\Subtitles
 */
final class SubtitlesRulesTest extends WP_UnitTestCase {

	/**
	 * Temporary files a test wrote.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	/**
	 * A temporary file holding a body.
	 */
	private function temp( string $body ): string {
		$tmp = (string) wp_tempnam( 'subtitle' );
		file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the test's own temporary file.
		$this->files[] = $tmp;
		return $tmp;
	}

	/**
	 * A WebVTT body of one cue padded to exactly a number of bytes.
	 */
	private static function sized( int $bytes ): string {
		$head = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n";
		return $head . str_repeat( 'a', $bytes - strlen( $head ) - 1 ) . "\n";
	}

	public function test_an_upload_at_the_limit_is_read_and_one_without_a_file_is_refused(): void {
		$body = self::sized( Subtitles::MAX_BYTES );
		self::assertSame( Subtitles::MAX_BYTES, strlen( $body ) );
		$done = Subtitles::prefilter(
			array(
				'name'     => 'Talk.VTT',
				'tmp_name' => $this->temp( $body ),
			)
		);
		self::assertArrayNotHasKey( 'error', $done, 'Exactly the limit, with the extension in capitals.' );
		self::assertSame( 'Talk.vtt', $done['name'] );
		self::assertSame( Subtitles::MIME, $done['type'] );

		$none = Subtitles::prefilter( array( 'name' => 'talk.srt' ) );
		self::assertStringStartsWith( 'A subtitle file can be up to', $none['error'] ?? '' );
		$gone = Subtitles::prefilter( array( 'name' => 'talk.srt', 'tmp_name' => get_temp_dir() . 'gone-' . wp_rand() . '.srt' ) );
		self::assertStringStartsWith( 'A subtitle file can be up to', $gone['error'] ?? '', 'A file that is not there.' );

		$over = Subtitles::prefilter(
			array(
				'name'     => 'talk.srt',
				'tmp_name' => $this->temp( str_repeat( 'a', Subtitles::MAX_BYTES + 1 ) ),
			)
		);
		self::assertStringStartsWith( 'A subtitle file can be up to', $over['error'] ?? '', 'The size is named, not the missing cues.' );
	}

	public function test_blank_lines_around_a_file_are_dropped(): void {
		self::assertSame( "WEBVTT\n\n00:01.000 --> 00:02.000\nHi\n", Subtitles::toVtt( "\n\nWEBVTT\n\n00:01.000 --> 00:02.000\nHi\n\n\n" ) );
	}

	public function test_timings_are_read_as_both_formats_write_them(): void {
		self::assertSame(
			array(
				array( 1.5, 2.0, 'One' ),
				array( 3723.25, 3724.0, 'Two' ),
				array( 123.0, 124.5, 'Three' ),
			),
			Subtitles::cues( "WEBVTT\r\n\r\n00:00:01,500 --> 00:00:02,000\r\nOne\r\n\r\n01:02:03.250 --> 01:02:04.000\r\nTwo\r\n\r\n02:03.000 --> 02:04.500\r\nThree" )
		);
	}

	public function test_a_cue_that_is_not_a_cue_is_skipped_and_the_next_still_read(): void {
		self::assertSame(
			array( array( 3.0, 4.0, 'Kept' ) ),
			Subtitles::cues( "WEBVTT\n\nNote 00:00:01.000 --> 00:00:02.000\nShifted\n\n00:00:02.000 --> 00:00:02.000\nNo time\n\n00:00:03.000 --> 00:00:04.000\nKept" )
		);
	}

	public function test_no_more_cues_than_the_limit_are_read(): void {
		$vtt = "WEBVTT\n";
		for ( $i = 0; $i <= Subtitles::MAX_CUES; $i++ ) {
			$vtt .= "\n" . gmdate( 'H:i:s', $i ) . '.000 --> ' . gmdate( 'H:i:s', $i ) . ".500\nCue\n";
		}
		self::assertCount( Subtitles::MAX_CUES, Subtitles::cues( $vtt ) );
	}

	public function test_a_line_decodes_every_entity_and_loses_its_spaces(): void {
		self::assertSame( array( array( 1.0, 2.0, "It's" ) ), Subtitles::cues( "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nIt&apos;s &#32;" ) );
	}

	public function test_only_an_attachment_of_the_type_is_a_subtitle_file_and_one_at_the_limit_is_read(): void {
		$post = self::factory()->post->create( array( 'post_mime_type' => Subtitles::MIME ) );
		self::assertFalse( Subtitles::is( $post ), 'A post with the type is not a file.' );

		$path = wp_upload_dir()['path'] . '/limit-' . wp_rand() . '.vtt';
		file_put_contents( $path, self::sized( Subtitles::MAX_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture in the uploads folder.
		$this->files[] = $path;
		$id            = self::factory()->attachment->create_object( $path, 0, array( 'post_mime_type' => Subtitles::MIME ) );
		update_attached_file( $id, $path );
		self::assertCount( 1, Subtitles::forAttachment( $id ) );
	}
}
