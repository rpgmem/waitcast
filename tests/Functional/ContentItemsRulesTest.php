<?php
/**
 * Content items at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_Error;
use WP_UnitTestCase;

/**
 * What content items (#880) rely on at their edges: every ticker left
 * with no item named, and a frequency taken at the bottom of its range.
 *
 * @covers \WaitCast\Model\ContentItems
 */
final class ContentItemsRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * Add an item at the test's location.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data ): int|WP_Error {
		return ContentItems::insert( array( 'location_id' => $this->location ) + $data );
	}

	public function test_every_stranded_ticker_is_named(): void {
		$text    = $this->item( array( 'kind' => ContentItems::KIND_TEXT, 'caption_title' => 'Notice' ) );
		$tickers = array();
		foreach ( array( 1, 2 ) as $n ) {
			$tickers[] = $this->item(
				array(
					'kind'         => ContentItems::KIND_TICKER,
					'post_count'   => 3,
					'ticker_under' => ContentItems::UNDER_ITEMS,
					'ticker_items' => (string) $text,
				)
			);
		}
		self::assertIsInt( $text );
		ContentItems::delete( $text );
		self::assertSame( $tickers, array_map( 'intval', array_column( ContentItems::strandedTickers(), 'id' ) ) );
	}

	public function test_a_frequency_is_taken_at_the_bottom_of_its_range(): void {
		self::assertIsInt(
			$this->item(
				array(
					'kind'            => ContentItems::KIND_TEXT,
					'caption_title'   => 'Notice',
					'frequency'       => ContentItems::FREQUENCY_MORE,
					'frequency_every' => ContentItems::FREQUENCY_MORE_RANGE[0],
				)
			)
		);
	}
}
