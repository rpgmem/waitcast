<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Media;
use WaitCast\Content\Posts;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Layouts;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The site's posts on a panel (#100): the posts item's rules, the entries
 * the manifest expands it into, and the card's template.
 *
 * @covers \WaitCast\Content\Posts
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Panel\Layouts
 */
final class PostsTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;
	private int $panel;
	private int $news;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		remove_all_filters( 'pre_get_shortlink' );
		delete_option( Settings::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		$this->news  = self::factory()->category->create( array( 'name' => 'News &amp; events' ) );
	}

	/**
	 * A published post, a day older per step back.
	 *
	 * @param array<string, mixed> $data Post fields.
	 */
	private function post( int $days_ago, array $data = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'Post ' . $days_ago,
					'post_excerpt' => 'Short <b>summary</b> &amp; more.',
					'post_date'    => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
				),
				$data
			)
		);
	}

	/**
	 * Add a posts item.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int|WP_Error
	 */
	private function item( array $data ): int|WP_Error {
		return ContentItems::insert( array_merge( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_POST ), $data ) );
	}

	/**
	 * Today's visual entries for the panel.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function entries(): array {
		return Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['items'];
	}

	public function test_a_posts_item_names_one_post_or_a_count(): void {
		$post = $this->post( 1 );
		self::assertIsInt( $this->item( array( 'post_id' => $post ) ) );
		self::assertIsInt( $this->item( array( 'post_count' => 10, 'post_categories' => (string) $this->news ) ) );
		self::assertIsInt( $this->item( array( 'post_id' => self::factory()->post->create( array( 'post_type' => 'page' ) ) ) ), 'A page can be chosen too.' );

		$draft    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$secret   = $this->post( 1, array( 'post_password' => 'fake-secret' ) );
		$refusals = array(
			'post_id'         => array(
				array( 'post_id' => $draft ),
				array( 'post_id' => $secret ),
				array( 'post_id' => 999999 ),
				array( 'post_id' => self::factory()->attachment->create() ),
				array( 'post_id' => $post, 'post_count' => 2 ),
				array( 'post_id' => $post, 'post_offset' => 1 ),
				array( 'post_id' => $post, 'post_days' => 7 ),
			),
			'post_count'      => array(
				array(),
				array( 'post_count' => 11 ),
			),
			'post_categories' => array(
				array( 'post_count' => 2, 'post_categories' => '999999' ),
				array( 'post_count' => 2, 'post_categories' => 'news' ),
			),
			'attachment_id'   => array(
				array( 'post_count' => 2, 'url' => 'https://example.org/' ),
			),
			'post_show'       => array(
				array( 'post_count' => 2, 'post_show' => 8 ),
			),
			'post_offset'     => array(
				array( 'post_count' => 2, 'post_offset' => ContentItems::POST_OFFSET_MAX + 1 ),
				array( 'post_count' => 2, 'post_offset' => -1 ),
			),
			'post_days'       => array(
				array( 'post_count' => 2, 'post_days' => ContentItems::POST_DAYS_MAX + 1 ),
				array( 'post_count' => 2, 'post_days' => -1 ),
			),
		);
		foreach ( $refusals as $field => $cases ) {
			foreach ( $cases as $case ) {
				$error = $this->item( $case );
				self::assertWPError( $error, $field . ' ' . wp_json_encode( $case ) );
				self::assertSame( $field, $error->get_error_data()['column'] ?? '', wp_json_encode( $case ) );
			}
		}

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$wrong = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $image, 'post_count' => 2 ) );
		self::assertWPError( $wrong, 'Another kind carries no post fields.' );
		$skips = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $image, 'post_offset' => 1 ) );
		self::assertWPError( $skips, 'Nor a skip.' );
		$recent = ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $image, 'post_days' => 7 ) );
		self::assertWPError( $recent, 'Nor an age.' );
	}

	public function test_a_latest_posts_item_leaves_out_posts_older_than_its_days(): void {
		$week  = $this->post( 6, array( 'post_category' => array( $this->news ) ) );
		$today = $this->post( 0, array( 'post_category' => array( $this->news ) ) );
		$this->post( 40, array( 'post_category' => array( $this->news ) ) );
		$item = $this->item( array( 'post_count' => 5, 'post_days' => 30, 'post_categories' => (string) $this->news ) );
		self::assertIsInt( $item );
		self::assertSame( 30, ContentItems::find( $item )['post_days'] ?? null );
		self::assertSame( array( $today, $week ), array_column( $this->entries(), 'post' ), 'Only the posts of the last 30 days.' );

		ContentItems::update( $item, array( 'post_days' => 1 ) );
		self::assertSame( array( $today ), array_column( $this->entries(), 'post' ) );

		ContentItems::update( $item, array( 'post_days' => 0 ) );
		self::assertCount( 3, $this->entries(), '0 is any age.' );

		wp_update_post( array( 'ID' => $today, 'post_status' => 'draft' ) );
		wp_update_post( array( 'ID' => $week, 'post_status' => 'draft' ) );
		ContentItems::update( $item, array( 'post_days' => 30 ) );
		self::assertSame( array(), $this->entries(), 'Nothing that recent: the item plays nothing, and the panel moves on.' );
	}

	public function test_a_latest_posts_item_skips_the_newest_it_is_told_to(): void {
		$posts = array();
		foreach ( array( 5, 4, 3, 2, 1 ) as $age ) {
			$posts[ $age ] = $this->post( $age, array( 'post_category' => array( $this->news ) ) );
		}
		$this->post( 0 );
		$first = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $this->news ) );
		$then  = $this->item( array( 'post_count' => 2, 'post_offset' => 2, 'post_categories' => (string) $this->news, 'position' => 1 ) );
		self::assertIsInt( $then );
		self::assertSame( 2, ContentItems::find( $then )['post_offset'] ?? null );

		$entries = $this->entries();
		self::assertSame( array( $posts[1], $posts[2], $posts[3], $posts[4] ), array_column( $entries, 'post' ), 'The second item follows on from the first, within its own categories.' );
		self::assertSame( array( $first, $first, $then, $then ), array_column( $entries, 'id' ) );

		ContentItems::update( $then, array( 'post_offset' => 4 ) );
		self::assertSame( array( $posts[1], $posts[2], $posts[5] ), array_column( $this->entries(), 'post' ), 'Fewer left than the count: only what remains.' );

		ContentItems::update( $then, array( 'post_offset' => 5 ) );
		self::assertSame( array( $first, $first ), array_column( $this->entries(), 'id' ), 'Skipping every post leaves the item empty, and the panel moves on.' );
	}

	public function test_the_latest_posts_of_a_category_play_newest_first(): void {
		$old    = $this->post( 3, array( 'post_category' => array( $this->news ) ) );
		$new    = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$middle = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$this->post( 0 );
		$this->post( 0, array( 'post_category' => array( $this->news ), 'post_status' => 'draft' ) );
		$this->post( 0, array( 'post_category' => array( $this->news ), 'post_password' => 'fake-secret' ) );
		$item = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $this->news, 'duration' => 20, 'time_from' => '08:00:00', 'time_to' => '12:00:00' ) );
		self::assertIsInt( $item );

		$entries = $this->entries();
		self::assertSame( array( $new, $middle ), array_column( $entries, 'post' ) );
		self::assertSame( array( $item, $item ), array_column( $entries, 'id' ) );
		self::assertArrayNotHasKey( 'count', $entries[0]['card'], 'The panel counts the position across its whole rotation (#119).' );
		self::assertSame( 20, $entries[0]['seconds'] );
		self::assertSame( '08:00', $entries[0]['from'] );
		self::assertSame( '12:00', $entries[0]['to'] );
		self::assertNotContains( $old, array_column( $entries, 'post' ) );

		$all = $this->item( array( 'post_count' => 10 ) );
		self::assertIsInt( $all );
		self::assertSame( array( $new, $middle, 0, $old ), array_map( static fn ( array $entry ): int => $entry['post'] === $new || $entry['post'] === $middle || $entry['post'] === $old ? $entry['post'] : 0, $this->entries() ), 'Without categories, every published post without a password, less the two the first item plays (#261).' );
	}

	public function test_a_post_in_two_categories_plays_once_and_the_next_item_fills_its_count(): void {
		$events = self::factory()->category->create( array( 'name' => 'Events' ) );
		$both   = $this->post( 1, array( 'post_category' => array( $this->news, $events ) ) );
		$news   = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$event2 = $this->post( 3, array( 'post_category' => array( $events ) ) );
		$event3 = $this->post( 4, array( 'post_category' => array( $events ) ) );
		$first  = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $this->news ) );
		$second = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $events, 'position' => 1 ) );
		self::assertIsInt( $second );

		$entries = $this->entries();
		self::assertSame( array( $both, $news, $event2, $event3 ), array_column( $entries, 'post' ), 'The shared post plays from the first item; the second takes the next one.' );
		self::assertSame( array( $first, $first, $second, $second ), array_column( $entries, 'id' ) );

		ContentItems::update( $first, array( 'position' => 2 ) );
		self::assertSame( array( $both, $event2, $news ), array_column( $this->entries(), 'post' ), 'The list\'s order decides which item keeps it; News has no other post to fill with.' );

		ContentItems::update( $second, array( 'post_offset' => 1 ) );
		self::assertSame( array( $event2, $event3, $both, $news ), array_column( $this->entries(), 'post' ), 'The offset counts the item\'s own list, so the shared post it passes over is free for the next item.' );
	}

	public function test_a_post_chosen_by_hand_keeps_its_post_wherever_it_sits(): void {
		$latest = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$older  = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$oldest = $this->post( 3, array( 'post_category' => array( $this->news ) ) );
		$list   = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $this->news ) );
		$hand   = $this->item( array( 'post_id' => $latest, 'position' => 1 ) );
		self::assertIsInt( $hand );
		self::assertSame( array( $older, $oldest, $latest ), array_column( $this->entries(), 'post' ) );
		self::assertSame( array( $list, $list, $hand ), array_column( $this->entries(), 'id' ) );

		$twice = $this->item( array( 'post_id' => $latest, 'position' => 2 ) );
		self::assertIsInt( $twice );
		self::assertSame( array( $older, $oldest, $latest, $latest ), array_column( $this->entries(), 'post' ), 'Two items chosen by hand both play what they were told to.' );
	}

	public function test_a_paused_item_chosen_by_hand_claims_no_post(): void {
		$latest = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$older  = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$list   = $this->item( array( 'post_count' => 2, 'post_categories' => (string) $this->news ) );
		$hand   = $this->item( array( 'post_id' => $latest, 'position' => 1, 'paused' => 1 ) );
		self::assertIsInt( $hand );
		self::assertSame( array( $latest, $older ), array_column( $this->entries(), 'post' ), 'The latest posts play the post a paused item would have kept (#1040).' );
		self::assertSame( array( $list, $list ), array_column( $this->entries(), 'id' ) );
	}

	public function test_items_kept_to_different_panels_do_not_skip_each_others_posts(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Other', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$other = (int) $claim['device']['id'];
		$post  = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$next  = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'panels' => (string) $this->panel ) );
		$this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'panels' => (string) $other, 'position' => 1 ) );

		self::assertSame( array( $post ), array_column( $this->entries(), 'post' ) );
		self::assertSame( array( $post ), array_column( Schedule::manifest( (array) Devices::find( $other ), self::MONDAY )['items'], 'post' ), 'Each panel plays its own item\'s newest post.' );

		$this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'position' => 2 ) );
		self::assertSame( array( $post, $next ), array_column( $this->entries(), 'post' ), 'An item on every panel shares a panel with both, so it skips there.' );
	}

	public function test_items_in_separate_time_windows_may_play_the_same_post(): void {
		$latest   = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$older    = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$morning  = $this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'time_from' => '08:00', 'time_to' => '12:00' ) );
		$evening  = $this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'time_from' => '12:00', 'time_to' => '18:00', 'position' => 1 ) );
		self::assertIsInt( $morning );
		self::assertIsInt( $evening );
		self::assertSame( array( $latest, $latest ), array_column( $this->entries(), 'post' ), 'Windows that only touch play to different people, so both show the newest post (#303).' );

		ContentItems::update( $evening, array( 'time_from' => '11:00:00' ) );
		self::assertSame( array( $latest, $older ), array_column( $this->entries(), 'post' ), 'Overlapping windows still skip.' );

		ContentItems::update( $evening, array( 'time_from' => null, 'time_to' => null ) );
		self::assertSame( array( $latest, $older ), array_column( $this->entries(), 'post' ), 'An item without a window plays all day, so it overlaps every other.' );
	}

	public function test_a_post_chosen_by_hand_is_left_alone_only_where_its_window_overlaps(): void {
		$latest = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$older  = $this->post( 2, array( 'post_category' => array( $this->news ) ) );
		$this->item( array( 'post_count' => 1, 'post_categories' => (string) $this->news, 'time_from' => '13:00', 'time_to' => '17:00' ) );
		$hand = $this->item( array( 'post_id' => $latest, 'time_from' => '08:00', 'time_to' => '12:00', 'position' => 1 ) );
		self::assertIsInt( $hand );
		self::assertSame( array( $latest, $latest ), array_column( $this->entries(), 'post' ), 'The afternoon list keeps the newest post the morning plays by hand.' );

		ContentItems::update( $hand, array( 'time_from' => null, 'time_to' => null ) );
		self::assertSame( array( $older, $latest ), array_column( $this->entries(), 'post' ), 'A post chosen by hand for the whole day is skipped by every list.' );
	}

	public function test_the_card_shows_what_the_item_asks_for(): void {
		$post = $this->post( 1, array( 'post_category' => array( $this->news ) ) );
		$this->item( array( 'post_id' => $post ) );
		$card = $this->entries()[0]['card'];
		self::assertSame( 'Post 1', $card['title'] );
		self::assertSame( 'Short summary & more.', $card['excerpt'], 'Plain text, entities read.' );
		self::assertNull( $card['date'], 'Off by default.' );
		self::assertNull( $card['category'], 'Off by default.' );
		self::assertSame( Media::POST_SECONDS, $this->entries()[0]['seconds'] );

		ContentItems::update( (int) $this->entries()[0]['id'], array( 'post_show' => ContentItems::SHOW_DATE | ContentItems::SHOW_CATEGORY ) );
		$card = $this->entries()[0]['card'];
		self::assertNull( $card['excerpt'] );
		self::assertSame( 'News & events', $card['category'] );
		self::assertSame( wp_date( (string) get_option( 'date_format' ), (int) get_post_timestamp( $post ) ), $card['date'] );

		$bare = $this->post( 1, array( 'post_excerpt' => '', 'post_content' => '' ) );
		self::assertNull( Posts::entries( array( 'id' => 1, 'post_id' => $bare, 'post_count' => 0, 'post_offset' => 0, 'post_days' => 0, 'post_categories' => '', 'post_show' => ContentItems::SHOW_EXCERPT, 'kind' => 'post', 'duration' => null ) + $this->blank(), array( 'from' => null, 'to' => null, 'when' => 'always', 'waiting' => 0, 'frequency' => array( 'mode' => 'normal', 'every' => 0 ) ) )[0]['card']['excerpt'], 'No excerpt, nothing to show.' );
	}

	/**
	 * The other columns of an item, empty.
	 *
	 * @return array<string, mixed>
	 */
	private function blank(): array {
		return array(
			'location_id'   => $this->location,
			'attachment_id' => null,
			'url'           => '',
			'position'      => 0,
			'reload'        => 0,
			'starts_on'     => null,
			'ends_on'       => null,
			'weekdays'      => 127,
			'time_from'     => null,
			'time_to'       => null,
			'panels'        => '',
			'card_style'    => 'card',
			'card_fallback' => 'plain',
		);
	}

	public function test_the_address_is_the_short_link(): void {
		$post = $this->post( 1 );
		$this->item( array( 'post_id' => $post ) );
		$card = $this->entries()[0]['card'];
		self::assertSame( wp_get_shortlink( $post ), $card['link'], "WordPress's own ?p= address." );
		self::assertSame( Posts::address( wp_get_shortlink( $post ) ), $card['address'] );

		add_filter( 'pre_get_shortlink', static fn(): string => 'https://www.esc.test/f7Kq2/' );
		$card = $this->entries()[0]['card'];
		self::assertSame( 'https://www.esc.test/f7Kq2/', $card['link'], "A shortener's address wins." );
		self::assertSame( 'esc.test/f7Kq2', $card['address'] );

		remove_all_filters( 'pre_get_shortlink' );
		add_filter( 'pre_get_shortlink', static fn(): string => '' );
		add_filter( 'get_shortlink', '__return_empty_string' );
		self::assertSame( get_permalink( $post ), $this->entries()[0]['card']['link'], 'Without a short link, the permalink.' );
		remove_all_filters( 'get_shortlink' );
	}

	public function test_the_image_is_the_featured_image_and_a_post_without_one_plays_the_default(): void {
		$with  = $this->post( 1 );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $with );
		set_post_thumbnail( $with, $image );
		$without = $this->post( 2 );
		$this->item( array( 'post_count' => 2 ) );

		[ $first, $second ] = $this->entries();
		self::assertSame( Media::sources( $image ), $first['sources'] );
		self::assertSame( end( $first['sources'] )['url'], $first['url'] );
		self::assertGreaterThan( 0, $first['bytes'] );
		self::assertSame( $without, $second['post'] );
		self::assertSame( Posts::defaultSources(), $second['sources'] );
		self::assertSame( end( $second['sources'] )['url'], $second['url'] );
		self::assertSame( end( $second['sources'] )['bytes'], $second['bytes'] );

		$before = $first['version'];
		wp_update_post( array( 'ID' => $with, 'post_title' => 'Edited', 'post_modified_gmt' => '2030-01-01 00:00:00' ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2030-01-01 00:00:00' ), array( 'ID' => $with ) );
		clean_post_cache( $with );
		self::assertNotSame( $before, $this->entries()[0]['version'], 'An edited post is a new version.' );
	}

	public function test_the_built_in_default_image_ships_in_two_widths(): void {
		$sources = Posts::defaultSources();

		self::assertCount( count( Posts::DEFAULT_WIDTHS ), $sources );
		foreach ( $sources as $index => $source ) {
			$width = Posts::DEFAULT_WIDTHS[ $index ];
			self::assertStringEndsWith( 'assets/img/post-default-' . $width . '.jpg', $source['url'] );
			$file = dirname( __DIR__, 2 ) . '/assets/img/post-default-' . $width . '.jpg';
			$size = getimagesize( $file );
			self::assertIsArray( $size );
			self::assertSame( array( $width, intdiv( $width * 3, 4 ) ), array( $source['width'], $source['height'] ) );
			self::assertSame( array( $source['width'], $source['height'] ), array( $size[0], $size[1] ), 'The width and height said are the file\'s.' );
			self::assertSame( 'image/jpeg', $size['mime'] );
			self::assertSame( filesize( $file ), $source['bytes'] );
			self::assertLessThanOrEqual( Media::IMAGE_BYTES, $source['bytes'] );
		}
		self::assertSame( $sources[0]['url'], Posts::builtInUrl() );
	}

	public function test_a_chosen_default_image_replaces_the_built_in_one_until_it_is_deleted(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		Settings::update( array( 'post_image' => $image ) );
		$this->post( 1 );
		$this->item( array( 'post_count' => 1 ) );

		$chosen = $this->entries()[0];
		self::assertSame( Media::sources( $image ), $chosen['sources'] );

		wp_delete_attachment( $image, true );

		$after = $this->entries()[0];
		self::assertSame( Posts::defaultSources(), $after['sources'] );
		self::assertStringContainsString( 'post-default-', $after['url'] );
		self::assertNotSame( $chosen['version'], $after['version'], 'Another image is a new version.' );
	}

	public function test_a_post_that_can_no_longer_show_leaves_the_manifest(): void {
		$post = $this->post( 1 );
		$this->item( array( 'post_id' => $post ) );
		self::assertCount( 1, $this->entries() );
		wp_update_post( array( 'ID' => $post, 'post_status' => 'draft' ) );
		self::assertSame( array(), $this->entries() );
		self::assertSame( array(), Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['music'] );
	}

	public function test_a_manager_adds_a_posts_item_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init', rest_get_server() );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'location_id'     => $this->location,
					'kind'            => 'post',
					'post_id'         => '',
					'post_count'      => 3,
					'post_offset'     => 2,
					'post_days'       => 30,
					'post_categories' => array( $this->news ),
					'post_show'       => 7,
				)
			)
		);
		$answer = rest_do_request( $request );
		self::assertSame( 201, $answer->get_status(), wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( (string) $this->news, $data['post_categories'] );
		self::assertNull( $data['post_id'] );
		self::assertSame( 2, $data['post_offset'] );
		self::assertSame( 30, $data['post_days'] );
		self::assertSame( 'The latest 3 posts, after the 2 newest, of the last 30 days', $data['title'] );

		$post = $this->post( 1, array( 'post_title' => 'Open &amp; day' ) );
		$this->item( array( 'post_id' => $post ) );
		$list = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/content' );
		$list->set_query_params( array( 'location_id' => $this->location ) );
		$data = rest_do_request( $list )->get_data();
		self::assertContains( 'Open & day', array_column( $data['items'] ?? $data, 'title' ), (string) wp_json_encode( $data ) );
	}

	public function test_the_card_template_holds_its_strings(): void {
		$html = Layouts::templates();
		self::assertStringContainsString( '<template data-waitcast-post>', $html );
		foreach ( array( 'image', 'meta', 'category', 'date', 'title', 'excerpt', 'qr', 'address', 'dots' ) as $part ) {
			self::assertStringContainsString( 'data-wc-post="' . $part . '"', $html );
		}
		self::assertStringContainsString( 'Open on your phone', $html );
	}
}
