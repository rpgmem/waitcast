<?php
/**
 * The PDF pages at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\PdfPages;
use WP_Error;
use WP_Query;
use WP_UnitTestCase;

/**
 * What a PDF's conversion (#902) answers at its edges: a stored measure out
 * of shape is taken again, the probe reads a real PDF, a PDF whose pages
 * hold is not converted again, a file of another size is another version,
 * a refusal is a 400, a page that cannot be saved leaves no file, the time
 * limit grows with the pages, and the list view keeps its own meta query.
 *
 * @covers \WaitCast\Content\PdfPages
 */
final class PdfPagesRulesTest extends WP_UnitTestCase {

	/**
	 * Files this test wrote outside the uploads the factory cleans.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	private string $limit;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( \Imagick::class ) || array() === \Imagick::queryFormats( 'PDF' ) ) {
			self::markTestSkipped( 'Imagick does not read PDF here.' );
		}
		$this->limit = (string) ini_get( 'max_execution_time' );
		delete_option( PdfPages::CHECK_OPTION );
		wp_unschedule_hook( PdfPages::EVENT );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a file this test wrote.
			}
		}
		set_time_limit( (int) $this->limit ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the limit this test changed, put back.
		delete_option( PdfPages::CHECK_OPTION );
		wp_unschedule_hook( PdfPages::EVENT );
		parent::tear_down();
	}

	/**
	 * A PDF of Letter pages.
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
	 * @param string $body Its bytes.
	 */
	private function upload( string $body ): int {
		$file          = get_temp_dir() . 'waitcast-' . wp_generate_password( 8, false ) . '.pdf';
		$this->files[] = $file;
		file_put_contents( $file, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture.
		return self::factory()->attachment->create_upload_object( $file );
	}

	public function test_the_probe_reads_a_pdf_and_a_measure_out_of_shape_is_taken_again(): void {
		self::assertTrue( PdfPages::available( time() ), 'The probe reads its PDF.' );

		update_option( PdfPages::CHECK_OPTION, array( 'at' => time() ) );
		self::assertTrue( PdfPages::available( time() ), 'A measure without its answer is taken again.' );
		self::assertTrue( get_option( PdfPages::CHECK_OPTION )['ok'] );
	}

	public function test_a_pdf_whose_pages_hold_is_not_converted_again(): void {
		$pdf = $this->upload( $this->pdf( 2 ) );
		self::assertTrue( PdfPages::ensure( $pdf ) );
		self::assertSame( '50', (string) ini_get( 'max_execution_time' ), 'Thirty seconds, and ten a page.' );

		self::assertCount( 2, PdfPages::pages( $pdf ) );
		self::assertFalse( wp_next_scheduled( PdfPages::EVENT, array( $pdf ) ) );
	}

	public function test_a_file_of_another_size_at_the_same_time_is_another_version(): void {
		$pdf  = $this->upload( $this->pdf( 1 ) );
		$file = (string) get_attached_file( $pdf );
		self::assertTrue( PdfPages::ensure( $pdf ) );
		$time = (int) filemtime( $file );

		file_put_contents( $file, $this->pdf( 1 ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the file replaced.
		touch( $file, $time );
		PdfPages::pages( $pdf );
		self::assertNotFalse( wp_next_scheduled( PdfPages::EVENT, array( $pdf ) ) );
	}

	public function test_a_refusal_is_a_400_and_a_page_not_saved_leaves_no_file(): void {
		$damaged = PdfPages::ensure( $this->upload( "%PDF-1.4\nthis is not a document\n" ) );
		self::assertInstanceOf( WP_Error::class, $damaged );
		self::assertSame( array( 'status' => 400 ), $damaged->get_error_data() );

		$pdf  = $this->upload( $this->pdf( 1 ) );
		$file = (string) get_attached_file( $pdf );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$refuse = PdfPages::ensure( $pdf );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		self::assertInstanceOf( WP_Error::class, $refuse );
		self::assertSame( array(), glob( dirname( $file ) . '/' . pathinfo( $file, PATHINFO_FILENAME ) . '-page-*.jpg' ), 'The picture went with its failure.' );
	}

	public function test_the_list_view_keeps_its_own_meta_query(): void {
		global $pagenow, $wp_the_query;
		$was_page  = $pagenow;
		$was_query = $wp_the_query;
		set_current_screen( 'upload' );
		$pagenow = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the list view, for this test.
		$query   = new WP_Query();
		$query->set( 'meta_query', array( array( 'key' => 'fake-own' ) ) );
		$wp_the_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the main query, for this test.

		PdfPages::hideInList( $query );
		$pagenow      = $was_page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
		$wp_the_query = $was_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back.
		set_current_screen( 'front' );

		$meta = $query->get( 'meta_query' );
		self::assertSame( array( 'key' => 'fake-own' ), $meta[0] );
		self::assertSame( PdfPages::PAGE_META, $meta[1]['key'] );
	}
}
