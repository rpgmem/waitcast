<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
use WaitCast\Content\PdfPages;
use WaitCast\Content\PrivateMedia;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use WP_Error;
use WP_Query;
use WP_UnitTestCase;

/**
 * A PDF played as its pages (#650): the conversion into one picture per
 * page, its limits and refusals, the pages hidden from the listings, kept
 * with their PDF when it goes panels only or is deleted, converted again
 * when the file changes, and played in a row by the manifest.
 *
 * @covers \WaitCast\Content\PdfPages
 * @covers \WaitCast\Content\Media
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Content\PrivateMedia
 * @covers \WaitCast\Rest\ContentController
 */
final class PdfPagesTest extends WP_UnitTestCase {

	private int $location;
	private int $panel;

	/**
	 * Files this test wrote outside the uploads the factory cleans.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( \Imagick::class ) ) {
			self::markTestSkipped( 'Imagick is not loaded.' );
		}
		delete_option( PdfPages::CHECK_OPTION );
		wp_unschedule_hook( PdfPages::EVENT );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		if ( ! PdfPages::available( time() ) ) {
			self::markTestSkipped( 'This server cannot read a PDF.' );
		}
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a file this test wrote.
			}
		}
		delete_option( PdfPages::CHECK_OPTION );
		wp_unschedule_hook( PdfPages::EVENT );
		PrivateMedia::undivert();
		$this->clearSignals();
		parent::tear_down();
	}

	/**
	 * Empty the signal folder and what this request marked.
	 */
	private function clearSignals(): void {
		Signal::flush();
		$files = glob( Signal::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the test's own signals.
		}
	}

