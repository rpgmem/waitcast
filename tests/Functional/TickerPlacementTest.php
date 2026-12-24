<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\OverviewPage;
use WaitCast\Content\Kinds;
use WaitCast\Content\LocationCopy;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Where a headlines ticker runs and how it alternates with the others
 * (#675): what a ticker may be kept to, what the panel's manifest carries,
 * and what deleting or copying the items it is kept to leaves.
 *
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Content\Kinds
 * @covers \WaitCast\Content\LocationCopy
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Admin\OverviewPage
 */
final class TickerPlacementTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;
	private int $other;
	private int $panel;
	private int $text;
	private int $second;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_set_current_user( 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Library' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel     = (int) $claim['device']['id'];
		$this->text      = $this->item( array( 'caption_title' => 'Notice' ) );
		$this->second    = $this->item(
			array(
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'Second notice',
			)
		);
		self::factory()->post->create( array( 'post_title' => 'News' ) );
	}

	/**
	 * Add a text item, by default at the test's location.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data = array() ): int {
		$id = ContentItems::insert(
			array_merge(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_TEXT,
				),
				$data
			)
		);
		self::assertIsInt( $id );
		return $id;
	}

	/**
	 * Add a ticker of the site's posts.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int|WP_Error
	 */
	private function ticker( array $data = array() ): int|WP_Error {
		return ContentItems::insert(
			array_merge(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_TICKER,
					'post_count'  => 3,
				),
				$data
			)
		);
	}

	/**
	 * The column a refusal names, or `ok`.
	 *
	 * @param int|WP_Error $result An insert's answer.
	 */
	private static function column( int|WP_Error $result ): string {
		return $result instanceof WP_Error ? (string) ( $result->get_error_data()['column'] ?? $result->get_error_code() ) : 'ok';
	}

	/**
	 * Today's tickers on the panel's manifest.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function tickers(): array {
		return Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['tickers'];
	}

	public function test_a_ticker_runs_under_the_kinds_the_registry_allows(): void {
		self::assertSame(
			array( 'image', 'video', 'pdf', 'page', 'post', 'link', 'figures', 'countdown', 'text', 'agenda', 'stream' ),
			Kinds::underHeadlines(),
			'Every kind of the screen list, posts and link cards too (#730); music and tickers are not on the screen.'
		);
	}

	public function test_a_ticker_is_kept_to_kinds_within_the_rules(): void {
		$kinds = static fn( string $list ): array => array(
			'ticker_under' => ContentItems::UNDER_KINDS,
			'ticker_kinds' => $list,
		);
		self::assertSame( 'ok', self::column( $this->ticker() ), 'Under every item by default.' );
		self::assertSame( 'ok', self::column( $this->ticker( $kinds( 'image,video' ) ) ) );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( $kinds( '' ) ) ), 'Kept to kinds names one at least.' );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( $kinds( 'image,image' ) ) ), 'Each kind once.' );
		self::assertSame( 'ok', self::column( $this->ticker( $kinds( 'post,link' ) ) ), 'Under a post\'s card and a link card too (#730).' );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( $kinds( 'ticker' ) ) ), 'A ticker is not on the screen.' );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( $kinds( 'music' ) ) ) );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( array( 'ticker_kinds' => 'image' ) ) ), 'Under every item names no kind.' );
		self::assertSame( 'ticker_items', self::column( $this->ticker( array( 'ticker_items' => (string) $this->text ) ) ), 'Nor an item.' );
	}

	public function test_a_ticker_is_kept_to_items_of_its_own_screen_list(): void {
		$items = static fn( string $list ): array => array(
			'ticker_under' => ContentItems::UNDER_ITEMS,
			'ticker_items' => $list,
		);
		$elsewhere = $this->item(
			array(
				'location_id'   => $this->other,
				'caption_title' => 'Elsewhere',
			)
		);
		$posts     = $this->item(
			array(
				'kind'       => ContentItems::KIND_POST,
				'post_count' => 2,
			)
		);
		self::assertSame( 'ok', self::column( $this->ticker( $items( $this->text . ',' . $this->second ) ) ) );
		self::assertSame( 'ticker_items', self::column( $this->ticker( $items( $this->text . ',' . $this->text ) ) ), 'Each item once.' );
		self::assertSame( 'ticker_items', self::column( $this->ticker( $items( (string) $elsewhere ) ) ), 'An item of another location.' );
		self::assertSame( 'ok', self::column( $this->ticker( $items( (string) $posts ) ) ), 'A posts item too (#730).' );
		self::assertSame( 'ticker_items', self::column( $this->ticker( $items( '999999' ) ) ), 'An item that does not exist.' );
		self::assertSame( 'ticker_kinds', self::column( $this->ticker( $items( (string) $this->text ) + array( 'ticker_kinds' => 'image' ) ) ), 'Kept to items names no kind.' );
	}

	public function test_alternating_takes_passes_visible_and_out_or_neither(): void {
		$cycle = static fn( int $on, int $off ): array => array(
			'ticker_on'  => $on,
			'ticker_off' => $off,
		);
		self::assertSame( 'ok', self::column( $this->ticker( $cycle( 2, 1 ) ) ) );
		self::assertSame( 'ok', self::column( $this->ticker( $cycle( ContentItems::TICKER_PASSES[1], ContentItems::TICKER_PASSES[1] ) ) ) );
		self::assertSame( 'ticker_off', self::column( $this->ticker( $cycle( 2, 0 ) ) ), 'Visible for some passes needs passes out.' );
		self::assertSame( 'ticker_on', self::column( $this->ticker( $cycle( 0, 1 ) ) ), 'And passes out need passes visible.' );
		self::assertSame( 'ticker_on', self::column( $this->ticker( $cycle( ContentItems::TICKER_PASSES[1] + 1, 1 ) ) ) );
		self::assertSame( 'ticker_order', self::column( $this->ticker( array( 'ticker_order' => 'random' ) ) ) );
	}

	public function test_the_manifest_says_where_a_ticker_runs_and_how_it_alternates(): void {
		$every = $this->ticker();
		$kinds = $this->ticker(
			array(
				'ticker_under' => ContentItems::UNDER_KINDS,
				'ticker_kinds' => 'text,image',
				'ticker_on'    => 3,
				'ticker_off'   => 2,
			)
		);
		$items = $this->ticker(
			array(
				'ticker_under' => ContentItems::UNDER_ITEMS,
				'ticker_items' => $this->second . ',' . $this->text,
			)
		);
		self::assertIsInt( $every );
		self::assertIsInt( $kinds );
		self::assertIsInt( $items );
		$shown = array_column( $this->tickers(), null, 'id' );
		self::assertNull( $shown[ $every ]['under'], 'Under every item, as before.' );
		self::assertNull( $shown[ $every ]['cycle'], 'Never out, as before.' );
		self::assertSame(
			array(
				'kinds' => array( 'text', 'image' ),
				'items' => array(),
			),
			$shown[ $kinds ]['under']
		);
		self::assertSame(
			array(
				'on'  => 3,
				'off' => 2,
			),
			$shown[ $kinds ]['cycle']
		);
		self::assertSame(
			array(
				'kinds' => array(),
				'items' => array( $this->second, $this->text ),
			),
			$shown[ $items ]['under']
		);
	}

	public function test_a_link_card_names_the_kind_it_is_listed_as(): void {
		// A link card plays as a post card; a ticker kept to link cards finds it by this (#730).
		$link    = $this->item(
			array(
				'kind'          => ContentItems::KIND_LINK,
				'url'           => 'https://example.org/survey',
				'caption_title' => 'Survey',
			)
		);
		$entries = array_column( Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['items'], null, 'id' );
		self::assertSame( ContentItems::KIND_POST, $entries[ $link ]['kind'] );
		self::assertSame( ContentItems::KIND_LINK, $entries[ $link ]['listed'] ?? null );
		self::assertArrayNotHasKey( 'listed', $entries[ $this->text ], 'Only what plays as another kind says so.' );
	}

	public function test_deleting_an_item_takes_it_out_of_the_tickers_kept_to_it(): void {
		$ticker = $this->ticker(
			array(
				'ticker_under' => ContentItems::UNDER_ITEMS,
				'ticker_items' => $this->text . ',' . $this->second,
			)
		);
		self::assertIsInt( $ticker );
		$other = $this->ticker();
		self::assertIsInt( $other );
		self::assertSame( array(), ContentItems::strandedTickers() );

		ContentItems::delete( $this->text );
		self::assertSame( array( $this->second ), ContentItems::tickerItems( (array) ContentItems::find( $ticker ) ) );
		self::assertSame( array(), ContentItems::strandedTickers() );

		ContentItems::delete( $this->second );
		$left = (array) ContentItems::find( $ticker );
		self::assertSame( ContentItems::UNDER_ITEMS, $left['ticker_under'], 'The setting stays, for the manager to see.' );
		self::assertSame( array(), ContentItems::tickerItems( $left ) );
		self::assertSame( array( $ticker ), array_map( 'intval', array_column( ContentItems::strandedTickers(), 'id' ) ) );
		self::assertTrue( true === ContentItems::update( $ticker, array( 'post_count' => 4 ) ), 'A ticker with none left still saves.' );
		$shown = array_column( $this->tickers(), null, 'id' );
		self::assertSame(
			array(
				'kinds' => array(),
				'items' => array(),
			),
			$shown[ $ticker ]['under'],
			'The panel gets an empty list, which keeps it off the screen.'
		);
	}

	public function test_needs_a_look_names_a_ticker_left_with_no_items_to_whoever_manages_content(): void {
		$ticker = $this->ticker(
			array(
				'ticker_under' => ContentItems::UNDER_ITEMS,
				'ticker_items' => (string) $this->text,
			)
		);
		self::assertIsInt( $ticker );
		ContentItems::delete( $this->text );
		$stranded = static fn(): array => array_values( array_filter( OverviewPage::attention( array() ), static fn( array $line ): bool => str_contains( $line['text'], 'headlines ticker' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array(), $stranded() );
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new \WP_User( $manager ) )->add_role( Roles::MANAGER );
		wp_set_current_user( $manager );
		$lines = $stranded();
		self::assertCount( 1, $lines );
		self::assertStringStartsWith( 'Reception: ', $lines[0]['text'] );
	}

	public function test_a_copy_points_a_ticker_at_the_copies_of_its_items(): void {
		$ticker = $this->ticker(
			array(
				'ticker_under' => ContentItems::UNDER_ITEMS,
				'ticker_items' => $this->second . ',' . $this->text,
				'ticker_on'    => 2,
				'ticker_off'   => 1,
			)
		);
		self::assertIsInt( $ticker );
		$copied = LocationCopy::copy( $this->location, array( $this->other ), LocationCopy::MODE_ADD, false );
		self::assertSame( array( $this->other => 3 ), $copied );

		$copies = array();
		$copy   = null;
		foreach ( ContentItems::forLocation( $this->other ) as $row ) {
			if ( ContentItems::KIND_TICKER === $row['kind'] ) {
				$copy = $row;
				continue;
			}
			$copies[ $row['caption_title'] ] = $row['id'];
		}
		self::assertIsArray( $copy );
		self::assertSame( array( $copies['Second notice'], $copies['Notice'] ), ContentItems::tickerItems( $copy ), 'The copies, in the order the ticker named them.' );
		self::assertSame( 2, $copy['ticker_on'] );
		self::assertSame( array( $this->second, $this->text ), ContentItems::tickerItems( (array) ContentItems::find( $ticker ) ), 'The source keeps its own.' );
	}

	public function test_the_content_route_takes_lists_of_kinds_and_items(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_body_params(
			array(
				'location_id'  => $this->location,
				'kind'         => 'ticker',
				'post_count'   => 3,
				'ticker_order' => ContentItems::TICKER_GROUPED,
				'ticker_under' => ContentItems::UNDER_ITEMS,
				'ticker_items' => array( $this->text, $this->second ),
				'ticker_on'    => 1,
				'ticker_off'   => 4,
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( $this->text . ',' . $this->second, $data['ticker_items'] );
		self::assertSame( ContentItems::TICKER_GROUPED, $data['ticker_order'] );

		$request = new WP_REST_Request( 'PUT', '/' . DevicesController::NAMESPACE . '/content/' . $data['id'] );
		$request->set_body_params(
			array(
				'ticker_under' => ContentItems::UNDER_KINDS,
				'ticker_items' => array(),
				'ticker_kinds' => array( 'video', 'stream' ),
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		self::assertSame( 'video,stream', $answer->get_data()['ticker_kinds'] );
	}
}
