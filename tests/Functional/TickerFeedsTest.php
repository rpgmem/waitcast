<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\OverviewPage;
use WaitCast\Content\Schedule;
use WaitCast\Content\TickerFeeds;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A ticker's feeds (#648): what a ticker may name, how the site reads and
 * keeps the headlines, what a failing feed keeps and reports, and how the
 * manifest merges them with the site's posts.
 *
 * Every request is answered by `pre_http_request`, which WordPress runs
 * before any network or address check.
 *
 * @covers \WaitCast\Content\TickerFeeds
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Admin\OverviewPage
 */
final class TickerFeedsTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';
	private const HEALTH = 'https://health.example.org/feed';
	private const CITY   = 'https://city.example.org/rss';

	private int $location;
	private int $panel;

	/**
	 * What each address answers: an RSS body, or a status code alone.
	 *
	 * @var array<string, string|int>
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
		Roles::sync();
		delete_option( Settings::OPTION );
		delete_option( TickerFeeds::OPTION );
		wp_clear_scheduled_hook( TickerFeeds::HOOK );
		update_option( 'blogname', 'Our &amp; School' );
		wp_set_current_user( 0 );
		$this->answers  = array();
		$this->asked    = array();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		$this->clear();
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		$this->clear();
		parent::tear_down();
	}

	/**
	 * Answer a request from `$answers`.
	 *
	 * @param false|array<string, mixed>|WP_Error $pre  What answers so far.
	 * @param array<string, mixed>                $args The request's arguments.
	 * @param string                              $url  The address.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer( $pre, array $args, string $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the filter's signature.
		$this->asked[] = $url;
		$answer        = $this->answers[ $url ] ?? 404;
		if ( is_int( $answer ) ) {
			// An error page carries its type, as a server sends it: WordPress 6.8's SimplePie reads it without checking.
			return 0 === $answer ? new WP_Error( 'http_request_failed', 'Timed out.' ) : array(
				'headers'  => array( 'content-type' => 'text/html; charset=UTF-8' ),
				'body'     => '',
				'response' => array(
					'code'    => $answer,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return array(
			'headers'  => array( 'content-type' => 'application/rss+xml; charset=UTF-8' ),
			'body'     => $answer,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * An RSS body.
	 *
	 * @param string                                 $title The feed's title.
	 * @param list<array{0: string, 1: int|null}>    $items Each title with its age in seconds, or null for no date.
	 */
	private function rss( string $title, array $items ): string {
		$body = '';
		foreach ( $items as $item ) {
			$date  = null === $item[1] ? '' : '<pubDate>' . gmdate( DATE_RSS, time() - $item[1] ) . '</pubDate>';
			$body .= '<item><title>' . $item[0] . '</title><link>https://example.org/</link>' . $date . '</item>';
		}
		return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>' . $title . '</title><link>https://example.org/</link><description>d</description>' . $body . '</channel></rss>';
	}

	/**
	 * Add a ticker.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int|WP_Error
	 */
	private function ticker( array $data = array() ): int|WP_Error {
		return ContentItems::insert(
			array_merge(
				array(
					'location_id'   => $this->location,
					'kind'          => ContentItems::KIND_TICKER,
					'post_count'    => 3,
					'ticker_source' => ContentItems::TICKER_FEEDS,
					'ticker_feeds'  => $this->feeds( array( self::HEALTH => '' ) ),
					'ticker_every'  => 60,
				),
				$data
			)
		);
	}

	/**
	 * The column's JSON.
	 *
	 * @param array<string, string> $feeds Name by address.
	 */
	private function feeds( array $feeds ): string {
		$list = array();
		foreach ( $feeds as $url => $name ) {
			$list[] = array(
				'url'  => $url,
				'name' => $name,
			);
		}
		return (string) wp_json_encode( $list, JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Today's first ticker on the panel's manifest.
	 *
	 * @return array<string, mixed>|null
	 */
	private function shown(): ?array {
		$manifest = Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY );
		return $manifest['tickers'][0] ?? null;
	}

	/**
	 * Move every kept read back in time, so the next refresh finds it due.
	 */
	private function age( int $seconds ): void {
		$stored = (array) get_option( TickerFeeds::OPTION, array() );
		foreach ( $stored as $url => $entry ) {
			$entry['fetched_at'] -= $seconds;
			$entry['tried_at']   -= $seconds;
			if ( $entry['failing_since'] > 0 ) {
				$entry['failing_since'] -= $seconds;
			}
			$stored[ $url ] = $entry;
		}
		update_option( TickerFeeds::OPTION, $stored, false );
	}

	private function clear(): void {
		Signal::flush();
		$files = glob( Signal::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			unlink( $file );
		}
	}

	private function signalled(): bool {
		Signal::flush();
		return file_exists( Signal::path() . '/' . Signal::name( $this->location, Signal::CONTENT ) . '.txt' );
	}

	public function test_a_ticker_names_its_feeds_within_the_rules(): void {
		self::assertIsInt( $this->ticker(), 'Feeds alone.' );
		self::assertIsInt( $this->ticker( array( 'ticker_source' => ContentItems::TICKER_BOTH, 'ticker_site' => 'News', 'ticker_show' => 3 ) ), 'Both, with a name for the site.' );
		self::assertIsInt( ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_TICKER, 'post_count' => 3, 'ticker_site' => 'News' ) ), 'Posts alone, by default.' );
		$five = array();
		for ( $i = 1; $i <= ContentItems::FEEDS_MAX; $i++ ) {
			$five[ 'https://f' . $i . '.example.org/feed' ] = 'Feed ' . $i;
		}
		self::assertIsInt( $this->ticker( array( 'ticker_feeds' => $this->feeds( $five ) ) ), 'Five feeds.' );
		$six = $five + array( 'https://f6.example.org/feed' => '' );

		$news     = self::factory()->category->create();
		$refusals = array(
			'ticker_source'   => array( array( 'ticker_source' => 'atom' ) ),
			'ticker_feeds'    => array(
				array( 'ticker_feeds' => '' ),
				array( 'ticker_feeds' => '[]' ),
				array( 'ticker_feeds' => '{"url":"https://a.example.org/"}' ),
				array( 'ticker_feeds' => 'not json' ),
				array( 'ticker_feeds' => $this->feeds( $six ) ),
				array( 'ticker_feeds' => '[{"url":"https://a.example.org/"},{"url":"https://a.example.org/"}]' ),
				array( 'ticker_feeds' => '[{"url":"ftp://a.example.org/feed"}]' ),
				array( 'ticker_feeds' => '[{"url":"javascript:alert(1)"}]' ),
				array( 'ticker_feeds' => '[{"url":"https://"}]' ),
				array( 'ticker_feeds' => '[{"url":3}]' ),
				array( 'ticker_feeds' => '[{"url":"https://a.example.org/","name":3}]' ),
				array( 'ticker_feeds' => '["https://a.example.org/"]' ),
				array( 'ticker_feeds' => $this->feeds( array( 'https://a.example.org/' => '<b>Bold</b>' ) ) ),
				array( 'ticker_feeds' => $this->feeds( array( 'https://a.example.org/' => str_repeat( 'n', ContentItems::FEED_NAME_MAX + 1 ) ) ) ),
				array( 'ticker_feeds' => $this->feeds( array( 'https://a.example.org/' . str_repeat( 'p', ContentItems::FEED_URL_MAX ) => '' ) ) ),
				array( 'ticker_source' => ContentItems::TICKER_POSTS, 'ticker_every' => 0 ),
			),
			'ticker_every'    => array(
				array( 'ticker_every' => ContentItems::FEED_EVERY_RANGE[0] - 1 ),
				array( 'ticker_every' => ContentItems::FEED_EVERY_RANGE[1] + 1 ),
				array( 'ticker_source' => ContentItems::TICKER_POSTS, 'ticker_feeds' => '' ),
			),
			'ticker_site'     => array( array( 'ticker_site' => 'News' ) ),
			'post_categories' => array( array( 'post_categories' => (string) $news ) ),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = $this->ticker( $case );
				self::assertWPError( $error, $column . ' ' . wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}

		$image = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_PAGE, 'url' => 'https://example.org/', 'ticker_show' => 1 ) );
		self::assertWPError( $image, 'Another kind keeps every ticker column empty.' );
		self::assertSame( 'ticker_show', $image->get_error_data()['column'] ?? '' );
	}

	public function test_saving_a_ticker_that_reads_feeds_asks_for_a_reading(): void {
		ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_TICKER, 'post_count' => 3 ) );
		self::assertFalse( wp_next_scheduled( TickerFeeds::HOOK ), 'Posts alone read nothing.' );
		$id = $this->ticker();
		self::assertIsInt( $id );
		self::assertIsInt( wp_next_scheduled( TickerFeeds::HOOK ) );
		wp_clear_scheduled_hook( TickerFeeds::HOOK );
		self::assertTrue( ContentItems::update( $id, array( 'ticker_every' => 90 ) ) );
		self::assertIsInt( wp_next_scheduled( TickerFeeds::HOOK ), 'An edit too.' );
	}

	public function test_the_site_reads_the_feeds_and_the_panel_gets_their_headlines(): void {
		$this->answers[ self::HEALTH ] = $this->rss( 'Health &amp; Care', array( array( 'Flu shots', 600 ), array( 'Old news', 8 * DAY_IN_SECONDS ), array( '', 60 ), array( 'Undated', null ), array( 'Vaccines &lt;b&gt;now&lt;/b&gt;', 60 ) ) );
		$this->answers[ self::CITY ]   = $this->rss( 'City', array( array( 'Bus routes', 120 ), array( 'Road works', HOUR_IN_SECONDS ) ) );
		$this->ticker( array( 'ticker_feeds' => $this->feeds( array( self::HEALTH => '', self::CITY => 'Town hall' ) ), 'post_count' => 2, 'post_offset' => 1, 'post_days' => 7, 'ticker_show' => ContentItems::TICKER_SOURCE | ContentItems::TICKER_AGE ) );
		self::assertNull( $this->shown(), 'Nothing read yet: nothing to show.' );

		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH, self::CITY ), $this->asked );
		self::assertTrue( $this->signalled(), 'New headlines reach the panels.' );

		$shown = $this->shown();
		self::assertIsArray( $shown );
		$lines = $shown['headlines'];
		self::assertSame( array( 'Flu shots', 'Road works', 'Undated' ), array_column( $lines, 'text' ), 'Each feed skips its newest, keeps two within seven days and an undated title last; all newest first.' );
		self::assertSame( array( 'Health & Care', 'Town hall', 'Health & Care' ), array_column( $lines, 'source' ), 'A feed goes by its name, else its own title.' );
		self::assertEqualsWithDelta( time() - 600, $lines[0]['at'], 5 );
		self::assertNull( $lines[2]['at'] );

		ContentItems::update( (int) $shown['id'], array( 'ticker_show' => 0, 'post_offset' => 0 ) );
		$plain = $this->shown();
		self::assertIsArray( $plain );
		self::assertSame( array( 'Vaccines now', 'Bus routes' ), array_slice( array_column( $plain['headlines'], 'text' ), 0, 2 ), 'Plain text, the markup gone.' );
		self::assertSame( array( '' ), array_values( array_unique( array_column( $plain['headlines'], 'source' ) ) ), 'No source unless the ticker shows it.' );
		self::assertSame( array( null ), array_values( array_unique( array_column( $plain['headlines'], 'at' ) ) ), 'No date unless the ticker shows it.' );
		self::assertNotSame( $shown['version'], $plain['version'] );
	}

	public function test_an_item_without_a_title_shows_its_description(): void {
		$long  = str_repeat( 'Word ', 40 ) . 'end';
		$items = '<item><description> Penalties were &lt;b&gt;reduced&lt;/b&gt;
			by four years </description><pubDate>' . gmdate( DATE_RSS, time() - 60 ) . '</pubDate></item>'
			. '<item><description>' . $long . '</description><pubDate>' . gmdate( DATE_RSS, time() - 120 ) . '</pubDate></item>'
			. '<item><link>https://example.org/empty</link><pubDate>' . gmdate( DATE_RSS, time() - 180 ) . '</pubDate></item>';
		$this->answers[ self::HEALTH ] = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>News</title><link>https://example.org/</link><description>d</description>' . $items . '</channel></rss>';
		$this->ticker();
		TickerFeeds::refresh();

		$shown = $this->shown();
		self::assertIsArray( $shown, 'A feed of title-less items still has headlines (#1035).' );
		$lines = array_column( $shown['headlines'], 'text' );
		self::assertCount( 2, $lines, 'An item with neither a title nor a description is skipped.' );
		self::assertSame( 'Penalties were reduced by four years', $lines[0], 'The description, plain and on one line.' );
		self::assertSame( str_repeat( 'Word ', 30 ) . 'Word…', $lines[1], 'Cut at a word within the limit, with an ellipsis.' );
		self::assertLessThanOrEqual( TickerFeeds::SUMMARY_MAX, mb_strlen( $lines[1] ) );
	}

	public function test_the_content_list_warns_on_a_ticker_an_earlier_one_keeps_off_the_strip(): void {
		$first  = (int) $this->ticker( array( 'position' => 1 ) );
		$second = (int) $this->ticker( array( 'position' => 2 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$behind = function (): array {
			$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/content' );
			$request->set_param( 'location_id', $this->location );
			$data = rest_get_server()->dispatch( $request )->get_data();
			return array_column( $data['items'], 'ticker_behind', 'id' );
		};
		self::assertSame( array( $first => false, $second => true ), $behind(), 'The first ticker that does not take turns keeps the strip (#1038).' );

		ContentItems::update( $first, array( 'ticker_on' => 2, 'ticker_off' => 1 ) );
		self::assertSame( array( $first => false, $second => false ), $behind(), 'An earlier ticker that takes turns hands the strip over.' );

		ContentItems::update( $first, array( 'ticker_on' => 0, 'ticker_off' => 0, 'position' => 3 ) );
		self::assertSame( array( $second => false, $first => true ), $behind(), 'Play order decides which comes first.' );

		ContentItems::update( $second, array( 'paused' => 1 ) );
		self::assertSame( array( $second => false, $first => false ), $behind(), 'A paused ticker keeps nothing off the strip (#1040).' );
	}

	public function test_the_posts_and_the_feeds_mix_newest_first(): void {
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'From the feed', 2 * HOUR_IN_SECONDS ) ) );
		self::factory()->post->create(
			array(
				'post_title' => 'Older post',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - 5 * HOUR_IN_SECONDS ),
			)
		);
		self::factory()->post->create(
			array(
				'post_title' => 'Newer post',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$this->ticker( array( 'ticker_source' => ContentItems::TICKER_BOTH, 'ticker_show' => ContentItems::TICKER_SOURCE ) );
		TickerFeeds::refresh();
		$shown = $this->shown();
		self::assertIsArray( $shown );
		self::assertSame( array( 'Newer post', 'From the feed', 'Older post' ), array_column( $shown['headlines'], 'text' ) );
		self::assertSame( array( 'Our & School', 'Health', 'Our & School' ), array_column( $shown['headlines'], 'source' ), 'The site goes by its own name.' );

		ContentItems::update( (int) $shown['id'], array( 'ticker_site' => 'Newsroom' ) );
		$named = $this->shown();
		self::assertIsArray( $named );
		self::assertSame( 'Newsroom', $named['headlines'][0]['source'], 'Or by the name the ticker gives it.' );
	}

	public function test_the_titles_alternate_or_go_one_source_at_a_time_when_asked(): void {
		$this->answers[ self::HEALTH ] = $this->rss(
			'Health',
			array(
				array( 'Health 1', 1 * HOUR_IN_SECONDS ),
				array( 'Health 2', 2 * HOUR_IN_SECONDS ),
				array( 'Health 3', 3 * HOUR_IN_SECONDS ),
			)
		);
		$this->answers[ self::CITY ]   = $this->rss( 'City', array( array( 'City 1', 5 * HOUR_IN_SECONDS ), array( 'City 2', 6 * HOUR_IN_SECONDS ) ) );
		self::factory()->post->create(
			array(
				'post_title' => 'Post 1',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - 4 * HOUR_IN_SECONDS ),
			)
		);
		$id = $this->ticker(
			array(
				'ticker_source' => ContentItems::TICKER_BOTH,
				'ticker_feeds'  => $this->feeds(
					array(
						self::HEALTH => '',
						self::CITY   => '',
					)
				),
			)
		);
		self::assertIsInt( $id );
		TickerFeeds::refresh();

		$by_date = $this->shown();
		self::assertIsArray( $by_date );
		self::assertSame( array( 'Health 1', 'Health 2', 'Health 3', 'Post 1', 'City 1', 'City 2' ), array_column( $by_date['headlines'], 'text' ), 'By date is the default, every title by its moment.' );

		ContentItems::update( $id, array( 'ticker_order' => ContentItems::TICKER_ALTERNATE ) );
		$alternate = $this->shown();
		self::assertIsArray( $alternate );
		self::assertSame( array( 'Post 1', 'Health 1', 'City 1', 'Health 2', 'City 2', 'Health 3' ), array_column( $alternate['headlines'], 'text' ), 'One title of each source in turn: the site, then the feeds in order.' );
		self::assertNotSame( $by_date['version'], $alternate['version'], 'A new order redraws the ticker.' );

		ContentItems::update( $id, array( 'ticker_order' => ContentItems::TICKER_GROUPED ) );
		$grouped = $this->shown();
		self::assertIsArray( $grouped );
		self::assertSame( array( 'Post 1', 'Health 1', 'Health 2', 'Health 3', 'City 1', 'City 2' ), array_column( $grouped['headlines'], 'text' ), 'Each source whole before the next.' );
	}

	public function test_a_feed_is_read_again_only_when_due_and_quietly_when_unchanged(): void {
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'One', 60 ) ) );
		$this->ticker();
		TickerFeeds::refresh();
		$this->clear();
		$this->asked = array();

		TickerFeeds::refresh();
		self::assertSame( array(), $this->asked, 'Read within its interval: not asked again.' );
		wp_clear_scheduled_hook( TickerFeeds::HOOK );
		self::assertNotNull( $this->shown() );
		self::assertFalse( wp_next_scheduled( TickerFeeds::HOOK ), 'The manifest asks nothing while none is due.' );

		$this->age( 59 * MINUTE_IN_SECONDS );
		TickerFeeds::refresh();
		self::assertSame( array(), $this->asked, 'Not yet an hour.' );

		$this->age( 2 * MINUTE_IN_SECONDS );
		wp_clear_scheduled_hook( TickerFeeds::HOOK );
		$this->shown();
		self::assertIsInt( wp_next_scheduled( TickerFeeds::HOOK ), 'A manifest that finds a feed due asks for a reading.' );
		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH ), $this->asked );
		self::assertFalse( $this->signalled(), 'The same headlines leave the panels alone.' );

		$this->age( 61 * MINUTE_IN_SECONDS );
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'Two', 30 ), array( 'One', 60 ) ) );
		TickerFeeds::refresh();
		self::assertTrue( $this->signalled() );
	}

	public function test_the_shortest_interval_asked_for_an_address_wins(): void {
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'One', 60 ) ) );
		$this->ticker( array( 'ticker_every' => 240 ) );
		$this->ticker( array( 'ticker_every' => 30 ) );
		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH ), $this->asked, 'One address, read once for both.' );
		$this->asked = array();
		$this->age( 31 * MINUTE_IN_SECONDS );
		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH ), $this->asked );
	}

	public function test_a_failing_feed_keeps_its_headlines_and_says_so(): void {
		$id = $this->ticker( array( 'ticker_feeds' => $this->feeds( array( self::HEALTH => 'Health', self::CITY => '' ) ) ) );
		self::assertIsInt( $id );
		$item  = (array) ContentItems::find( $id );
		$texts = array_column( TickerFeeds::status( $item ), 'text' );
		self::assertSame( array( 'Not read yet: the site reads it in the next minutes.', 'Not read yet: the site reads it in the next minutes.' ), $texts );

		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'Flu shots', 60 ), array( 'Hours', 120 ) ) );
		$this->answers[ self::CITY ]   = 0;
		TickerFeeds::refresh();
		$status = TickerFeeds::status( $item );
		self::assertTrue( $status[0]['ok'] );
		self::assertStringStartsWith( 'Read at ', $status[0]['text'] );
		self::assertStringEndsWith( ': 2 headlines from Health.', $status[0]['text'] );
		self::assertFalse( $status[1]['ok'] );
		self::assertStringEndsWith( '; it has no headline to show yet.', $status[1]['text'] );
		self::assertSame( array( self::CITY ), array_column( TickerFeeds::failing(), 'url' ) );

		$this->age( 2 * HOUR_IN_SECONDS );
		$since                         = TickerFeeds::failing()[0]['since'];
		$this->answers[ self::HEALTH ] = 500;
		$this->clear();
		TickerFeeds::refresh();
		self::assertFalse( $this->signalled(), 'A failure changes nothing on the panels.' );
		$shown = $this->shown();
		self::assertIsArray( $shown );
		self::assertSame( array( 'Flu shots', 'Hours' ), array_column( $shown['headlines'], 'text' ), 'The last headlines stay.' );
		$failing = TickerFeeds::failing();
		self::assertSame( array( self::HEALTH, self::CITY ), array_column( $failing, 'url' ) );
		self::assertSame( $since, $failing[1]['since'], 'Failing since the first failure, not the last.' );
		self::assertStringEndsWith( '; its last 2 headlines stay on the panels.', TickerFeeds::status( $item )[0]['text'] );

		$this->asked = array();
		TickerFeeds::refresh();
		self::assertSame( array(), $this->asked, 'A failure waits its retry.' );
		$this->age( TickerFeeds::RETRY );
		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH, self::CITY ), $this->asked, 'Then it is tried again, ahead of the interval.' );

		$this->age( TickerFeeds::RETRY );
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'Back', 10 ) ) );
		TickerFeeds::refresh();
		self::assertSame( array( self::CITY ), array_column( TickerFeeds::failing(), 'url' ), 'A reading clears the failure.' );
	}

	public function test_needs_a_look_names_a_failing_feed_to_whoever_manages_content(): void {
		$this->answers[ self::HEALTH ] = 404;
		$this->ticker();
		TickerFeeds::refresh();
		$locations = array();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array(), array_filter( OverviewPage::attention( $locations ), static fn( array $line ): bool => str_contains( (string) wp_json_encode( $line ), 'health.example.org' ) ) );
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new \WP_User( $manager ) )->add_role( Roles::MANAGER );
		wp_set_current_user( $manager );
		$lines = array_values( array_filter( OverviewPage::attention( $locations ), static fn( array $line ): bool => str_contains( (string) wp_json_encode( $line, JSON_UNESCAPED_SLASHES ), self::HEALTH ) ) );
		self::assertCount( 1, $lines );
	}

	public function test_an_address_no_ticker_names_is_forgotten(): void {
		$this->answers[ self::HEALTH ] = $this->rss( 'Health', array( array( 'One', 60 ) ) );
		$this->answers[ self::CITY ]   = $this->rss( 'City', array( array( 'Two', 60 ) ) );
		$id = $this->ticker( array( 'ticker_feeds' => $this->feeds( array( self::HEALTH => '', self::CITY => '' ) ) ) );
		self::assertIsInt( $id );
		TickerFeeds::refresh();
		self::assertSame( array( self::HEALTH, self::CITY ), array_keys( (array) get_option( TickerFeeds::OPTION ) ) );
		ContentItems::update( $id, array( 'ticker_feeds' => $this->feeds( array( self::CITY => '' ) ) ) );
		TickerFeeds::refresh();
		self::assertSame( array( self::CITY ), array_keys( (array) get_option( TickerFeeds::OPTION ) ) );
		ContentItems::delete( $id );
		TickerFeeds::refresh();
		self::assertFalse( get_option( TickerFeeds::OPTION ), 'Nothing left to keep.' );
	}

	public function test_a_stored_reading_is_read_leniently(): void {
		$this->ticker();
		update_option(
			TickerFeeds::OPTION,
			array(
				self::HEALTH => array(
					'title'         => array( 'not text' ),
					'items'         => array( array( 'title' => 'Kept', 'at' => 'soon' ), array( 'title' => '' ), 'junk', array( 'at' => 3 ) ),
					'fetched_at'    => time(),
					'tried_at'      => time(),
					'failing_since' => 0,
				),
				7            => 'junk',
			),
			false
		);
		$shown = $this->shown();
		self::assertIsArray( $shown );
		self::assertSame( array( 'Kept' ), array_column( $shown['headlines'], 'text' ) );
	}

	public function test_the_content_route_takes_a_list_of_feeds_and_reports_each(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_body_params(
			array(
				'location_id'   => $this->location,
				'kind'          => 'ticker',
				'post_count'    => 4,
				'ticker_source' => 'both',
				'ticker_every'  => 45,
				'ticker_feeds'  => array(
					array(
						'url'  => ' ' . self::HEALTH . ' ',
						'name' => ' Health ',
					),
					array(
						'url'  => '',
						'name' => 'Dropped',
					),
					array( 'url' => self::CITY . '?a=%20b' ),
				),
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'The latest 4 posts and 2 feeds', $data['title'] );
		self::assertSame(
			array(
				array(
					'url'  => self::HEALTH,
					'name' => 'Health',
				),
				array(
					'url'  => self::CITY . '?a=%20b',
					'name' => '',
				),
			),
			ContentItems::feeds( $data ),
			'Trimmed, a row without an address dropped, an escaped address kept as typed.'
		);
		self::assertCount( 2, $data['feeds_status'] );

		$request = new WP_REST_Request( 'PUT', '/' . DevicesController::NAMESPACE . '/content/' . $data['id'] );
		$request->set_body_params(
			array(
				'ticker_source'   => 'feeds',
				'ticker_feeds'    => array(),
				'post_categories' => array(),
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 400, $answer->get_status(), 'Feeds alone need a feed.' );

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_body_params(
			array(
				'location_id'   => $this->location,
				'kind'          => 'ticker',
				'post_count'    => 4,
				'ticker_source' => 'feeds',
				'ticker_every'  => 30,
				'ticker_feeds'  => array( array( 'url' => self::CITY ) ),
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $answer->get_status() );
		self::assertSame( '1 feed', $answer->get_data()['title'] );
	}
}
