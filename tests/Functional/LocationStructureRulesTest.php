<?php
/**
 * The rules of a location's structure forms, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationStructure;
use WaitCast\Console\Shift;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_Error;
use WP_UnitTestCase;

/**
 * What the Queues and Desks tabs show and save, row by row (#822): this
 * location's rows only, in order, what a refused form typed, where each
 * refusal is filed, and where a new row goes.
 *
 * @covers \WaitCast\Admin\LocationStructure
 */
final class LocationStructureRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $first;
	private int $second;
	private int $service;
	private int $desk;
	private int $annex;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->first    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'First', 'code' => 'FIR', 'position' => 1 ) );
		$this->second   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Second', 'code' => 'SEC', 'position' => 0 ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->first, 'name' => 'Enrolment', 'position' => 0 ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1', 'position' => 0 ) );

		// Another location, its rows far down the order.
		$this->annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue       = (int) Queues::insert( array( 'location_id' => $this->annex, 'name' => 'Annex queue', 'code' => 'ANX', 'position' => 500 ) );
		Services::insert( array( 'location_id' => $this->annex, 'queue_id' => $queue, 'name' => 'Annex service', 'position' => 500 ) );
		Desks::insert( array( 'location_id' => $this->annex, 'label' => 'Annex desk', 'position' => 500 ) );
	}

	/**
	 * Run a form of the location.
	 *
	 * @param string               $action The action.
	 * @param array<string, mixed> $post   The post.
	 * @return array<string, string> The refusals.
	 */
	private function save( string $action, array $post, int $location = 0 ): array {
		$errors = array();
		LocationStructure::process( $action, $location ? $location : $this->location, $post, $errors );
		return $errors;
	}

	/**
	 * A row's column as stored.
	 *
	 * @param array<string, mixed>|null $row The row.
	 */
	private static function column( ?array $row, string $column ): mixed {
		self::assertIsArray( $row );
		return $row[ $column ];
	}

	public function test_the_form_lists_this_location_s_rows_by_position_then_age(): void {
		$third = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Third', 'code' => 'THI', 'position' => 0 ) );
		self::assertSame( array( $this->second, $third, $this->first ), array_column( LocationStructure::queues( $this->location ), 'id' ) );
		$later = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->first, 'name' => 'Later', 'position' => 0 ) );
		self::assertSame( array( $this->service, $later ), array_column( LocationStructure::queues( $this->location )[2]['services'], 'id' ) );

		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 0', 'position' => 0 ) );
		self::assertSame( array( $this->desk, $other ), array_column( LocationStructure::desks( $this->location, array(), time() ), 'id' ), 'Another location\'s desk is never listed.' );
	}

	public function test_a_refused_form_shows_what_was_typed_and_the_rest_as_stored(): void {
		self::assertTrue( Queues::update( $this->second, array( 'own_hours' => true, 'leftover' => Locations::LEFTOVER_DISCARD, 'accept_forwarded_late' => true, 'place' => 'Room 2' ) ) );
		$old   = array(
			'waitcast_action' => 'save_queues',
			'queues'          => array(
				$this->first  => array(
					'name'                  => 'Typed',
					'code'                  => 'ab',
					'place'                 => 'Hall',
					'day_posted'            => '1',
					'leftover'              => Locations::LEFTOVER_CARRY,
					'accept_forwarded_late' => '1',
				),
				$this->second => array( 'name' => 'Second' ),
			),
			'services'        => array(
				$this->service => array(
					'name'             => 'Typed service',
					'booking_calendar' => 'gone:1',
					'wait_target'      => '15',
					'card_color'       => 'custom',
					'card_color_custom' => '#ABCDEF',
				),
			),
		);
		$views = array_column( LocationStructure::queues( $this->location, $old ), null, 'id' );
		$typed = $views[ $this->first ];
		self::assertSame( array( 'Typed', 'AB', 'Hall', false, Locations::LEFTOVER_CARRY, true ), array( $typed['name'], $typed['code'], $typed['place'], $typed['own_hours'], $typed['leftover'], $typed['accept_forwarded_late'] ) );
		$kept = $views[ $this->second ];
		self::assertSame( array( 'SEC', 'Room 2', true, Locations::LEFTOVER_DISCARD, true ), array( $kept['code'], $kept['place'], $kept['own_hours'], $kept['leftover'], $kept['accept_forwarded_late'] ), 'Without its day posted, the queue\'s day reads as stored.' );

		$service = $typed['services'][0];
		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#123456' ) ) );
		unset( $old['services'][ $this->service ]['card_color'] );
		$views = array_column( LocationStructure::queues( $this->location, $old ), null, 'id' );
		self::assertSame( '#123456', $views[ $this->first ]['services'][0]['card_color'], 'A form without the colour shows the stored one.' );
		self::assertSame( array( 'Typed service', 0, false, 'gone:1', '15', '#abcdef' ), array( $service['name'], $service['queue_id'], $service['active'], $service['booking_calendar'], $service['wait_target'], $service['card_color'] ) );

		$desks = LocationStructure::desks(
			$this->location,
			array(
				'waitcast_action' => 'save_desks',
				'desks'           => array( $this->desk => array( 'label' => 'Typed desk', 'queues' => array( $this->first, $this->first ) ) ),
			),
			time()
		);
		self::assertSame( array( 'Typed desk', 0, array( $this->first ) ), array( $desks[0]['label'], $desks[0]['first'], $desks[0]['queues'] ) );
	}

	public function test_a_new_row_goes_after_this_location_s_last(): void {
		self::assertSame( array(), $this->save( 'save_queues', array( 'new_queues' => array( 1 => array( 'name' => 'Added', 'code' => 'ADD' ) ) ) ) );
		$added = Queues::where( array( 'location_id' => $this->location, 'name' => 'Added' ) );
		self::assertSame( 2, (int) self::column( $added[0] ?? null, 'position' ), 'After this location\'s last, whatever another location holds.' );

		self::assertSame( array(), $this->save( 'save_queues', array( 'new_services' => array( 1 => array( 'name' => 'Added service', 'queue_id' => (string) $this->first ) ) ) ) );
		$added = Services::where( array( 'location_id' => $this->location, 'name' => 'Added service' ) );
		self::assertSame( 1, (int) self::column( $added[0] ?? null, 'position' ) );

		self::assertSame( array(), $this->save( 'save_desks', array( 'new_desks' => array( 1 => array( 'label' => 'Added desk' ) ) ) ) );
		$added = Desks::where( array( 'location_id' => $this->location, 'label' => 'Added desk' ) );
		self::assertSame( 1, (int) self::column( $added[0] ?? null, 'position' ) );

		$empty = (int) Locations::insert( array( 'name' => 'Empty' ) );
		self::assertSame( array(), $this->save( 'save_queues', array( 'new_queues' => array( 1 => array( 'name' => 'Only', 'code' => 'ONL' ) ) ), $empty ) );
		self::assertSame( 0, (int) self::column( Queues::where( array( 'location_id' => $empty ) )[0] ?? null, 'position' ), 'The first row of a location is at 0.' );

		self::assertTrue( Queues::update( $this->first, array( 'position' => 65535 ) ) );
		self::assertSame( array(), $this->save( 'save_queues', array( 'new_queues' => array( 1 => array( 'name' => 'Last', 'code' => 'LST' ) ) ) ) );
		$last = Queues::where( array( 'location_id' => $this->location, 'name' => 'Last' ) );
		self::assertSame( 65535, (int) self::column( $last[0] ?? null, 'position' ), 'Never past the column\'s range.' );
	}

	public function test_each_refusal_is_filed_under_its_row(): void {
		$errors = $this->save(
			'save_queues',
			array(
				'queues'       => array(
					$this->first  => array( 'name' => 'First', 'code' => '1AB' ),
					$this->second => array( 'name' => 'Second', 'code' => 'ABCDE' ),
				),
				'services'     => array( $this->service => array( 'name' => 'Enrolment', 'queue_id' => (string) $this->first, 'prefix_general' => 'A1', 'active' => '1' ) ),
				'new_queues'   => array( 7 => array( 'name' => 'New', 'code' => 'ab1' ) ),
				'new_services' => array( 3 => array( 'name' => 'New service', 'queue_id' => (string) $this->first, 'booking_calendar' => 'nope:1' ) ),
			)
		);
		self::assertSame(
			array( 'queue.' . $this->first . '.code', 'queue.' . $this->second . '.code', 'service.' . $this->service . '.prefix_general', 'new_queue.7.code', 'new_service.3.booking_calendar' ),
			array_keys( $errors )
		);
		self::assertSame( 'Use one letter, A to Z.', $errors[ 'service.' . $this->service . '.prefix_general' ] );
		self::assertSame( 'Give the queue a code of 2 to 4 letters.', $errors[ 'queue.' . $this->first . '.code' ], 'The form refuses a code that only ends in letters.' );
		self::assertSame( 'Give the queue a code of 2 to 4 letters.', $errors[ 'queue.' . $this->second . '.code' ], 'The form refuses a code that only starts with letters.' );

		$errors = $this->save( 'save_queues', array( 'new_queues' => array( 4 => array( 'name' => str_repeat( 'n', 101 ), 'code' => 'LNG' ) ) ) );
		self::assertSame( array( 'new_queue.4.name' => 'Give it a name, up to 100 characters.' ), $errors, 'A new row the model refuses is filed under its key.' );

		$errors = $this->save( 'save_queues', array( 'services' => array( $this->service => array( 'name' => 'Enrolment', 'queue_id' => (string) $this->first, 'booking_calendar' => 'nope:1' ) ) ) );
		self::assertSame( array( 'service.' . $this->service . '.booking_calendar' ), array_keys( $errors ) );

		$errors = $this->save( 'save_queues', array( 'queues' => array( $this->first => array( 'name' => 'First', 'code' => '' ) ) ) );
		self::assertSame( array( 'queue.' . $this->first . '.code' ), array_keys( $errors ), 'A queue saved keeps a code.' );
		self::assertSame( array(), $this->save( 'save_queues', array( 'new_queues' => array( 1 => array( 'name' => 'Suggested', 'code' => '' ) ) ) ), 'A new one takes a suggested code.' );
	}

	public function test_a_reason_names_what_to_type(): void {
		$reasons = array();
		foreach ( array( 'name', 'label', 'position', 'prefix_general', 'queue_id', 'service_id', 'booking_calendar', 'card_color', 'other' ) as $column ) {
			$reasons[ $column ] = LocationStructure::reason( new WP_Error( 'waitcast_invalid', 'Model message.', array( 'column' => $column ) ) );
		}
		self::assertSame(
			array(
				'name'             => 'Give it a name, up to 100 characters.',
				'label'            => 'Give it a name, up to 50 characters.',
				'position'         => 'Use a whole number from 0 to 65535.',
				'prefix_general'   => 'Use one letter, A to Z.',
				'queue_id'         => 'Choose one of this location\'s queues.',
				'service_id'       => 'Choose one of this location\'s services.',
				'booking_calendar' => 'Choose one of the listed calendars.',
				'card_color'       => 'Choose a card colour, or the panel colour.',
				'other'            => 'Choose one of the options.',
			),
			$reasons
		);
		self::assertSame( 'Taken by Enrolment.', LocationStructure::reason( new WP_Error( Services::LETTER_TAKEN, 'Taken by Enrolment.', array( 'column' => 'prefix_general' ) ) ) );
	}

	public function test_a_row_the_form_did_not_post_does_not_stop_the_next(): void {
		$other   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->first, 'name' => 'Other', 'position' => 1 ) );
		$desk    = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'position' => 1 ) );
		$errors  = $this->save(
			'save_queues',
			array(
				'queues'   => array( $this->second => array( 'name' => 'Second renamed' ) ),
				'services' => array( $other => array( 'name' => 'Other renamed', 'queue_id' => (string) $this->first, 'active' => '1' ) ),
			)
		);
		self::assertSame( array(), $errors );
		self::assertSame( 'Second renamed', self::column( Queues::find( $this->second ), 'name' ) );
		self::assertSame( 'Other renamed', self::column( Services::find( $other ), 'name' ) );

		self::assertSame( array(), $this->save( 'save_desks', array( 'desks' => array( $desk => array( 'label' => 'Desk 2 renamed', 'first' => '0', 'queues' => array( $this->first, $this->first ) ) ) ) ) );
		self::assertSame( 'Desk 2 renamed', self::column( Desks::find( $desk ), 'label' ) );
		self::assertNull( self::column( Desks::find( $desk ), 'service_id' ), 'First 0 takes no service first.' );
		self::assertSame( array( $this->first ), Desks::queues( $desk ), 'A queue ticked twice is kept once.' );
	}

	public function test_an_unknown_action_does_nothing(): void {
		$errors = array();
		self::assertNull( LocationStructure::process( 'save_everything', $this->location, array( 'new_queues' => array( 1 => array( 'name' => 'Never', 'code' => 'NEV' ) ) ), $errors ) );
		self::assertSame( array(), Queues::where( array( 'name' => 'Never' ) ) );
	}

	public function test_a_desk_opened_from_the_day_s_start_is_held_today(): void {
		$now   = time();
		$start = Shift::dayStart( $now, $this->location );
		$desk  = array( 'is_open' => 1, 'opened_at' => $start, 'location_id' => $this->location );
		self::assertTrue( LocationStructure::heldToday( $desk, $now ) );
		self::assertFalse( LocationStructure::heldToday( array( 'opened_at' => $start - 1 ) + $desk, $now ), 'Opened yesterday.' );
		self::assertFalse( LocationStructure::heldToday( array( 'is_open' => 0 ) + $desk, $now ) );
	}

	public function test_another_location_s_desk_is_neither_deleted_nor_refused_from_here(): void {
		$annex_desk = (int) Desks::insert( array( 'location_id' => $this->annex, 'label' => 'Annex desk 2' ) );
		$operator   = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $operator, $annex_desk, time() ) );
		self::assertSame( array(), $this->save( 'save_desks', array( 'delete_desks' => array( $annex_desk ) ) ) );
		self::assertNotNull( Desks::find( $annex_desk ) );
	}

	public function test_the_letters_limit_counts_this_location_s_services(): void {
		$queue = (int) Queues::where( array( 'location_id' => $this->annex ) )[0]['id'];
		// Per sector, the annex holds more services than there are letters.
		self::assertTrue( Locations::update( $this->annex, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		for ( $i = 0; $i < 26; $i++ ) {
			self::assertIsInt( Services::insert( array( 'location_id' => $this->annex, 'queue_id' => $queue, 'name' => 'Annex ' . $i ) ) );
		}
		self::assertSame( array(), $this->save( 'save_queues', array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SERVICE ) ) );
	}
}
