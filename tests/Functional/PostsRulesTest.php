<?php
/**
 * The posts at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Posts;
use WP_UnitTestCase;

/**
 * What a posts item reads (#910) at its edges: its one post rather than the
 * latest, and a window of days measured in GMT, whatever the site's zone.
 *
 * @covers \WaitCast\Content\Posts
 */
final class PostsRulesTest extends WP_UnitTestCase {

	/**
	 * An item reading posts.
	 *
	 * @param array<string, mixed> $data What differs.
	 * @return array<string, mixed>
	 */
	private function item( array $data ): array {
		return $data + array(
			'post_id'         => null,
			'post_count'      => 1,
			'post_offset'     => 0,
			'post_days'       => 0,
			'post_categories' => '',
		);
	}

	public function test_an_item_reads_its_one_post_not_the_latest(): void {
		$old = self::factory()->post->create( array( 'post_date' => '2026-01-01 10:00:00' ) );
		self::factory()->post->create( array( 'post_date' => '2026-06-01 10:00:00' ) );
		self::assertSame( array( $old ), wp_list_pluck( Posts::posts( $this->item( array( 'post_id' => $old ) ) ), 'ID' ) );
	}

	public function test_the_window_is_measured_in_gmt(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$gmt = time() - DAY_IN_SECONDS - HOUR_IN_SECONDS;
		self::factory()->post->create(
			array(
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $gmt ),
				'post_date'     => gmdate( 'Y-m-d H:i:s', $gmt + 9 * HOUR_IN_SECONDS ),
			)
		);
		self::assertSame( array(), Posts::posts( $this->item( array( 'post_days' => 1 ) ) ), 'An hour past the window in GMT, though inside it by the site\'s clock.' );
	}
}
