<?php
/**
 * A location's content to a file and back, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\ContentFile;
use WaitCast\Content\Kinds;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_Error;
use WP_UnitTestCase;

/**
 * What the content part of a location file reads, says and creates (#830):
 * the shape it accepts at its limits, the notes for every reason, the
 * title an item is named by, and the pages asked for again after an import.
 *
 * @covers \WaitCast\Content\ContentFile
 */
final class ContentFileTest extends WP_UnitTestCase {

	private int $location;

	/**
	 * The addresses asked.
	 *
	 * @var list<string>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->asked    = array();
		add_filter( 'pre_http_request', array( $this, 'http' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'http' ), 10 );
		parent::tear_down();
	}

	/**
	 * Answer every request with an empty page, and note it.
	 *
	 * @param mixed  $pre  What the filter had.
	 * @param mixed  $args The request's arguments.
	 * @param string $url  The address.
	 * @return array<string, mixed>
	 */
	public function http( mixed $pre, mixed $args, string $url ): array {
		unset( $pre, $args );
		$this->asked[] = $url;
		return array(
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => '<html><head><title>News</title></head></html>',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * An item as a file carries it.
	 *
	 * @param int                  $n    Its number.
	 * @param array<string, mixed> $more More fields.
	 * @return array<string, mixed>
	 */
	private static function item( int $n, array $more = array() ): array {
		return $more + array(
			'key'             => 'content:' . $n,
			'kind'            => ContentItems::KIND_TEXT,
			'caption_title'   => 'Item ' . $n,
			'ticker_items'    => array(),
			'post_categories' => array(),
			'dropped'         => array(),
		);
	}

	/**
	 * A left-out entry.
	 *
	 * @param string $reason Why.
	 * @return array<string, string>
	 */
	private static function left( string $reason = ContentFile::LEFT_FILE ): array {
		return array(
			'kind'   => ContentItems::KIND_IMAGE,
			'title'  => 'Photo',
			'reason' => $reason,
		);
	}

	public function test_a_part_at_its_limits_is_read_and_one_past_them_is_refused(): void {
		$read = ContentFile::read( array( self::item( 1 ), self::item( 2 ) ), array( self::left(), self::left() ), 2 );
		self::assertIsArray( $read, 'Exactly the most rows of each list are read.' );
		self::assertSame( array( self::left(), self::left() ), $read['left_out'] );

		$refused = array(
			'too many items'          => array( array( self::item( 1 ), self::item( 2 ), self::item( 3 ) ), array() ),
			'too many left out'       => array( array(), array( self::left(), self::left(), self::left() ) ),
			'left out not a list'     => array( array(), array( 'a' => self::left() ) ),
			'left out not an array'   => array( array(), 'x' ),
			'a key after something'   => array( array( self::item( 1, array( 'key' => 'my-content:1' ) ) ), array() ),
			'a key before something'  => array( array( self::item( 1, array( 'key' => 'content:1x' ) ) ), array() ),
			'tickers by name'         => array( array( self::item( 1, array( 'ticker_items' => array( 'a' => 'content:1' ) ) ) ), array() ),
			'dropped as text'         => array( array( self::item( 1, array( 'dropped' => 'x' ) ) ), array() ),
			'an entry not an object'  => array( array(), array( 1 ) ),
			'an entry with no kind'   => array( array(), array( array( 'title' => 'Photo', 'reason' => 'file' ) ) ),
			'an entry with no title'  => array( array(), array( array( 'kind' => 'image', 'reason' => 'file' ) ) ),
			'an entry with no reason' => array( array(), array( array( 'kind' => 'image', 'title' => 'Photo' ) ) ),
		);
		foreach ( $refused as $case => [ $items, $left_out ] ) {
			$error = ContentFile::read( $items, $left_out, 2 );
			self::assertInstanceOf( WP_Error::class, $error, $case );
			self::assertSame( array( 'status' => 400 ), $error->get_error_data(), $case );
		}
	}

	public function test_a_column_of_the_site_it_came_from_never_reads(): void {
		$read = ContentFile::read( array( self::item( 1, array( 'id' => 7, 'location_id' => 9, 'panels' => '1,2', 'attachment_id' => 3 ) ) ), array(), 5 );
		self::assertIsArray( $read );
		foreach ( array( 'id', 'location_id', 'panels', 'attachment_id' ) as $column ) {
			self::assertArrayNotHasKey( $column, $read['items'][0], $column );
		}
		self::assertSame( 'Item 1', $read['items'][0]['caption_title'] );
	}

	public function test_every_reason_and_every_dropped_part_has_its_note(): void {
		$notes = ContentFile::notes(
			array(
				'left_out' => array( self::left( ContentFile::LEFT_FILE ), self::left( ContentFile::LEFT_POST ), self::left( ContentFile::LEFT_AGENDA ) ),
				'items'    => array(
					self::item( 1, array( 'caption_title' => '  Spaced  ', 'dropped' => array( ContentFile::DROPPED_CARD, ContentFile::DROPPED_SUBTITLES, ContentFile::DROPPED_PANELS ) ) ),
					self::item( 2, array( 'caption_title' => '   ', 'url' => 'https://news.example/', 'dropped' => array( ContentFile::DROPPED_CARD ) ) ),
					self::item( 3, array( 'caption_title' => '', 'dropped' => array( ContentFile::DROPPED_CARD ) ) ),
				),
			)
		);
		self::assertSame(
			array(
				'Photo: not imported, its file is in that site\'s Media Library; add it again.',
				'Photo: not imported, it shows one post of the site it came from.',
				'Photo: not imported, it shows that site\'s calendars.',
				'Spaced: imported without its card image.',
				'Spaced: imported without its subtitles.',
				'Spaced: imported for every panel; keep it to some panels again once they are paired.',
				'https://news.example/: imported without its card image.',
				Kinds::titles()[ ContentItems::KIND_TEXT ] . ': imported without its card image.',
			),
			$notes
		);
		self::assertNotSame( ContentItems::KIND_TEXT, Kinds::titles()[ ContentItems::KIND_TEXT ], 'A kind is named by its title, not its slug.' );
	}

	public function test_an_import_asks_for_the_preview_of_each_page_only_and_takes_every_category(): void {
		$one = self::factory()->category->create( array( 'slug' => 'one' ) );
		$two = self::factory()->category->create( array( 'slug' => 'two' ) );
		$items = array(
			self::item( 1, array( 'kind' => ContentItems::KIND_PAGE, 'caption_title' => '', 'url' => 'https://news.example/' ) ),
			self::item( 2, array( 'kind' => ContentItems::KIND_LINK, 'caption_title' => 'Site', 'url' => 'https://other.example/' ) ),
			self::item( 3, array( 'kind' => ContentItems::KIND_TICKER, 'caption_title' => '', 'post_count' => 3, 'ticker_under' => ContentItems::UNDER_ITEMS, 'ticker_items' => array( 'content:2' ), 'post_categories' => array( 'one', 'two' ) ) ),
		);
		$read = ContentFile::read( $items, array(), 10 );
		self::assertIsArray( $read );
		self::assertTrue( ContentFile::import( $this->location, $read['items'] ) );
		self::assertSame( array( 'https://news.example/' ), $this->asked, 'Only the page is asked for, after the ticker is linked.' );
		$ticker = ContentItems::forLocation( $this->location )[2];
		self::assertSame( array( $one, $two ), ContentItems::categoryIds( $ticker ) );
	}

	public function test_an_item_this_site_refuses_is_named_with_why(): void {
		$read = ContentFile::read( array( self::item( 1, array( 'kind' => ContentItems::KIND_PAGE, 'caption_title' => 'News page', 'url' => 'not an address' ) ) ), array(), 10 );
		self::assertIsArray( $read );
		$error = ContentFile::import( $this->location, $read['items'] );
		self::assertInstanceOf( WP_Error::class, $error );
		self::assertStringStartsWith( 'News page: ', $error->get_error_message() );
		self::assertGreaterThan( strlen( 'News page: ' ), strlen( $error->get_error_message() ), 'The site\'s reason follows.' );
		self::assertSame( 400, $error->get_error_data()['status'] ?? null );
	}
}