	/**
	 * A PDF of Letter pages, with a proper cross-reference table.
	 *
	 * @param int $count How many pages.
	 */
	private function pdf( int $count ): string {
		$objects = array( '<</Type/Catalog/Pages 2 0 R>>' );
		$kids    = array();
		for ( $page = 0; $page < $count; $page++ ) {
			$kids[] = ( 3 + $page ) . ' 0 R';
		}
		$objects[] = '<</Type/Pages/Kids[' . implode( ' ', $kids ) . ']/Count ' . $count . '>>';
		for ( $page = 0; $page < $count; $page++ ) {
			$objects[] = '<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>';
		}
		$body    = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $index => $object ) {
			$offsets[] = strlen( $body );
			$body     .= ( $index + 1 ) . " 0 obj\n" . $object . "\nendobj\n";
		}
		$xref  = strlen( $body );
		$body .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$body .= sprintf( "%010d 00000 n \n", $offset );
		}
		return $body . 'trailer<</Size ' . ( count( $objects ) + 1 ) . "/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF\n";
	}

	/**
	 * A PDF in the Media Library.
	 *
	 * @param string $body    Its bytes.
	 * @param bool   $private Whether it is uploaded panels only.
	 */
	private function upload( string $body, bool $private = false ): int {
		$file          = get_temp_dir() . 'waitcast-' . wp_generate_password( 8, false ) . '.pdf';
		$this->files[] = $file;
		file_put_contents( $file, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture.
		if ( $private ) {
			PrivateMedia::divert();
		}
		$id = self::factory()->attachment->create_upload_object( $file );
		PrivateMedia::undivert();
		self::assertSame( 'application/pdf', get_post_mime_type( $id ) );
		return $id;
	}

	/**
	 * A PDF item at the location.
	 *
	 * @param int $pdf The PDF.
	 * @return int|WP_Error
	 */
	private function item( int $pdf ): int|WP_Error {
		return ContentItems::insert(
			array(
				'location_id'   => $this->location,
				'kind'          => ContentItems::KIND_PDF,
				'attachment_id' => $pdf,
			)
		);
	}

	/**
	 * The panel's manifest entries.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function entries(): array {
		return Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) )['items'];
	}

	public function test_a_saved_pdf_becomes_one_picture_per_page_played_in_a_row(): void {
		$pdf  = $this->upload( $this->pdf( 3 ) );
		$item = $this->item( $pdf );
		self::assertIsInt( $item );

		$pages = PdfPages::ids( $pdf );
		self::assertCount( 3, $pages );
		foreach ( $pages as $number => $page ) {
			self::assertSame( 'image/jpeg', get_post_mime_type( $page ) );
			self::assertSame( $pdf, wp_get_post_parent_id( $page ) );
			self::assertSame( (string) $pdf, get_post_meta( $page, PdfPages::PAGE_META, true ) );
			$size = getimagesize( (string) get_attached_file( $page ) );
			self::assertIsArray( $size );
			self::assertSame( 'image/jpeg', $size['mime'] );
			self::assertSame( PdfPages::SIDE, max( $size[0], $size[1] ), 'A Letter page is drawn sharp, then brought to the longest side.' );
			self::assertLessThan( $size[1], $size[0], 'A portrait page stays portrait.' );
			self::assertSame( array(), wp_get_attachment_metadata( $page )['sizes'], 'No sub-sizes are made.' );
			self::assertStringEndsWith( '-page-' . ( $number + 1 ) . '.jpg', (string) get_attached_file( $page ) );
		}

		$entries = $this->entries();
		self::assertCount( 3, $entries );
		foreach ( $entries as $number => $entry ) {
			self::assertSame( $item, $entry['id'] );
			self::assertSame( ContentItems::KIND_PDF, $entry['kind'] );
			self::assertSame(
				array(
					'index' => $number + 1,
					'of'    => 3,
				),
				$entry['page']
			);
			self::assertSame( Media::IMAGE_SECONDS, $entry['seconds'] );
			self::assertSame( wp_get_attachment_url( $pages[ $number ] ), $entry['url'] );
		}
		self::assertSame( Kinds::COUNTS_RUN, Schedule::manifest( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) )['counts'][ ContentItems::KIND_PDF ] ?? null );

		$again = PdfPages::ensure( $pdf );
		self::assertTrue( $again );
		self::assertSame( $pages, PdfPages::ids( $pdf ), 'Pages of the file as it is are not drawn again.' );
	}

	public function test_a_pdf_over_the_page_limit_is_refused_and_makes_nothing(): void {
		$pdf    = $this->upload( $this->pdf( PdfPages::MAX_PAGES + 1 ) );
		$refuse = $this->item( $pdf );

		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( 'waitcast_pdf_pages', $refuse->get_error_code() );
		self::assertStringContainsString( (string) ( PdfPages::MAX_PAGES + 1 ), $refuse->get_error_message() );
		self::assertSame( array(), PdfPages::ids( $pdf ) );
		self::assertSame( array(), get_children( array( 'post_parent' => $pdf, 'post_type' => 'attachment' ) ) );

		self::assertIsInt( $this->item( $this->upload( $this->pdf( PdfPages::MAX_PAGES ) ) ), 'The limit itself is allowed.' );
	}

	public function test_a_damaged_pdf_or_a_server_without_a_reader_is_refused(): void {
		$damaged = $this->upload( "%PDF-1.4\nthis is not a document\n" );
		$refuse  = $this->item( $damaged );
		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( 'waitcast_pdf_unreadable', $refuse->get_error_code() );

		$pdf = $this->upload( $this->pdf( 1 ) );
		update_option(
			PdfPages::CHECK_OPTION,
			array(
				'ok' => false,
				'at' => time(),
			)
		);
		$refuse = $this->item( $pdf );
		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( 'waitcast_pdf_unavailable', $refuse->get_error_code() );
		self::assertSame( PdfPages::unavailable(), $refuse->get_error_message() );

		update_option(
			PdfPages::CHECK_OPTION,
			array(
				'ok' => false,
				'at' => time() - PdfPages::CHECK_EVERY,
			)
		);
		self::assertTrue( PdfPages::available( time() ), 'An old measure is taken again.' );
		self::assertTrue( get_option( PdfPages::CHECK_OPTION )['ok'] );
	}

	public function test_only_a_pdf_of_its_size_is_a_pdf_item(): void {
		$image  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$refuse = Media::check( $image, ContentItems::KIND_PDF );
		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( 'waitcast_media_type', $refuse->get_error_code() );

		$pdf = $this->upload( $this->pdf( 1 ) );
		$big = static fn( $meta ) => array( 'filesize' => Media::PDF_BYTES + 1 ) + (array) $meta;
		add_filter( 'wp_get_attachment_metadata', $big );
		$refuse = Media::check( $pdf, ContentItems::KIND_PDF );
		remove_filter( 'wp_get_attachment_metadata', $big );
		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( array(), PdfPages::ids( $pdf ), 'A file too large is not converted.' );
	}

	public function test_a_changed_file_is_converted_again_in_the_background(): void {
		$pdf = $this->upload( $this->pdf( 2 ) );
		self::assertIsInt( $this->item( $pdf ) );
		$old = PdfPages::ids( $pdf );

		file_put_contents( (string) get_attached_file( $pdf ), $this->pdf( 3 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the file replaced.
		self::assertCount( 2, $this->entries(), 'The old pages play while the new ones are made.' );
		self::assertNotFalse( wp_next_scheduled( PdfPages::EVENT, array( $pdf ) ) );

		$this->clearSignals();
		do_action( PdfPages::EVENT, $pdf );
		self::assertCount( 3, PdfPages::ids( $pdf ) );
		foreach ( $old as $page ) {
			self::assertNull( get_post( $page ), 'The old pages go.' );
		}
		Signal::flush();
		self::assertFileExists( Signal::path() . '/' . Signal::name( $this->location, Signal::CONTENT ) . '.txt', 'The panels read their content again.' );
		self::assertCount( 3, $this->entries() );

		wp_unschedule_hook( PdfPages::EVENT );
		wp_delete_attachment( PdfPages::ids( $pdf )[1], true );
		$left = $this->entries();
		self::assertCount( 2, $left, 'A page deleted by hand is left out.' );
		self::assertSame( array( 2, 2 ), array_column( array_column( $left, 'page' ), 'of' ), 'The count is of the pages played.' );
		self::assertNotFalse( wp_next_scheduled( PdfPages::EVENT, array( $pdf ) ), 'And the PDF is drawn again.' );
	}

	public function test_a_page_that_fails_takes_back_the_pages_made_before_it(): void {
		$pdf  = $this->upload( $this->pdf( 3 ) );
		$fail = static fn( bool $empty, array $post ): bool => $empty || str_ends_with( (string) $post['post_title'], ', page 2' );
		add_filter( 'wp_insert_post_empty_content', $fail, 10, 2 );
		$refuse = $this->item( $pdf );
		remove_filter( 'wp_insert_post_empty_content', $fail, 10 );

		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( 'waitcast_pdf_unreadable', $refuse->get_error_code() );
		self::assertSame( array(), get_children( array( 'post_parent' => $pdf, 'post_type' => 'attachment' ) ), 'Page 1 went with the failure.' );
		self::assertSame( array(), PdfPages::ids( $pdf ) );
	}

	public function test_the_pages_go_with_their_pdf_and_stay_out_of_the_listings(): void {
		$pdf = $this->upload( $this->pdf( 2 ) );
		self::assertIsInt( $this->item( $pdf ) );
		$pages = PdfPages::ids( $pdf );

		$listed = get_posts( PdfPages::hide( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'numberposts' => -1 ) ) );
		self::assertContains( $pdf, $listed );
		self::assertSame( array(), array_intersect( $pages, $listed ) );
		$rest = apply_filters( 'rest_attachment_query', array(), null );
		self::assertContains( PdfPages::hide( array() )['meta_query'][0], $rest['meta_query'], 'The REST listing leaves them out too.' );

		$GLOBALS['pagenow'] = 'upload.php';
		set_current_screen( 'upload' );
		$query = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the main query of the list view.
		PdfPages::hideInList( $query );
		self::assertSame( PdfPages::PAGE_META, $query->get( 'meta_query' )[0]['key'] );
		$other = new WP_Query();
		PdfPages::hideInList( $other );
		self::assertSame( '', $other->get( 'meta_query' ), 'Only the main query of the list.' );
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		set_current_screen( 'front' );

		wp_delete_attachment( $pdf, true );
		foreach ( $pages as $page ) {
			self::assertNull( get_post( $page ) );
		}
	}

	public function test_the_pages_follow_their_pdf_into_the_panels_only_folder(): void {
		$pdf = $this->upload( $this->pdf( 2 ) );
		self::assertIsInt( $this->item( $pdf ) );
		self::assertTrue( PrivateMedia::move( $pdf ) );
		foreach ( PdfPages::ids( $pdf ) as $page ) {
			self::assertTrue( PrivateMedia::is( $page ) );
			self::assertTrue( PrivateMedia::inFolder( (string) get_attached_file( $page ) ) );
		}
		self::assertCount( 2, PdfPages::ids( $pdf ), 'The pages are still the PDF\'s.' );
	}

	public function test_the_pages_follow_their_pdf_back_to_the_media_library(): void {
		$pdf = $this->upload( $this->pdf( 2 ), true );
		self::assertIsInt( $this->item( $pdf ) );
		self::assertTrue( PrivateMedia::release( $pdf ) );
		foreach ( PdfPages::ids( $pdf ) as $page ) {
			self::assertFalse( PrivateMedia::is( $page ), 'A page is public with its PDF (#1041).' );
			self::assertFalse( PrivateMedia::inFolder( (string) get_attached_file( $page ) ) );
			self::assertFileExists( (string) get_attached_file( $page ) );
		}
		self::assertCount( 2, PdfPages::ids( $pdf ) );
	}

	public function test_a_panels_only_pdf_is_served_page_by_page_through_the_route(): void {
		$pdf   = $this->upload( $this->pdf( 2 ), true );
		$item  = $this->item( $pdf );
		self::assertIsInt( $item );
		$pages = PdfPages::ids( $pdf );
		$base = pathinfo( (string) get_attached_file( $pdf ), PATHINFO_FILENAME );
		foreach ( $pages as $page ) {
			self::assertTrue( PrivateMedia::is( $page ), 'A page of a panels-only PDF is panels only.' );
			self::assertStringNotContainsString( $base, wp_basename( (string) get_attached_file( $page ) ), 'Its name cannot be guessed from the PDF\'s.' );
			self::assertStringNotContainsString( 'page', wp_basename( (string) get_attached_file( $page ) ) );
		}

		$entries = $this->entries();
		self::assertCount( 2, $entries );
		foreach ( $entries as $number => $entry ) {
			self::assertTrue( $entry['auth'] ?? false );
			parse_str( (string) wp_parse_url( $entry['url'], PHP_URL_QUERY ), $query );
			$name = (string) $query['file'];
			self::assertSame( get_attached_file( $pages[ $number ] ), PrivateMedia::file( $pdf, $name ), 'The PDF\'s route serves its page.' );
		}
		self::assertNull( PrivateMedia::file( $pdf, '' ) );
		self::assertNull( PrivateMedia::file( $pdf, 'other.jpg' ) );
	}
	public function test_the_manager_s_list_shows_each_page_and_the_whole_pdf_s_time(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pdf  = $this->upload( $this->pdf( 3 ), true );
		$item = ContentItems::insert(
			array(
				'location_id'   => $this->location,
				'kind'          => ContentItems::KIND_PDF,
				'attachment_id' => $pdf,
				'duration'      => 12,
			)
		);
		self::assertIsInt( $item );
		$list = new \WP_REST_Request( 'GET', '/waitcast/v1/content' );
		$list->set_param( 'location_id', $this->location );
		$rows = array_values( array_filter( rest_do_request( $list )->get_data()['items'], static fn( array $row ): bool => (int) $row['id'] === $item ) );
		self::assertCount( 1, $rows );
		self::assertSame( 36, $rows[0]['seconds'], 'The list says how long the whole PDF plays: each page for the item\'s seconds.' );
		self::assertCount( 3, $rows[0]['pages'] );
		foreach ( PdfPages::ids( $pdf ) as $index => $page ) {
			self::assertSame( PrivateMedia::image( $page, 'medium' ), $rows[0]['pages'][ $index ], 'A panels-only page is previewed through the manager\'s route, in order.' );
			self::assertStringContainsString( rawurlencode( '/waitcast/v1/content/media/' . $page ), $rows[0]['pages'][ $index ] );
		}

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$other = ContentItems::insert(
			array(
				'location_id'   => $this->location,
				'kind'          => ContentItems::KIND_IMAGE,
				'attachment_id' => $image,
				'duration'      => 12,
			)
		);
		$rows = array_values( array_filter( rest_do_request( $list )->get_data()['items'], static fn( array $row ): bool => (int) $row['id'] === $other ) );
		self::assertSame( 12, $rows[0]['seconds'], 'Any other kind plays its seconds once.' );
		self::assertSame( array(), $rows[0]['pages'] );
	}
}
