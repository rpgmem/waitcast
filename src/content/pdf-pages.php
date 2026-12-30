<?php
/**
 * A PDF's pages as images (#650).
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Content;

use Imagick;
use Throwable;
use WP_Error;
use WP_Query;

/**
 * Converts a PDF of the Media Library into one JPEG per page. Each page is
 * an image attachment whose parent is the PDF, so it downloads, goes panels
 * only and is deleted like any image; the pages are hidden from the Media
 * Library, because they belong to their PDF.
 *
 * The conversion runs when an item saves with a PDF whose pages are
 * missing or older than the file ({@see Media::check()}), and in the
 * background when a panel's manifest finds them stale, so replacing the
 * file converts it again. It needs Imagick with Ghostscript allowed to read
 * PDF, which many servers forbid in ImageMagick's policy: that is measured
 * on a tiny PDF, never assumed ({@see available()}).
 */
final class PdfPages {

	/**
	 * The most pages a PDF may have.
	 */
	public const MAX_PAGES = 20;

	/**
	 * The longest side of a page, in pixels: a 1080p screen shows it whole.
	 */
	public const SIDE = 1920;

	/**
	 * The JPEG quality of a page.
	 */
	public const QUALITY = 82;

	/**
	 * On the PDF: its pages' attachment ids, in order.
	 */
	public const PAGES_META = '_waitcast_pdf_pages';

	/**
	 * On the PDF: the size and time of the file its pages were made from.
	 */
	public const SOURCE_META = '_waitcast_pdf_source';

	/**
	 * On a page: the id of its PDF.
	 */
	public const PAGE_META = '_waitcast_pdf_page';

	/**
	 * The last measure of the converter: `ok` and the instant `at`.
	 */
	public const CHECK_OPTION = 'waitcast_pdf_converter';

	/**
	 * How long a measure of the converter holds.
	 */
	public const CHECK_EVERY = 12 * HOUR_IN_SECONDS;

	/**
	 * The background conversion of a PDF whose file changed, by its id.
	 */
	public const EVENT = 'waitcast_pdf_convert';

	/**
	 * A one-page PDF the converter must read, which Ghostscript repairs.
	 */
	private const PROBE = "%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 72 72]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

	/**
	 * Hook the clean-up, the background conversion and the listings.
	 *
	 * - `delete_attachment` (10): a PDF deleted takes its pages with it.
	 * - `waitcast_pdf_convert` (10): the background conversion.
	 * - `ajax_query_attachments_args`, `rest_attachment_query` (20): the
	 *   media modal and the REST listing leave the pages out, after
	 *   PrivateMedia's own narrowing.
	 * - `pre_get_posts` (10): so does the Media Library's list view.
	 */
	public static function register(): void {
		add_action( 'delete_attachment', array( self::class, 'forget' ) );
		add_action( self::EVENT, array( self::class, 'convertLater' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'hide' ), 20 );
		add_filter( 'rest_attachment_query', array( self::class, 'hide' ), 20 );
		add_action( 'pre_get_posts', array( self::class, 'hideInList' ) );
	}

	/**
	 * Whether this server converts a PDF: the last measure while it holds,
	 * else a new one, kept for {@see CHECK_EVERY}.
	 *
	 * @param int $now The current instant.
	 */
	public static function available( int $now ): bool {
		$check = get_option( self::CHECK_OPTION );
		if ( is_array( $check ) && is_bool( $check['ok'] ?? null ) && is_int( $check['at'] ?? null ) && $now - $check['at'] < self::CHECK_EVERY ) {
			return $check['ok'];
		}
		$ok = self::probe();
		update_option(
			self::CHECK_OPTION,
			array(
				'ok' => $ok,
				'at' => $now,
			),
			false
		);
		return $ok;
	}

