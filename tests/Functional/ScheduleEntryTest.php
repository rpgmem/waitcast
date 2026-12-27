<?php
/**
 * What each entry of a panel's manifest carries, kind by kind.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\PagePreview;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * The fields a panel reads off every entry: a version of twelve hex digits
 * that changes with what the entry shows and only with it, no reload but a
 * page's own, and no same-site frame but a page's own (#814 follow-up of
 * #802's mutation run).
 *
 * @covers \WaitCast\Content\Schedule
 */
final class ScheduleEntryTest extends WP_UnitTestCase {

	private const DAY = '2026-12-21';

	private int $location;
	private int $device;
	private int $image;

	public function set_up(): void {
		parent::set_up();
		delete_option( PagePreview::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->image    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->device = (int) $claim['device']['id'];
	}

	public function tear_down(): void {
		delete_option( PagePreview::OPTION );
		parent::tear_down();
	}

	/**
	 * Store an item of a kind.
	 *
	 * @param string               $kind    The kind.
	 * @param array<string, mixed> $columns Its columns.
	 */
	private function item( string $kind, array $columns ): int {
		$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location, 'kind' => $kind ), $columns ) );
		self::assertIsInt( $id, $kind );
		return $id;
	}

	/**
	 * The panel's manifest for the day.
	 *
	 * @return array<string, mixed>
	 */
	private function manifest(): array {
		return Schedule::manifest( (array) Devices::find( $this->device ), self::DAY );
	}

	/**
	 * The manifest's entries of one item, from any of its lists.
	 *
	 * @param int $id The item.
	 * @return list<array<string, mixed>>
	 */
	private function entries( int $id ): array {
		$manifest = $this->manifest();
		$found    = array();
		foreach ( array( 'items', 'music' ) as $list ) {
			foreach ( $manifest[ $list ] as $entry ) {
				if ( (int) $entry['id'] === $id ) {
					$found[] = $entry;
				}
			}
		}
		return $found;
	}

	/**
	 * The one entry of an item.
	 *
	 * @param int $id The item.
	 * @return array<string, mixed>
	 */
	private function entry( int $id ): array {
		$entries = $this->entries( $id );
		self::assertCount( 1, $entries, 'One entry for item ' . $id . '.' );
		return $entries[0];
	}

	/**
	 * The version of an item's entry after a change to its columns.
	 *
	 * @param int                  $id      The item.
	 * @param array<string, mixed> $columns The change.
	 */
	private function versionAfter( int $id, array $columns ): string {
		self::assertTrue( ContentItems::update( $id, $columns ) );
		return (string) $this->entry( $id )['version'];
	}

	/**
	 * Store what a page answered, as the daily job would.
	 *
	 * @param int                  $id      The item.
	 * @param array<string, mixed> $preview The preview.
	 */
	private function preview( int $id, array $preview ): void {
		$all        = (array) get_option( PagePreview::OPTION, array() );
		$all[ $id ] = $preview + array(
			'title'       => '',
			'description' => '',
			'site'        => '',
			'image'       => null,
			'embed'       => '',
			'checked'     => time(),
		);
		update_option( PagePreview::OPTION, $all, false );
	}

	public function test_every_entry_carries_a_short_version_no_reload_and_no_same_site_frame(): void {
		$ids = array(
			'image'        => $this->item( 'image', array( 'attachment_id' => $this->image ) ),
			'text'         => $this->item( 'text', array( 'caption_title' => 'Notice', 'caption_text' => 'Closed on Friday' ) ),
			'figures'      => $this->item( 'figures', array( 'caption_title' => 'Today' ) ),
			'countdown'    => $this->item( 'countdown', array( 'caption_title' => 'Holidays', 'countdown_at' => '2099-01-10 08:00:00' ) ),
			'link'         => $this->item( 'link', array( 'url' => 'https://example.org/news', 'caption_title' => 'News' ) ),
			'embed'        => $this->item( 'page', array( 'url' => 'https://video.test/watch' ) ),
			'card'         => $this->item( 'page', array( 'url' => 'https://www.refusing.test/news' ) ),
		);
		$this->preview( $ids['embed'], array( 'url' => 'https://video.test/watch', 'refused' => true, 'embed' => 'https://video.test/embed/1' ) );
		$this->preview( $ids['card'], array( 'url' => 'https://www.refusing.test/news', 'refused' => true, 'title' => 'Refusing news' ) );

		foreach ( $ids as $name => $id ) {
			$entry = $this->entry( $id );
			self::assertSame( $id, (int) $entry['id'], $name );
			self::assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', (string) $entry['version'], $name . ': twelve hex digits.' );
			self::assertSame( 0, $entry['reload'], $name . ': only a page reloads.' );
			self::assertFalse( $entry['same'], $name . ': only a page of this site is framed as one.' );
		}
		foreach ( array( 'text', 'figures', 'countdown', 'embed' ) as $name ) {
			self::assertSame( 0, $this->entry( $ids[ $name ] )['bytes'], $name . ' downloads nothing.' );
		}
		self::assertSame( 'refusing.test', $this->entry( $ids['card'] )['card']['category'], 'A card without a site name names the host, without www.' );
	}

	public function test_a_version_changes_with_what_the_entry_shows(): void {
		$second = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );

		$text     = $this->item( 'text', array( 'caption_title' => 'Notice', 'caption_text' => 'Closed' ) );
		$versions = array( (string) $this->entry( $text )['version'] );
		$versions[] = $this->versionAfter( $text, array( 'caption_title' => 'Warning' ) );
		$versions[] = $this->versionAfter( $text, array( 'caption_text' => 'Open' ) );
		self::assertCount( 3, array_unique( $versions ), 'A text: its title and its text.' );
		self::assertSame( end( $versions ), $this->versionAfter( $text, array( 'duration' => 20 ) ), 'Nothing it does not show.' );

		$figures = $this->item( 'figures', array( 'caption_title' => 'Today' ) );
		$before  = (string) $this->entry( $figures )['version'];
		self::assertNotSame( $before, $this->versionAfter( $figures, array( 'caption_title' => 'This week' ) ), 'Figures: their title.' );

		$countdown = $this->item( 'countdown', array( 'caption_title' => 'Holidays', 'countdown_at' => '2099-01-10 08:00:00' ) );
		$versions  = array( (string) $this->entry( $countdown )['version'] );
		$versions[] = $this->versionAfter( $countdown, array( 'countdown_at' => '2099-02-10 08:00:00' ) );
		$versions[] = $this->versionAfter( $countdown, array( 'countdown_show' => ContentItems::COUNTDOWN_CLOCK ) );
		$versions[] = $this->versionAfter( $countdown, array( 'caption_title' => 'Carnival' ) );
		$versions[] = $this->versionAfter( $countdown, array( 'caption_text' => 'No classes' ) );
		$versions[] = $this->versionAfter( $countdown, array( 'card_image' => $this->image ) );
		$versions[] = $this->versionAfter( $countdown, array( 'card_image' => $second ) );
		self::assertCount( 7, array_unique( $versions ), 'A countdown: its moment, what it shows, its title, its text and its picture.' );

		$link     = $this->item( 'link', array( 'url' => 'https://example.org/news', 'caption_title' => 'News' ) );
		$versions = array( (string) $this->entry( $link )['version'] );
		$versions[] = $this->versionAfter( $link, array( 'url' => 'https://example.org/other' ) );
		$versions[] = $this->versionAfter( $link, array( 'caption_title' => 'Other news' ) );
		$versions[] = $this->versionAfter( $link, array( 'caption_text' => 'Read it' ) );
		$versions[] = $this->versionAfter( $link, array( 'card_image' => $this->image ) );
		$versions[] = $this->versionAfter( $link, array( 'card_image' => $second ) );
		self::assertCount( 6, array_unique( $versions ), 'A link: its address, title, text and picture.' );

		$page = $this->item( 'page', array( 'url' => 'https://www.refusing.test/news' ) );
		$this->preview( $page, array( 'url' => 'https://www.refusing.test/news', 'refused' => true, 'title' => 'News' ) );
		$versions = array( (string) $this->entry( $page )['version'] );
		$this->preview( $page, array( 'url' => 'https://www.refusing.test/news', 'refused' => true, 'title' => 'Fresh news' ) );
		$versions[] = (string) $this->entry( $page )['version'];
		$this->preview( $page, array( 'url' => 'https://www.refusing.test/news', 'refused' => true, 'title' => 'Fresh news', 'description' => 'What changed' ) );
		$versions[] = (string) $this->entry( $page )['version'];
		$versions[] = $this->versionAfter( $page, array( 'card_image' => $this->image ) );
		self::assertCount( 4, array_unique( $versions ), 'A refusing page\'s card: its title, description and picture.' );

		$embed = $this->item( 'page', array( 'url' => 'https://video.test/watch' ) );
		$this->preview( $embed, array( 'url' => 'https://video.test/watch', 'refused' => true, 'embed' => 'https://video.test/embed/1' ) );
		$before = (string) $this->entry( $embed )['version'];
		$this->preview( $embed, array( 'url' => 'https://video.test/watch', 'refused' => true, 'embed' => 'https://video.test/embed/2' ) );
		self::assertNotSame( $before, (string) $this->entry( $embed )['version'], 'An embedded player: its address.' );
	}

	public function test_a_card_picture_that_no_longer_passes_as_an_image_is_left_out(): void {
		$countdown = $this->item( 'countdown', array( 'caption_title' => 'Holidays', 'countdown_at' => '2099-01-10 08:00:00', 'card_image' => $this->image ) );
		$link      = $this->item( 'link', array( 'url' => 'https://example.org/news', 'caption_title' => 'News', 'card_image' => $this->image ) );
		$page      = $this->item( 'page', array( 'url' => 'https://www.refusing.test/news', 'card_image' => $this->image ) );
		$this->preview( $page, array( 'url' => 'https://www.refusing.test/news', 'refused' => true ) );
		self::assertCount( 1, array_unique( array_map( fn( int $id ): string => (string) $this->entry( $id )['url'], array( $countdown, $link, $page ) ) ), 'Each draws the chosen picture.' );
		self::assertGreaterThan( 1, count( $this->entry( $page )['sources'] ), 'A card keeps every size of its picture.' );

		wp_update_post( array( 'ID' => $this->image, 'post_mime_type' => 'audio/mpeg' ) );
		self::assertSame( '', $this->entry( $countdown )['url'], 'The countdown draws no picture.' );
		self::assertSame( '', $this->entry( $link )['url'], 'The link card draws none.' );
		self::assertStringNotContainsString( 'canola', (string) $this->entry( $page )['url'], 'The page card falls back to the default picture.' );
	}

	public function test_a_countdown_whose_moment_came_plays_no_more(): void {
		$countdown = $this->item( 'countdown', array( 'caption_title' => 'Now', 'countdown_at' => '2099-01-10 08:00:00' ) );
		self::assertTrue( ContentItems::update( $countdown, array( 'countdown_at' => wp_date( 'Y-m-d H:i:s', time() ) ) ) );
		self::assertSame( array(), $this->entries( $countdown ), 'At its moment, it is over.' );
	}

	public function test_a_post_card_counts_its_picture_in_the_manifest_s_bytes(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Spring party' ) );
		set_post_thumbnail( $post, $this->image );
		$this->item( 'post', array( 'post_count' => 1 ) );
		$manifest = $this->manifest();
		self::assertCount( 1, $manifest['items'] );
		self::assertGreaterThan( 0, $manifest['items'][0]['bytes'] );
		self::assertSame( $manifest['items'][0]['bytes'], $manifest['bytes'], 'The total counts the post card\'s picture.' );
	}

	public function test_a_post_claimed_in_the_next_window_still_plays_in_the_one_before(): void {
		$post = self::factory()->post->create( array( 'post_title' => 'Spring party' ) );
		$this->item( 'post', array( 'post_id' => $post, 'time_from' => '12:00:00', 'time_to' => '16:00:00' ) );
		$latest = $this->item( 'post', array( 'post_count' => 1, 'time_from' => '08:00:00', 'time_to' => '12:00:00' ) );
		self::assertSame( array( $post ), array_map( static fn( array $entry ): int => (int) $entry['post'], $this->entries( $latest ) ), 'The windows only touch: the post plays in both.' );
	}

	public function test_a_group_s_common_list_is_a_list(): void {
		$other = $this->item( 'text', array( 'caption_title' => 'Only here', 'panels' => (string) $this->device ) );
		$all   = $this->item( 'text', array( 'caption_title' => 'Everywhere' ) );
		$items = array(
			(array) ContentItems::find( $other ),
			(array) ContentItems::find( $all ),
		);
		self::assertSame( array( $all ), array_map( static fn( array $item ): int => (int) $item['id'], Schedule::common( $items, array( $this->device, $this->device + 1 ) ) ) );
		self::assertSame( array( 0 ), array_keys( Schedule::common( $items, array( $this->device, $this->device + 1 ) ) ) );
	}
}
