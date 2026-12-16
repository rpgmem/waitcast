<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Priority levels (#502): the stored list, the calling order between levels,
 * the codes, the numbering per location and the lock.
 *
 * @covers \WaitCast\Queue\PriorityTiers
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\Estimate
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Model\Sequences
 */
final class PriorityTiersTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	private const NOW = 1796637600;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		delete_option( PriorityTiers::OPTION );
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk', 'is_open' => true ) );
	}

	/**
	 * Issue a ticket and return it.
	 *
	 * @param string $type   The type.
	 * @param string $tier   The level asked for, or empty.
	 * @param int    $offset Seconds after NOW.
	 * @return array<string, mixed>
	 */
	private function issued( string $type, string $tier = '', int $offset = 0 ): array {
		$result = TicketService::issue( $this->service, $type, 'Person ' . wp_generate_password( 6, false ), TicketService::SOURCE_ISSUER, '' === $tier ? array() : array( 'tier' => $tier ), self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * Call and finish every waiting ticket, returning the codes in order.
	 *
	 * @return list<string>
	 */
	private function callAll(): array {
		$codes = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$ticket = TicketService::callNext( $this->desk, 1, self::NOW + 1000 + $i );
			if ( null === $ticket ) {
				return $codes;
			}
			self::assertIsArray( $ticket );
			$codes[] = $ticket['code'];
			TicketService::finish( $ticket['id'], $this->desk, self::NOW + 1000 + $i );
		}
		self::fail( 'The queue never emptied.' );
	}

	public function test_an_install_with_no_levels_saved_reads_the_two_defaults(): void {
		$tiers = PriorityTiers::all();
		self::assertSame( array( 't1', 't2' ), PriorityTiers::ids() );
		self::assertSame( array( 'S', 'P' ), array_column( $tiers, 'letter' ) );
		self::assertSame( array( 'elderly-80' ), $tiers[0]['groups'] );
		self::assertNotContains( 'elderly-80', $tiers[1]['groups'] );
		self::assertSame( 't2', PriorityTiers::last()['id'] );
		self::assertSame( 't2', PriorityTiers::resolve( '' )['id'], 'No level named means the last.' );
		self::assertSame( 't2', PriorityTiers::resolve( 't9' )['id'], 'An unknown level means the last.' );
		self::assertSame( 't1', PriorityTiers::resolve( 't1' )['id'] );
	}

	public function test_a_level_wears_80_plus_only_when_it_holds_the_80_group_alone(): void {
		$tiers = PriorityTiers::defaults();
		self::assertSame( '80+', PriorityTiers::mark( $tiers[0] ) );
		self::assertSame( '', PriorityTiers::mark( $tiers[1] ), 'A level of several groups wears the icon.' );
		$tiers[0]['groups'] = array( 'elderly-80', 'pregnant' );
		self::assertSame( '', PriorityTiers::mark( $tiers[0] ), 'Another group beside 80+ makes it the icon.' );
		$tiers[0]['groups'] = array( 'elderly' );
		self::assertSame( '', PriorityTiers::mark( $tiers[0] ), 'Aged 60 or over alone is not 80+.' );
	}

	public function test_sanitize_keeps_letters_and_groups_unique_and_never_empty(): void {
		$clean = PriorityTiers::sanitize(
			array(
				array( 'id' => 't1', 'name' => 'One', 'letter' => 's', 'color' => 'red', 'groups' => array( 'autism', 'elderly-80', 'nonsense' ), 'text' => 'x' ),
				array( 'id' => 't2', 'name' => 'Two', 'letter' => 'S', 'color' => 'mauve', 'groups' => array( 'autism', 'pregnant' ), 'text' => 'y' ),
				array( 'id' => 'bad id', 'name' => 'Three', 'letter' => 'Q' ),
			)
		);
		self::assertCount( 2, $clean, 'A malformed id is dropped.' );
		self::assertSame( 'S', $clean[0]['letter'] );
		self::assertNotSame( 'S', $clean[1]['letter'], 'A clashing letter takes a free one.' );
		self::assertSame( array( 'elderly-80', 'autism' ), $clean[0]['groups'], 'Groups follow the fixed order and unknown ones leave.' );
		self::assertSame( array( 'pregnant' ), $clean[1]['groups'], 'A group belongs to one level only.' );
		self::assertSame( PriorityTiers::DEFAULT_COLOR, $clean[1]['color'] );
		self::assertSame( PriorityTiers::defaults(), PriorityTiers::sanitize( array() ) );
		self::assertSame( PriorityTiers::defaults(), PriorityTiers::sanitize( 'garbage' ) );
	}

	public function test_the_highest_level_waiting_is_called_first_whatever_was_issued_first(): void {
		$this->issued( TicketService::TYPE_PRIORITY, 't2' );
		$this->issued( TicketService::TYPE_GENERAL, '', 1 );
		$this->issued( TicketService::TYPE_PRIORITY, 't1', 2 );
		$this->issued( TicketService::TYPE_PRIORITY, '', 3 );
		self::assertSame( array( 'SA003', 'PA001', 'PA004', 'A002' ), $this->callAll() );
	}

	public function test_the_ratio_counts_every_level_together(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 1 );
		$this->issued( TicketService::TYPE_GENERAL );
		$this->issued( TicketService::TYPE_GENERAL, '', 1 );
		$this->issued( TicketService::TYPE_PRIORITY, 't2', 2 );
		$this->issued( TicketService::TYPE_PRIORITY, 't1', 3 );
		self::assertSame( array( 'A001', 'SA004', 'A002', 'PA003' ), $this->callAll() );
	}

	public function test_a_moved_level_changes_who_is_called_first(): void {
		$this->issued( TicketService::TYPE_PRIORITY, 't1' );
		$this->issued( TicketService::TYPE_PRIORITY, 't2', 1 );
		PriorityTiers::save( array_reverse( PriorityTiers::all() ) );
		self::assertSame( array( 'PA002', 'SA001' ), $this->callAll() );
	}

	public function test_a_priority_ticket_counts_only_the_levels_above_and_its_own_ahead(): void {
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		$day = (string) $this->issued( TicketService::TYPE_PRIORITY, 't2' )['day'];
		$this->issued( TicketService::TYPE_PRIORITY, 't1', 1 );
		$this->issued( TicketService::TYPE_GENERAL, '', 2 );
		self::assertSame( 2, Estimate::ahead( $service, $day, TicketService::TYPE_PRIORITY, null, 't2' ), 'Behind its own level and the one above.' );
		self::assertSame( 1, Estimate::ahead( $service, $day, TicketService::TYPE_PRIORITY, null, 't1' ), 'Ahead of the lower level.' );
		self::assertSame( 2, Estimate::ahead( $service, $day, TicketService::TYPE_PRIORITY ), 'No level means the last.' );
	}

	public function test_single_numbering_shares_one_count_and_separate_keeps_two(): void {
		self::assertSame( 'A001', $this->issued( TicketService::TYPE_GENERAL )['code'] );
		self::assertSame( 'PA002', $this->issued( TicketService::TYPE_PRIORITY, '', 1 )['code'] );

		$this->callAll();
		self::assertTrue( Locations::update( $this->location, array( 'numbering' => Locations::NUMBERING_SEPARATE ) ) );
		self::assertSame( 'A003', $this->issued( TicketService::TYPE_GENERAL, '', 2 )['code'], 'The general count goes on from the shared one.' );
		self::assertSame( 'PA001', $this->issued( TicketService::TYPE_PRIORITY, '', 3 )['code'] );
		self::assertSame( 'SA002', $this->issued( TicketService::TYPE_PRIORITY, 't1', 4 )['code'], 'Every level shares the priority count.' );
		self::assertSame( 'A004', $this->issued( TicketService::TYPE_GENERAL, '', 5 )['code'] );
	}

	public function test_the_kind_of_count_follows_the_location_and_the_type(): void {
		$single   = array( 'numbering' => Locations::NUMBERING_SINGLE );
		$separate = array( 'numbering' => Locations::NUMBERING_SEPARATE );
		self::assertSame( '', Sequences::kind( $single, TicketService::TYPE_PRIORITY ) );
		self::assertSame( '', Sequences::kind( $separate, TicketService::TYPE_GENERAL ) );
		self::assertSame( Sequences::KIND_PRIORITY, Sequences::kind( $separate, TicketService::TYPE_PRIORITY ) );
		self::assertSame( '', Sequences::kind( array(), TicketService::TYPE_PRIORITY ) );
	}

	public function test_a_ticket_stores_its_level_and_a_general_one_none(): void {
		self::assertSame( 't1', Tickets::find( $this->issued( TicketService::TYPE_PRIORITY, 't1' )['id'] )['tier'] ?? null );
		self::assertSame( '', Tickets::find( $this->issued( TicketService::TYPE_GENERAL, 't1', 1 )['id'] )['tier'] ?? null );
	}

	public function test_the_lock_counts_open_desks_and_pending_tickets(): void {
		self::assertSame( array( 'desks' => 1, 'tickets' => 0 ), PriorityTiers::lock( $this->location ) );
		self::assertTrue( PriorityTiers::locked( PriorityTiers::lock( $this->location ) ) );
		Desks::update( $this->desk, array( 'is_open' => false ) );
		self::assertFalse( PriorityTiers::locked( PriorityTiers::lock( $this->location ) ) );

		$this->issued( TicketService::TYPE_GENERAL );
		self::assertSame( array( 'desks' => 0, 'tickets' => 1 ), PriorityTiers::lock( $this->location ) );
		self::assertSame( array( 'desks' => 0, 'tickets' => 0 ), PriorityTiers::lock( (int) Locations::insert( array( 'name' => 'Annex' ) ) ), 'Another location is not locked by this one.' );
		self::assertSame( 1, PriorityTiers::lock()['tickets'], 'With no location, the whole site.' );
		self::assertStringContainsString( '0 desks open and 1 tickets pending', PriorityTiers::lockReason( PriorityTiers::lock() ) );
	}

	public function test_compose_edits_moves_adds_and_removes_while_unlocked(): void {
		$stored = PriorityTiers::all();
		$edited = PriorityTiers::compose(
			$stored,
			array(
				'tiers' => array(
					't1' => array( 'name' => 'Very old', 'letter' => 'v', 'color' => 'blue', 'groups' => array( 'elderly-80', 'autism' ), 'text' => 'First.' ),
					't2' => array( 'name' => 'Others', 'letter' => 'P', 'color' => 'gold', 'groups' => array( 'autism', 'pregnant' ), 'text' => 'Then.' ),
				),
				'op'    => 'save',
			),
			false
		);
		self::assertSame( array( 'V', 'P' ), array_column( $edited['tiers'], 'letter' ) );
		self::assertSame( array( 'pregnant' ), $edited['tiers'][1]['groups'] );
		self::assertTrue( $edited['kept'], 'A group taken by the level above is reported.' );
		self::assertFalse( $edited['refused'] );
		self::assertSame( '', $edited['done'] );

		$moved = PriorityTiers::compose( $stored, array( 'op' => 'tier-down:t1' ), false );
		self::assertSame( array( 't2', 't1' ), array_column( $moved['tiers'], 'id' ) );
		self::assertSame( array( 'tier-moved', 't1' ), array( $moved['done'], $moved['tier'] ) );

		$added = PriorityTiers::compose( $stored, array( 'op' => 'tier-add' ), false );
		self::assertCount( 3, $added['tiers'] );
		self::assertSame( 'tier-added', $added['done'] );
		self::assertSame( $added['tiers'][2]['id'], $added['tier'] );
		self::assertNotContains( $added['tiers'][2]['letter'], array( 'S', 'P' ) );

		$removed = PriorityTiers::compose( $stored, array( 'op' => 'tier-remove:t1' ), false );
		self::assertSame( array( 't2' ), array_column( $removed['tiers'], 'id' ) );
		$last = PriorityTiers::compose( $removed['tiers'], array( 'op' => 'tier-remove:t2' ), false );
		self::assertCount( 1, $last['tiers'], 'The last level stays.' );
	}

	public function test_compose_refuses_letter_order_and_removal_while_locked_but_keeps_the_rest(): void {
		$stored = PriorityTiers::all();
		foreach ( array(
			'letter' => array( 'tiers' => array( 't1' => array( 'name' => 'Renamed', 'letter' => 'Z', 'groups' => array( 'elderly-80' ) ) ) ),
			'order'  => array( 'tier_order' => array( 't2', 't1' ) ),
			'move'   => array( 'op' => 'tier-up:t2' ),
			'remove' => array( 'op' => 'tier-remove:t1' ),
		) as $what => $post ) {
			$composed = PriorityTiers::compose( $stored, $post, true );
			self::assertTrue( $composed['refused'], $what );
			self::assertSame( array( 't1', 't2' ), array_column( $composed['tiers'], 'id' ), $what );
			self::assertSame( array( 'S', 'P' ), array_column( $composed['tiers'], 'letter' ), $what );
		}
		$renamed = PriorityTiers::compose( $stored, array( 'tiers' => array( 't1' => array( 'name' => 'Renamed', 'letter' => 'S', 'color' => 'teal', 'groups' => array( 'elderly-80' ), 'text' => 'New.' ) ) ), true );
		self::assertFalse( $renamed['refused'] );
		self::assertSame( array( 'Renamed', 'teal', 'New.' ), array( $renamed['tiers'][0]['name'], $renamed['tiers'][0]['color'], $renamed['tiers'][0]['text'] ) );
		self::assertSame( 'tier-added', PriorityTiers::compose( $stored, array( 'op' => 'tier-add' ), true )['done'], 'Adding at the end moves no ticket.' );
	}

	public function test_rank_puts_an_unknown_or_missing_level_last(): void {
		self::assertSame( 0, PriorityTiers::rank( array( 't1', 't2' ), 't1' ) );
		self::assertSame( 1, PriorityTiers::rank( array( 't1', 't2' ), 't2' ) );
		self::assertSame( 1, PriorityTiers::rank( array( 't1', 't2' ), '' ) );
		self::assertSame( 1, PriorityTiers::rank( array( 't1', 't2' ), 't7' ) );
	}

	public function test_each_kind_of_count_moves_on_its_own(): void {
		Sequences::atLeast( $this->location, '2026-12-10', 5, Sequences::KIND_PRIORITY );
		self::assertSame( 6, Sequences::next( $this->location, '2026-12-10', Sequences::KIND_PRIORITY ) );
		self::assertSame( 1, Sequences::next( $this->location, '2026-12-10' ), 'The general count is untouched.' );
		Sequences::atLeast( $this->location, '2026-12-10', 3 );
		self::assertSame( 4, Sequences::next( $this->location, '2026-12-10' ) );
		self::assertSame( 7, Sequences::next( $this->location, '2026-12-10', Sequences::KIND_PRIORITY ) );
	}

}
