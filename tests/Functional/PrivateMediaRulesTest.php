<?php
/**
 * The panels-only folder's rules, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\PrivateMedia;
use WP_Error;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the panels-only folder (#255) does at its edges (#832): the deny rule
 * it never overwrites, the measure's request and what counts as exposed,
 * when a measure is due, the modal's addresses, the route's refusals, and a
 * move with a missing size, an upper-case extension and an original image.
 *
 * @covers \WaitCast\Content\PrivateMedia
 */
final class PrivateMediaRulesTest extends WP_UnitTestCase {

	private int $manager;
	private int $visitor;

	/**
	 * The probe's requests: address and arguments.
	 *
	 * @var list<array{0: string, 1: array<string, mixed>}>
	 */
	private array $asked = array();

	/**
	 * The word in the probe when it was asked.
	 */
	private string $word = '';

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->manager = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->visitor = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->asked   = array();
		$this->word    = '';
	}

	public function tear_down(): void {
		PrivateMedia::undivert();
		delete_option( PrivateMedia::CHECK_OPTION );
		parent::tear_down();
	}

	/**
	 * Answer the probe with a status and a body, noting the request.
	 *
	 * @param int|string $code The status, as the transport gives it.
	 * @param bool       $echo Whether the body carries the probe's word.
	 */
	private function answer( int|string $code, bool $echo ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $code, $echo ) {
				unset( $pre );
				$this->asked[] = array( $url, $args );
				$this->word    = (string) file_get_contents( PrivateMedia::path() . '/' . PrivateMedia::PROBE );
				return array(
					'headers'  => array(),
					'body'     => $echo ? 'x' . $this->word . 'x' : 'Forbidden',
					'response' => array(
						'code'    => $code,
						'message' => '',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	/**
	 * Whether the measure is loaded on every request.
	 */
	private static function autoloaded(): bool {
		wp_cache_delete( 'alloptions', 'options' );
		return array_key_exists( PrivateMedia::CHECK_OPTION, wp_load_alloptions() );
	}

	/**
	 * Remove the folder's rule and index.
	 */
	private static function unprotect(): void {
		PrivateMedia::protect( PrivateMedia::path() );
		wp_delete_file( PrivateMedia::path() . '/.htaccess' );
		wp_delete_file( PrivateMedia::path() . '/index.php' );
	}

	/**
	 * A public picture whose file names end in upper case.
	 */
	private function upperCaseImage(): int {
		$copy = get_temp_dir() . 'Poster' . wp_rand() . '.JPG';
		copy( DIR_TESTDATA . '/images/canola.jpg', $copy );
		$id = self::factory()->attachment->create_upload_object( $copy );
		wp_delete_file( $copy );
		return $id;
	}

	public function test_the_folder_gets_its_rule_and_index_once_and_never_has_them_overwritten(): void {
		self::unprotect();
		PrivateMedia::protect( PrivateMedia::path() );
		self::assertFileExists( PrivateMedia::path() . '/.htaccess' );
		self::assertFileExists( PrivateMedia::path() . '/index.php' );

		file_put_contents( PrivateMedia::path() . '/.htaccess', 'Require all denied # edited' );
		PrivateMedia::protect( PrivateMedia::path() );
		self::assertSame( 'Require all denied # edited', file_get_contents( PrivateMedia::path() . '/.htaccess' ), 'A rule the site edited stays.' );
		self::unprotect();
	}

	public function test_the_measure_asks_the_folder_once_without_following_and_protects_it_first(): void {
		self::unprotect();
		add_option( PrivateMedia::CHECK_OPTION, array( 'state' => PrivateMedia::UNKNOWN, 'at' => 0 ), '', 'yes' );
		$this->answer( 403, false );

		self::assertSame( PrivateMedia::PROTECTED, PrivateMedia::check( 1000 ) );
		self::assertFileExists( PrivateMedia::path() . '/.htaccess', 'The rule is written before the probe.' );
		self::assertCount( 1, $this->asked );
		self::assertSame( untrailingslashit( wp_upload_dir()['baseurl'] ) . '/' . PrivateMedia::FOLDER . '/' . PrivateMedia::PROBE, $this->asked[0][0] );
		self::assertSame( 10, $this->asked[0][1]['timeout'] );
		self::assertSame( 0, $this->asked[0][1]['redirection'] );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $this->word, 'A random word of eight bytes.' );
		self::assertFalse( self::autoloaded(), 'The measure is not loaded on every request.' );
	}

	public function test_only_a_200_carrying_the_word_is_exposed(): void {
		$this->answer( 403, true );
		self::assertSame( PrivateMedia::PROTECTED, PrivateMedia::check( 1000 ), 'A refusal that quotes the word.' );
		remove_all_filters( 'pre_http_request' );

		$this->answer( 200, false );
		self::assertSame( PrivateMedia::PROTECTED, PrivateMedia::check( 1000 ), 'A page that is not the file.' );
		remove_all_filters( 'pre_http_request' );

		$this->answer( '200', true );
		self::assertSame( PrivateMedia::EXPOSED, PrivateMedia::check( 1000 ), 'A status the transport gives as text.' );
	}

	public function test_a_measure_is_due_exactly_when_its_time_has_passed_and_a_new_file_keeps_it_out_of_the_autoload(): void {
		PrivateMedia::protect( PrivateMedia::path() );
		$this->answer( 403, false );
		PrivateMedia::refresh( 5000 );
		PrivateMedia::refresh( 5000 + PrivateMedia::CHECK_EVERY );
		self::assertSame( 5000 + PrivateMedia::CHECK_EVERY, PrivateMedia::lastCheck()['at'] ?? null );

		update_option( PrivateMedia::CHECK_OPTION, array( 'state' => PrivateMedia::PROTECTED, 'at' => 9 ), true );
		PrivateMedia::divert();
		self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		self::assertSame( 0, PrivateMedia::lastCheck()['at'] ?? null );
		self::assertFalse( self::autoloaded() );
	}

	public function test_a_file_is_served_only_while_marked_and_named(): void {
		PrivateMedia::divert();
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		$main = wp_basename( (string) get_attached_file( $id ) );
		self::assertSame( (string) get_attached_file( $id ), PrivateMedia::file( $id, $main ), 'The main file by its name.' );
		self::assertNull( PrivateMedia::file( $id, '' ) );
		$meta = wp_get_attachment_metadata( $id );
		unset( $meta['width'] );
		wp_update_attachment_metadata( $id, $meta );
		self::assertSame( (string) get_attached_file( $id ), PrivateMedia::file( $id, $main ), 'A file with no sizes, as a video, by its own name.' );

		delete_post_meta( $id, PrivateMedia::META );
		self::assertNull( PrivateMedia::file( $id, $main ), 'A file in the folder that lost its mark.' );
	}

	public function test_a_file_keeps_every_field_but_its_name(): void {
		$file = array(
			'name'     => 'Poster.JPG',
			'tmp_name' => '/tmp/x',
			'size'     => 4,
		);
		self::assertSame( $file, PrivateMedia::prefilter( $file ) );

		$_POST[ PrivateMedia::PARAM ] = '1';
		wp_set_current_user( $this->manager );
		$sent = PrivateMedia::prefilter( $file );
		unset( $_POST[ PrivateMedia::PARAM ] );
		self::assertSame( array( 'tmp_name' => '/tmp/x', 'size' => 4 ), array_diff_key( $sent, array( 'name' => true ) ), 'A file sent to the folder keeps every other field.' );
	}

	public function test_the_modal_points_only_real_addresses_at_the_preview(): void {
		PrivateMedia::divert();
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		wp_set_current_user( $this->manager );
		$post = get_post( $id );

		$answer = PrivateMedia::forModal(
			array(
				'url'   => '',
				'sizes' => array(
					'odd'   => 'x',
					'empty' => array( 'width' => 1 ),
					'thumb' => array( 'url' => 'https://example.org/a.jpg' ),
				),
			),
			$post
		);
		self::assertSame( '', $answer['url'] );
		self::assertSame( 'x', $answer['sizes']['odd'] );
		self::assertSame( array( 'width' => 1 ), $answer['sizes']['empty'] );
		self::assertStringContainsString( '/content/media/' . $id, rawurldecode( $answer['sizes']['thumb']['url'] ) );

		$none = PrivateMedia::forModal( array( 'sizes' => 'x' ), $post );
		self::assertSame( array( 'sizes' => 'x', 'waitcastPanelsOnly' => true ), $none );
	}

	public function test_a_hidden_attachment_reads_as_a_missing_one(): void {
		PrivateMedia::divert();
		$id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		wp_set_current_user( $this->visitor );
		$answer = PrivateMedia::restItem( new WP_REST_Response( array( 'id' => $id ) ), get_post( $id ) );
		self::assertSame( 'rest_post_invalid_id', $answer->get_data()['code'] );
		self::assertSame( array( 'status' => 404 ), $answer->get_data()['data'] );

		$query = array(
			'post_type' => 'attachment',
			'orderby'   => 'date',
		);
		wp_set_current_user( $this->manager );
		$_REQUEST['query'] = array();
		self::assertSame( $query, PrivateMedia::modalQuery( $query ) );
		unset( $_REQUEST['query'] );
	}

	public function test_the_attachment_page_answers_404_only_to_a_visitor_on_a_hidden_file(): void {
		$codes = array();
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$codes ) {
				$codes[] = $code;
				return $header;
			},
			10,
			2
		);
		PrivateMedia::divert();
		$hidden = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		PrivateMedia::undivert();
		$public = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		$this->go_to( (string) get_attachment_link( $public ) );
		PrivateMedia::attachmentPage();
		self::assertFalse( is_404(), 'A public file.' );

		wp_set_current_user( $this->manager );
		$this->go_to( (string) get_attachment_link( $hidden ) );
		PrivateMedia::attachmentPage();
		self::assertFalse( is_404(), 'Who manages content.' );

		wp_set_current_user( $this->visitor );
		$this->go_to( (string) get_attachment_link( $hidden ) );
		$codes = array();
		PrivateMedia::attachmentPage();
		self::assertTrue( is_404() );
		self::assertSame( array( 404 ), $codes );
	}

	public function test_a_move_answers_with_its_status_and_protects_the_folder(): void {
		$id = $this->upperCaseImage();
		update_option( PrivateMedia::CHECK_OPTION, array( 'state' => PrivateMedia::EXPOSED, 'at' => 1 ), false );
		$exposed = PrivateMedia::move( $id );
		self::assertInstanceOf( WP_Error::class, $exposed );
		self::assertSame( array( 'status' => 409 ), $exposed->get_error_data() );
		delete_option( PrivateMedia::CHECK_OPTION );

		$gone = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_delete_file( (string) get_attached_file( $gone ) );
		$missing = PrivateMedia::move( $gone );
		self::assertInstanceOf( WP_Error::class, $missing );
		self::assertSame( array( 'status' => 404 ), $missing->get_error_data() );

		self::unprotect();
		self::assertTrue( PrivateMedia::move( $id ) );
		self::assertFileExists( PrivateMedia::path() . '/.htaccess', 'The rule is written before a file arrives.' );
	}

	public function test_a_move_skips_a_size_without_a_file_and_takes_the_original_in_lower_case(): void {
		$id     = $this->upperCaseImage();
		$main   = (string) get_attached_file( $id );
		$source = dirname( $main );
		copy( $main, $source . '/Original' . $id . '.JPG' );
		$meta                    = wp_get_attachment_metadata( $id );
		$meta['original_image']  = 'Original' . $id . '.JPG';
		$meta['sizes']['ghost']  = array( 'file' => 'gone-' . $id . '.jpg' );
		$meta['sizes']['broken'] = array( 'width' => 1 );
		wp_update_attachment_metadata( $id, $meta );

		self::assertTrue( PrivateMedia::move( $id ) );
		$moved = wp_get_attachment_metadata( $id );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{24}\.jpg$/', wp_basename( (string) get_attached_file( $id ) ), 'The extension is lower case.' );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{24}\.jpg$/', $moved['original_image'] );
		self::assertFileExists( PrivateMedia::path() . '/' . $moved['original_image'] );
		self::assertFileDoesNotExist( $source . '/Original' . $id . '.JPG' );
		self::assertSame( 'gone-' . $id . '.jpg', $moved['sizes']['ghost']['file'], 'A size with no file is left as it was.' );
	}
}