	/**
	 * Read the tiny PDF: Imagick and a PDF reader it is allowed to use.
	 */
	private static function probe(): bool {
		if ( ! class_exists( Imagick::class ) ) {
			return false;
		}
		try {
			$image = new Imagick();
			$image->setResolution( 10, 10 );
			$image->readImageBlob( self::PROBE );
			$ok = $image->getImageWidth() > 0;
			$image->clear();
			return $ok;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Make sure a PDF has its pages: nothing to do while they are those of
	 * the file as it is, else convert it now.
	 *
	 * @param int $pdf The PDF's attachment id.
	 * @return true|WP_Error
	 */
	public static function ensure( int $pdf ): true|WP_Error {
		$file = get_attached_file( $pdf );
		if ( ! is_string( $file ) || ! is_file( $file ) ) {
			return self::refuse( 'waitcast_pdf_missing', __( 'The PDF\'s file is missing.', 'waitcast' ) );
		}
		if ( ! self::stale( $pdf, $file ) ) {
			return true;
		}
		return self::convert( $pdf, $file );
	}

	/**
	 * The pages a panel plays, in order: those converted, even while a new
	 * conversion of a changed file waits in the background, which this asks
	 * for.
	 *
	 * @param int $pdf The PDF's attachment id.
	 * @return list<int>
	 */
	public static function pages( int $pdf ): array {
		$file = get_attached_file( $pdf );
		if ( is_string( $file ) && is_file( $file ) && self::stale( $pdf, $file ) && ! wp_next_scheduled( self::EVENT, array( $pdf ) ) ) {
			wp_schedule_single_event( time(), self::EVENT, array( $pdf ) );
		}
		return self::ids( $pdf );
	}

	/**
	 * The background conversion. The panels read their content again by
	 * themselves: a page added or deleted is an attachment change, which
	 * {@see \WaitCast\Panel\Signal} marks for every location.
	 *
	 * @param int $pdf The PDF's attachment id.
	 */
	public static function convertLater( int $pdf ): void {
		self::ensure( $pdf );
	}

	/**
	 * A PDF's pages, the ones still in the Media Library.
	 *
	 * @param int $pdf The PDF's attachment id.
	 * @return list<int>
	 */
	public static function ids( int $pdf ): array {
		$stored = get_post_meta( $pdf, self::PAGES_META, true );
		$ids    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id ) {
			if ( is_numeric( $id ) && 'attachment' === get_post_type( (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	/**
	 * Whether a PDF's pages are missing, some deleted, or made from another
	 * version of its file.
	 *
	 * @param int    $pdf  The PDF's attachment id.
	 * @param string $file Its file.
	 */
	private static function stale( int $pdf, string $file ): bool {
		$stored = get_post_meta( $pdf, self::PAGES_META, true );
		$count  = is_array( $stored ) ? count( $stored ) : 0;
		return 0 === $count || count( self::ids( $pdf ) ) !== $count || self::source( $file ) !== get_post_meta( $pdf, self::SOURCE_META, true );
	}

	/**
	 * What a version of a file is known by: its size and its time, which a
	 * move into the panels-only folder keeps.
	 *
	 * @param string $file The file.
	 */
	private static function source( string $file ): string {
		clearstatcache( true, $file );
		return (int) filesize( $file ) . '|' . (int) filemtime( $file );
	}

	/**
	 * Convert a PDF: every page first, then the old pages go. A page that
	 * fails takes back the ones made before it, and the old pages stay.
	 *
	 * @param int    $pdf  The PDF's attachment id.
	 * @param string $file Its file.
	 * @return true|WP_Error
	 */
	private static function convert( int $pdf, string $file ): true|WP_Error {
		if ( ! self::available( time() ) ) {
			return self::refuse( 'waitcast_pdf_unavailable', self::unavailable() );
		}
		try {
			$ping = new Imagick();
			$ping->pingImage( $file );
			$count = $ping->getNumberImages();
			$sizes = array();
			for ( $index = 0; $index < $count && $index < self::MAX_PAGES; $index++ ) {
				$ping->setIteratorIndex( $index );
				$sizes[] = max( $ping->getImageWidth(), $ping->getImageHeight() );
			}
			$ping->clear();
		} catch ( Throwable ) {
			return self::refuse( 'waitcast_pdf_unreadable', self::unreadable() );
		}
		if ( $count < 1 ) {
			return self::refuse( 'waitcast_pdf_unreadable', self::unreadable() );
		}
		if ( $count > self::MAX_PAGES ) {
			/* translators: 1: how many pages the PDF has, 2: the most it may have. */
			return self::refuse( 'waitcast_pdf_pages', sprintf( __( 'The PDF has %1$d pages; the limit is %2$d.', 'waitcast' ), $count, self::MAX_PAGES ) );
		}
		// A long conversion is the point of this request, not a stuck one.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 30 + 10 * $count ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a conversion of up to MAX_PAGES pages, bounded here.
		}
		$made = array();
		foreach ( $sizes as $index => $side ) {
			$page = self::page( $pdf, $file, $index, $side );
			if ( null === $page ) {
				foreach ( $made as $id ) {
					wp_delete_attachment( $id, true );
				}
				return self::refuse( 'waitcast_pdf_unreadable', self::unreadable() );
			}
			$made[] = $page;
		}
		$old = self::ids( $pdf );
		update_post_meta( $pdf, self::PAGES_META, $made );
		update_post_meta( $pdf, self::SOURCE_META, self::source( $file ) );
		foreach ( $old as $id ) {
			wp_delete_attachment( $id, true );
		}
		return true;
	}

	/**
	 * Draw one page as a JPEG beside its PDF, on white, its longest side at
	 * most {@see SIDE}, and make it an attachment. A page of a panels-only
	 * PDF takes a random name in that folder, which marks it panels only.
	 *
	 * @param int    $pdf   The PDF's attachment id.
	 * @param string $file  Its file.
	 * @param int    $index The page, from 0.
	 * @param int    $side  The page's longest side at 72 dpi.
	 * @return int|null The page's attachment id.
	 */
	private static function page( int $pdf, string $file, int $index, int $side ): ?int {
		$dir  = dirname( $file );
		$name = PrivateMedia::inFolder( $file )
			? PrivateMedia::randomName( 'jpg' )
			: wp_unique_filename( $dir, sanitize_file_name( pathinfo( $file, PATHINFO_FILENAME ) . '-page-' . ( $index + 1 ) . '.jpg' ) );
		$path = $dir . '/' . $name;
		$dpi  = (int) min( 300, max( 36, ceil( 72 * self::SIDE / max( 1, $side ) ) ) );
		try {
			$image = new Imagick();
			$image->setResolution( $dpi, $dpi );
			$image->readImage( $file . '[' . $index . ']' );
			$image->setImageBackgroundColor( 'white' );
			$flat = $image->mergeImageLayers( Imagick::LAYERMETHOD_FLATTEN );
			$image->clear();
			$flat->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			if ( max( $flat->getImageWidth(), $flat->getImageHeight() ) > self::SIDE ) {
				$flat->thumbnailImage( self::SIDE, self::SIDE, true );
			}
			$flat->setImageFormat( 'jpeg' );
			$flat->setImageCompressionQuality( self::QUALITY );
			$flat->stripImage();
			$written = $flat->writeImage( $path );
			$width   = $flat->getImageWidth();
			$height  = $flat->getImageHeight();
			$flat->clear();
		} catch ( Throwable ) {
			wp_delete_file( $path );
			return null;
		}
		if ( ! $written || ! is_file( $path ) ) {
			return null;
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				/* translators: 1: the PDF's title, 2: the page's number. */
				'post_title'     => sprintf( __( '%1$s, page %2$d', 'waitcast' ), get_the_title( $pdf ), $index + 1 ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$path,
			$pdf,
			true
		);
		if ( $id instanceof WP_Error || 0 === $id ) {
			wp_delete_file( $path );
			return null;
		}
		update_post_meta( $id, self::PAGE_META, $pdf );
		wp_update_attachment_metadata(
			$id,
			array(
				'width'    => $width,
				'height'   => $height,
				'file'     => _wp_relative_upload_path( $path ),
				'filesize' => (int) filesize( $path ),
				'sizes'    => array(),
			)
		);
		return $id;
	}

	/**
	 * Move a PDF's pages after it (#255), into the panels-only folder or
	 * back to the Media Library (#1041). A page that cannot move stays where
	 * it was and still plays.
	 *
	 * @param int $pdf The PDF's attachment id.
	 */
	public static function follow( int $pdf ): void {
		$private = PrivateMedia::is( $pdf );
		foreach ( self::ids( $pdf ) as $page ) {
			if ( $private && ! PrivateMedia::is( $page ) ) {
				PrivateMedia::move( $page );
			} elseif ( ! $private && PrivateMedia::is( $page ) ) {
				PrivateMedia::release( $page );
			}
		}
	}

	/**
	 * A PDF deleted takes its pages with it.
	 *
	 * @param int $attachment The attachment being deleted.
	 */
	public static function forget( int $attachment ): void {
		foreach ( self::ids( $attachment ) as $page ) {
			wp_delete_attachment( $page, true );
		}
	}

	/**
	 * A listing of attachments without the pages.
	 *
	 * @param array<string, mixed> $query The query.
	 * @return array<string, mixed>
	 */
	public static function hide( array $query ): array {
		$meta                = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array();
		$meta[]              = array(
			'key'     => self::PAGE_META,
			'compare' => 'NOT EXISTS',
		);
		$query['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed meta key, on the media listings only.
		return $query;
	}

	/**
	 * The Media Library's list view without the pages.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function hideInList( WP_Query $query ): void {
		global $pagenow;
		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}
		$hidden = self::hide( array( 'meta_query' => $query->get( 'meta_query' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the list view's own meta query, passed through.
		$query->set( 'meta_query', $hidden['meta_query'] );
	}

	/**
	 * Why this server converts no PDF, for the refusal and the screens.
	 */
	public static function unavailable(): string {
		return __( 'This server cannot convert a PDF: it needs PHP\'s Imagick with Ghostscript, allowed to read PDF.', 'waitcast' );
	}

	/**
	 * Why a PDF could not be converted.
	 */
	private static function unreadable(): string {
		return __( 'This PDF could not be converted: it may be protected by a password or damaged.', 'waitcast' );
	}

	/**
	 * A refusal of a save.
	 *
	 * @param string $code    The error's code.
	 * @param string $message What is wrong.
	 */
	private static function refuse( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
