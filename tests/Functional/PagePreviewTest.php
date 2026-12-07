<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\PagePreview;
use WaitCast\Content\Posts;
use WaitCast\Content\Schedule;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Queue\DailyJob;
use WP_UnitTestCase;

/**
 * What a panel shows of a page that refuses its frame (#52): the tags read
 * from the page, the picture copied to this site, the card in the manifest,
 * the last answer kept when a request fails, and the daily recheck; and the
 * embeddable version that plays before the card when there is one (#150).
 *
 * @covers \WaitCast\Content\PagePreview
 * @covers \WaitCast\Content\Schedule
 */
final class PagePreviewTest extends WP_UnitTestCase {

	private const PAGE = 'https://news.test/story/';

	private const TODAY = '2026-12-07';

	private int $location;

	/**
	 * The answers the fake network gives, by address.
	 *
	 * @var array<string, array<string, mixed>|\WP_Error>
	 */
	private array $answers = array();

	/**
	 * The addresses asked, in order.
	 *
	 * @var list<string>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		delete_option( PagePreview::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->answers  = array();
		$this->asked    = array();
		add_filter(
			'pre_http_request',
			function ( mixed $pre, array $args, string $url ): array|\WP_Error {
				$this->asked[] = $url;
				// An oEmbed endpoint is asked with arguments the test need not spell.
				return $this->answers[ $url ] ?? $this->answers[ strtok( $url, '?' ) . '?*' ] ?? new \WP_Error( 'offline', 'No answer.' );
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		foreach ( (array) glob( PagePreview::dir() . '/*' ) as $file ) {
			if ( is_string( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * An answer of the fake network.
	 *
	 * @param array<string, string> $headers The headers.
	 * @return array<string, mixed>
	 */
	private static function answer( string $body, array $headers = array(), int $code = 200 ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array( 'code' => $code, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}

	private static function page( string $image = '/img/cover.jpg' ): string {
		return '<!doctype html><html><head><meta charset="utf-8"><title>Fallback &amp; title</title>'
			. '<meta property="og:title" content="School menu: week of 7 December">'
			. '<meta name="description" content="Plain description">'
			. '<meta property="og:description" content="Rice, beans &amp; roast chicken on Monday.">'
			. '<meta property="og:site_name" content="City News">'
			. ( '' === $image ? '' : '<meta property="og:image" content="' . $image . '">' )
			. '</head><body><p>Story</p></body></html>';
	}

	private static function jpeg( int $width, int $height ): string {
		$image = imagecreatetruecolor( $width, $height );
		ob_start();
		imagejpeg( $image );
		return (string) ob_get_clean();
	}

	private function item( string $url = self::PAGE ): int {
		return (int) ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => $url,
			)
		);
	}

	public function test_the_tags_a_page_declares(): void {
		$meta = PagePreview::meta( self::page(), self::PAGE );
		self::assertSame( 'School menu: week of 7 December', $meta['title'], 'og:title wins over <title>.' );
		self::assertSame( 'Rice, beans & roast chicken on Monday.', $meta['description'], 'og:description wins, entities read.' );
		self::assertSame( 'City News', $meta['site'] );
		self::assertSame( 'https://news.test/img/cover.jpg', $meta['image'], 'A relative picture is read against the page.' );

		$plain = PagePreview::meta( '<title> Only  a&nbsp;title </title><meta name="description" content="Plain"><meta property="og:image" content="javascript:alert(1)">', self::PAGE );
		self::assertSame( 'Only a title', $plain['title'] );
		self::assertSame( 'Plain', $plain['description'] );
		self::assertSame( '', $plain['site'] );
		self::assertSame( '', $plain['image'], 'Only an http or https picture is taken.' );

		$long = PagePreview::meta( '<meta property="og:description" content="' . str_repeat( 'word ', 200 ) . '">', self::PAGE );
		self::assertLessThanOrEqual( 300, mb_strlen( $long['description'] ) );
		self::assertStringEndsWith( '…', $long['description'] );

		self::assertSame( array( 'title' => '', 'description' => '', 'site' => '', 'image' => '' ), PagePreview::meta( '', self::PAGE ) );
	}

	public function test_a_refusing_page_plays_as_a_card_with_its_picture_copied_here(): void {
		$id                                                = $this->item();
		$this->answers[ self::PAGE ]                       = self::answer( self::page(), array( 'x-frame-options' => 'SAMEORIGIN' ) );
		$this->answers['https://news.test/img/cover.jpg'] = self::answer( self::jpeg( 1600, 900 ), array( 'content-type' => 'image/jpeg' ) );

		$preview = PagePreview::refresh( $id, self::PAGE );
		self::assertTrue( $preview['refused'] );
		self::assertNotNull( $preview['image'] );
		self::assertSame( PagePreview::IMAGE_WIDTH, $preview['image']['width'], 'A wide picture is kept at most this wide.' );
		self::assertFileExists( PagePreview::dir() . '/' . $preview['image']['file'] );

		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertSame( ContentItems::KIND_POST, $entry['kind'], 'The page plays as a card.' );
		self::assertSame( 0, $entry['post'] );
		self::assertSame( PagePreview::imageUrl( $preview['image']['file'] ), $entry['url'], 'The picture comes from this site.' );
		self::assertSame(
			array(
				'title'    => 'School menu: week of 7 December',
				'excerpt'  => 'Rice, beans & roast chicken on Monday.',
				'date'     => null,
				'category' => 'City News',
				'link'     => self::PAGE,
				'address'  => Posts::address( self::PAGE ),
			),
			$entry['card']
		);

		// The same picture is not copied twice.
		$this->asked = array();
		PagePreview::refresh( $id, self::PAGE );
		self::assertSame( array( self::PAGE ), $this->asked );
	}

	public function test_a_page_without_tags_names_its_address_and_the_default_picture(): void {
		$id                          = $this->item();
		$this->answers[ self::PAGE ] = self::answer( '<p>No head at all</p>', array( 'content-security-policy' => "frame-ancestors 'none'" ) );
		PagePreview::refresh( $id, self::PAGE );

		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertSame( Posts::address( self::PAGE ), $entry['card']['title'] );
		self::assertNull( $entry['card']['excerpt'] );
		self::assertSame( 'news.test', $entry['card']['category'], 'The host stands for a missing site name.' );
		self::assertSame( Posts::defaultSources(), $entry['sources'] );
	}

	public function test_a_page_that_allows_the_frame_stays_a_page(): void {
		$id                          = $this->item();
		$this->answers[ self::PAGE ] = self::answer( self::page( '' ) );
		self::assertFalse( PagePreview::refresh( $id, self::PAGE )['refused'] );
		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertSame( ContentItems::KIND_PAGE, $entry['kind'] );
		self::assertSame( self::PAGE, $entry['url'] );
	}

	public function test_a_failed_request_keeps_the_last_answer_and_knows_nothing_new(): void {
		$id                          = $this->item();
		$this->answers[ self::PAGE ] = self::answer( self::page( '' ), array( 'x-frame-options' => 'DENY' ) );
		PagePreview::refresh( $id, self::PAGE );

		unset( $this->answers[ self::PAGE ] );
		$kept = PagePreview::refresh( $id, self::PAGE );
		self::assertTrue( $kept['refused'], 'The site being down does not turn the card back into a blank frame.' );
		self::assertSame( 'School menu: week of 7 December', $kept['title'] );

		$this->answers[ self::PAGE ] = self::answer( 'Gone', array(), 404 );
		self::assertTrue( PagePreview::refresh( $id, self::PAGE )['refused'] );

		$other = $this->item( 'https://down.test/' );
		self::assertNull( PagePreview::refresh( $other, 'https://down.test/' )['refused'], 'A page never reached is not known to refuse.' );
		self::assertSame( ContentItems::KIND_PAGE, Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][1]['kind'] );
	}

	public function test_a_picture_that_is_not_one_is_refused(): void {
		$id                                                = $this->item();
		$this->answers[ self::PAGE ]                       = self::answer( self::page(), array( 'x-frame-options' => 'DENY' ) );
		$this->answers['https://news.test/img/cover.jpg'] = self::answer( '<svg></svg>', array( 'content-type' => 'image/svg+xml' ) );
		self::assertNull( PagePreview::refresh( $id, self::PAGE )['image'] );
	}

	public function test_a_changed_address_forgets_the_old_answer_and_a_removed_item_its_picture(): void {
		$id                                                = $this->item();
		$this->answers[ self::PAGE ]                       = self::answer( self::page(), array( 'x-frame-options' => 'DENY' ) );
		$this->answers['https://news.test/img/cover.jpg'] = self::answer( self::jpeg( 40, 30 ), array( 'content-type' => 'image/jpeg' ) );
		$file = (string) PagePreview::refresh( $id, self::PAGE )['image']['file'];

		self::assertNull( PagePreview::get( $id, 'https://news.test/else/' ), 'An answer is for its own address.' );
		$this->answers['https://news.test/else/'] = self::answer( self::page( '' ), array( 'x-frame-options' => 'DENY' ) );
		PagePreview::ensure( $id, 'https://news.test/else/' );
		self::assertNotNull( PagePreview::get( $id, 'https://news.test/else/' ) );

		PagePreview::forget( $id );
		self::assertNull( PagePreview::get( $id, 'https://news.test/else/' ) );
		self::assertFileDoesNotExist( PagePreview::dir() . '/' . $file );
		PagePreview::forget( $id );
	}

	public function test_the_daily_job_asks_every_page_and_drops_what_left(): void {
		PagePreview::register();
		self::assertSame( 20, has_action( DailyJob::HOOK, array( PagePreview::class, 'refreshAll' ) ) );

		$id                          = $this->item();
		$gone                        = $this->item( 'https://gone.test/' );
		$this->answers[ self::PAGE ] = self::answer( self::page( '' ), array( 'x-frame-options' => 'DENY' ) );
		$this->answers['https://gone.test/'] = self::answer( '' );
		PagePreview::refreshAll();
		self::assertNotNull( PagePreview::get( $gone, 'https://gone.test/' ) );

		ContentItems::delete( $gone );
		$this->answers[ self::PAGE ] = self::answer( self::page( '' ) );
		PagePreview::refreshAll();
		self::assertNull( PagePreview::get( $gone, 'https://gone.test/' ), 'A removed item loses its preview.' );
		self::assertFalse( PagePreview::get( $id, self::PAGE )['refused'] ?? null, 'A page that lifted its refusal plays as a page again.' );

		update_option( PagePreview::OPTION, array( 'junk', 7 => array( 'url' => 5 ) ), false );
		self::assertNull( PagePreview::get( 7, self::PAGE ), 'A malformed stored preview is dropped.' );
	}

	public function test_a_page_in_another_charset_is_read_as_utf8(): void {
		$id                          = $this->item();
		$html                        = mb_convert_encoding( '<title>Cardápio</title>', 'ISO-8859-1', 'UTF-8' );
		$this->answers[ self::PAGE ] = self::answer( $html, array( 'content-type' => 'text/html; charset=ISO-8859-1' ) );
		self::assertSame( 'Cardápio', PagePreview::refresh( $id, self::PAGE )['title'] );
	}
	private const EMBED = 'https://video.test/embed/abc';

	/**
	 * A refusing page that declares its oEmbed endpoint, and the endpoint's
	 * answer.
	 *
	 * @param string $type The oEmbed type.
	 * @param string $html The provider's markup.
	 */
	private function declaring( string $type, string $html ): void {
		$page                                      = str_replace( '</head>', '<link rel="alternate" type="application/json+oembed" href="https://news.test/oembed?url=x&amp;format=json"></head>', self::page( '' ) );
		$this->answers[ self::PAGE ]               = self::answer( $page, array( 'x-frame-options' => 'DENY' ) );
		$this->answers['https://news.test/oembed?*'] = self::answer( (string) wp_json_encode( array( 'version' => '1.0', 'type' => $type, 'html' => $html ) ), array( 'content-type' => 'application/json' ) );
	}

	public function test_a_refusing_page_with_an_embeddable_video_plays_the_player(): void {
		$id = $this->item();
		$this->declaring( 'video', '<iframe width="1920" height="1080" src="' . self::EMBED . '?feature=oembed" allowfullscreen></iframe>' );
		$this->answers[ self::EMBED . '?*' ] = self::answer( '<html></html>' );

		$preview = PagePreview::refresh( $id, self::PAGE );
		self::assertTrue( $preview['refused'] );
		self::assertSame( self::EMBED . '?feature=oembed&autoplay=1&mute=1&muted=1', $preview['embed'], 'A video starts muted, on its own.' );

		$entry = Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0];
		self::assertSame( ContentItems::KIND_PAGE, $entry['kind'], 'The player plays in the page\'s place, not a card.' );
		self::assertSame( $preview['embed'], $entry['url'] );
		self::assertTrue( $entry['embed'] );
		self::assertFalse( $entry['same'] );
		self::assertArrayNotHasKey( 'card', $entry );

		// The content screen says so on save and in the list.
		\WaitCast\Access\Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'POST', '/waitcast/v1/content' );
		$request->set_param( 'location_id', $this->location );
		$request->set_param( 'kind', ContentItems::KIND_PAGE );
		$request->set_param( 'url', self::PAGE );
		$saved = rest_do_request( $request )->get_data();
		self::assertSame( 'embedded', $saved['framing'] );
		self::assertTrue( $saved['embed'] );
		self::assertFalse( $saved['card'] );
		$list = new \WP_REST_Request( 'GET', '/waitcast/v1/content' );
		$list->set_param( 'location_id', $this->location );
		$data = rest_do_request( $list )->get_data();
		$rows = array_values( array_filter( $data['items'], static fn( array $row ): bool => (int) $row['id'] === (int) $saved['id'] ) );
		self::assertTrue( $rows[0]['embed'] );
		self::assertFalse( $rows[0]['card'] );
	}

	public function test_an_embed_that_refuses_the_frame_too_leaves_the_card(): void {
		$id = $this->item();
		$this->declaring( 'video', '<iframe src="' . self::EMBED . '"></iframe>' );
		$this->answers[ self::EMBED . '?*' ] = self::answer( '', array( 'x-frame-options' => 'SAMEORIGIN' ) );
		self::assertSame( '', PagePreview::refresh( $id, self::PAGE )['embed'] );
		self::assertSame( ContentItems::KIND_POST, Schedule::manifest( array( 'id' => 1, 'location_id' => $this->location ), self::TODAY )['items'][0]['kind'] );

		unset( $this->answers[ self::EMBED . '?*' ] );
		self::assertSame( '', PagePreview::refresh( $id, self::PAGE )['embed'], 'An embed that cannot be asked is not trusted either.' );
	}

	public function test_a_rich_embed_keeps_its_one_frame_and_nothing_else(): void {
		$id = $this->item();
		$this->declaring( 'rich', '<blockquote>Quote</blockquote><script src="https://evil.test/x.js"></script><iframe src="' . self::EMBED . '#?secret=1"></iframe>' );
		$this->answers[ self::EMBED . '#?secret=1' ] = self::answer( '' );
		self::assertSame( self::EMBED . '#?secret=1', PagePreview::refresh( $id, self::PAGE )['embed'], 'A rich embed is not a video: no autoplay arguments.' );
	}

	public function test_what_is_not_one_https_frame_is_no_embed(): void {
		self::assertSame( '', PagePreview::frameSource( '<script src="https://x.test/a.js"></script>' ) );
		self::assertSame( '', PagePreview::frameSource( '<iframe src="http://x.test/a"></iframe>' ) );
		self::assertSame( '', PagePreview::frameSource( '<iframe src="javascript:alert(1)"></iframe>' ) );
		self::assertSame( '', PagePreview::frameSource( '<iframe src="https://a.test/"></iframe><iframe src="https://b.test/"></iframe>' ) );
		self::assertSame( 'https://a.test/x', PagePreview::frameSource( '<p>hi</p><iframe src=" https://a.test/x "></iframe>' ) );

		$id = $this->item();
		$this->declaring( 'photo', '<iframe src="' . self::EMBED . '"></iframe>' );
		self::assertSame( '', PagePreview::refresh( $id, self::PAGE )['embed'], 'A photo is not framed.' );
	}

	public function test_the_endpoint_a_page_declares_json_first_and_on_the_web_only(): void {
		$html = '<link rel="alternate" type="text/xml+oembed" href="/oembed.xml"><link rel="ALTERNATE" type="application/json+oembed" href="/oembed.json?url=a&amp;b=1">';
		self::assertSame( 'https://news.test/oembed.json?url=a&b=1', PagePreview::declared( $html, self::PAGE ) );
		self::assertSame( 'https://news.test/oembed.xml', PagePreview::declared( '<link rel="alternate" type="text/xml+oembed" href="/oembed.xml">', self::PAGE ) );
		self::assertSame( '', PagePreview::declared( '<link rel="alternate" type="application/json+oembed" href="file:///etc/passwd">', self::PAGE ) );
		self::assertSame( '', PagePreview::declared( '<link rel="stylesheet" href="/a.css">', self::PAGE ) );
	}

	public function test_a_page_that_allows_the_frame_is_never_asked_for_an_embed(): void {
		$id                          = $this->item();
		$this->answers[ self::PAGE ] = self::answer( str_replace( '</head>', '<link rel="alternate" type="application/json+oembed" href="https://news.test/oembed">', self::page( '' ) ) );
		self::assertSame( '', PagePreview::refresh( $id, self::PAGE )['embed'] );
		self::assertSame( array( self::PAGE ), $this->asked );
	}
}
