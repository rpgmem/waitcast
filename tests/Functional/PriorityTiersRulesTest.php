<?php
/**
 * The priority levels at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Queue\PriorityTiers;
use WP_UnitTestCase;

/**
 * What the priority levels (#943) answer at their edges: the default
 * groups; at most MAX levels, and nothing but levels read; an id and a
 * letter matched whole; a free letter from the end of the alphabet; a name
 * cut by characters; the lock of one location; and every branch of a post's
 * composition, from the letters and the order to each operation and what
 * the sanitising kept.
 *
 * @covers \WaitCast\Queue\PriorityTiers
 */
final class PriorityTiersRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( PriorityTiers::OPTION );
	}

	/**
	 * A level.
	 *
	 * @param string       $id     Its id.
	 * @param string       $letter Its letter.
	 * @param list<string> $groups Its groups.
	 * @return array<string, mixed>
	 */
	private static function tier( string $id, string $letter, array $groups = array() ): array {
		return array(
			'id'     => $id,
			'name'   => 'Level ' . $id,
			'letter' => $letter,
			'color'  => PriorityTiers::DEFAULT_COLOR,
			'groups' => $groups,
			'text'   => '',
		);
	}

	/**
	 * Compose a post over the defaults.
	 *
	 * @param array<string, mixed> $post   The post.
	 * @param bool                 $locked Whether the lock holds.
	 * @return array{tiers: list<array<string, mixed>>, done: string, tier: string, kept: bool, refused: bool}
	 */
	private static function compose( array $post, bool $locked = false ): array {
		return PriorityTiers::compose( PriorityTiers::defaults(), $post, $locked );
	}

	public function test_the_general_level_holds_people_aged_60_or_over_and_a_level_is_found_by_id(): void {
		self::assertContains( 'elderly', PriorityTiers::defaults()[1]['groups'] );
		self::assertSame( 't2', PriorityTiers::find( 't2' )['id'] ?? null );
	}

	public function test_only_levels_are_read_and_at_most_max_of_them(): void {
		$raw = array( 'fake-not-a-level' );
		for ( $i = 1; $i <= PriorityTiers::MAX + 1; $i++ ) {
			$raw[] = self::tier( 't' . $i, chr( 64 + $i ) );
		}
		self::assertCount( PriorityTiers::MAX, PriorityTiers::sanitize( $raw ) );
	}

	public function test_an_id_and_a_letter_are_matched_whole_and_a_bad_id_does_not_end_the_list(): void {
		$clean = PriorityTiers::sanitize(
			array(
				self::tier( 'xt1', 'A' ),
				self::tier( 't1x', 'A' ),
				self::tier( 't1', 'AB' ),
				self::tier( 't2', '1C' ),
			)
		);
		self::assertSame( array( 't1', 't2' ), array_column( $clean, 'id' ) );
		self::assertSame( array( 'Z', 'Y' ), array_column( $clean, 'letter' ) );
	}

	public function test_a_name_is_cut_by_characters(): void {
		$name  = str_repeat( 'é', PriorityTiers::NAME_MAX + 5 );
		$clean = PriorityTiers::sanitize( array( array( 'name' => $name ) + self::tier( 't1', 'A' ) ) );
		self::assertSame( str_repeat( 'é', PriorityTiers::NAME_MAX ), $clean[0]['name'] );
	}

	public function test_the_lock_of_one_location_counts_only_its_open_desks(): void {
		$here  = (int) Locations::insert( array( 'name' => 'Here' ) );
		$there = (int) Locations::insert( array( 'name' => 'There' ) );
		foreach ( array( $here, $there, $there ) as $location ) {
			Desks::insert(
				array(
					'location_id' => $location,
					'label'       => 'Desk',
					'is_open'     => true,
					'opened_by'   => 1,
				)
			);
		}
		self::assertSame( 1, PriorityTiers::lock( $here )['desks'] );
		self::assertSame( 3, PriorityTiers::lock()['desks'] );
	}

	public function test_a_post_that_changes_nothing_keeps_and_refuses_nothing(): void {
		$done = self::compose( array(), true );
		self::assertFalse( $done['kept'] );
		self::assertFalse( $done['refused'] );
		self::assertSame( '', $done['done'] );

		$same = self::compose( array( 'tier_order' => array( 't1', 't2' ) ), true );
		self::assertFalse( $same['refused'] );
	}

	public function test_posted_groups_ignore_what_is_not_a_group_name(): void {
		$done = self::compose(
			array(
				'tiers' => array(
					't2' => array( 'groups' => array( 'elderly', 5, 'disability' ) ),
				),
			)
		);
		self::assertSame( array( 'elderly', 'disability' ), $done['tiers'][1]['groups'] );
		self::assertFalse( $done['kept'] );
	}

	public function test_a_letter_is_trimmed_and_one_that_is_not_a_letter_is_kept_out(): void {
		$trimmed = self::compose( array( 'tiers' => array( 't2' => array( 'letter' => ' q ' ) ) ) );
		self::assertSame( 'Q', $trimmed['tiers'][1]['letter'] );
		self::assertFalse( $trimmed['kept'] );

		foreach ( array( 'QQ', '1Q' ) as $letter ) {
			$kept = self::compose( array( 'tiers' => array( 't2' => array( 'letter' => $letter ) ) ) );
			self::assertSame( 'P', $kept['tiers'][1]['letter'], $letter );
			self::assertTrue( $kept['kept'], $letter );
		}
	}

	public function test_what_sanitising_changes_is_reported_as_kept(): void {
		$clash = self::compose( array( 'tiers' => array( 't2' => array( 'letter' => 'S' ) ) ) );
		self::assertSame( 'Z', $clash['tiers'][1]['letter'] );
		self::assertTrue( $clash['kept'] );

		$taken = self::compose( array( 'tiers' => array( 't2' => array( 'groups' => array( 'elderly-80', 'elderly' ) ) ) ) );
		self::assertSame( array( 'elderly' ), $taken['tiers'][1]['groups'] );
		self::assertTrue( $taken['kept'] );
	}

	public function test_an_order_ignores_an_unknown_id(): void {
		$done = self::compose( array( 'tier_order' => array( 't2', 'fake-tier', 't1' ) ) );
		self::assertSame( array( 't2', 't1' ), array_column( $done['tiers'], 'id' ) );
	}

	public function test_each_operation_moves_only_what_it_names(): void {
		$cases = array(
			'tier-up:t2'      => array( 'tier-moved', array( 't2', 't1' ) ),
			'tier-up:t1'      => array( '', array( 't1', 't2' ) ),
			'tier-down:t1'    => array( 'tier-moved', array( 't2', 't1' ) ),
			'tier-down:t2'    => array( '', array( 't1', 't2' ) ),
			'tier-remove:t2'  => array( 'tier-removed', array( 't1' ) ),
			'tier-up:t2:fake' => array( '', array( 't1', 't2' ) ),
			'tier-add'        => array( 'tier-added', array( 't1', 't2', 't3' ) ),
		);
		foreach ( $cases as $op => $expected ) {
			$done = self::compose( array( 'op' => $op ) );
			self::assertSame( $expected[0], $done['done'], $op );
			self::assertSame( $expected[1], array_column( $done['tiers'], 'id' ), $op );
		}

		self::assertFalse( self::compose( array( 'op' => 'tier-up:fake-tier' ), true )['refused'] );
	}

	public function test_a_level_moved_down_swaps_with_the_next_one_only(): void {
		$three = PriorityTiers::sanitize( array( self::tier( 't1', 'A' ), self::tier( 't2', 'B' ), self::tier( 't3', 'C' ) ) );
		$done  = PriorityTiers::compose( $three, array( 'op' => 'tier-down:t1' ), false );
		self::assertSame( array( 't2', 't1', 't3' ), array_column( $done['tiers'], 'id' ) );
	}

	public function test_the_first_level_added_to_none_is_t1(): void {
		$done = PriorityTiers::compose( array(), array( 'op' => 'tier-add' ), false );
		self::assertSame( 't1', $done['tier'] );
		self::assertSame( array( 't1' ), array_column( $done['tiers'], 'id' ) );
	}

	public function test_no_level_is_added_past_max(): void {
		$full = array();
		for ( $i = 1; $i <= PriorityTiers::MAX; $i++ ) {
			$full[] = self::tier( 't' . $i, chr( 64 + $i ) );
		}
		$done = PriorityTiers::compose( PriorityTiers::sanitize( $full ), array( 'op' => 'tier-add' ), false );
		self::assertSame( '', $done['done'] );
		self::assertCount( PriorityTiers::MAX, $done['tiers'] );
	}

	public function test_an_unknown_level_ranks_last_and_first_when_there_is_one(): void {
		self::assertSame( 0, PriorityTiers::rank( array(), 'fake-tier' ) );
		self::assertSame( 0, PriorityTiers::rank( array( 't1' ), 'fake-tier' ) );
		self::assertSame( 1, PriorityTiers::rank( array( 't1', 't2' ), 'fake-tier' ) );
	}
}
