<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationStructure;
use WaitCast\Admin\LocationsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Issuer;
use WaitCast\Model\Devices;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\Services;
use WP_UnitTestCase;

/**
 * The issuer's sector step (#585): a location coded per sector groups its
 * services by queue once more than one queue offers one; a closed queue
 * stays, with when it opens again; and each queue says where it is.
 *
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\QueueTerm
 * @covers \WaitCast\Admin\LocationStructure
 */
final class IssuerSectorsTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 in the site's timezone.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $hr;
	private int $possession;
	private int $library;
	private int $empty;
	/**
	 * The paired issuer.
	 *
	 * @var array<string, mixed>
	 */
	private array $device;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		update_option( 'time_format', 'H:i' );
		$this->location   = (int) Locations::insert(
			array(
				'name'      => 'Head office',
				'code_mode' => Locations::CODE_SECTOR,
			)
		);
		$this->hr         = (int) Queues::insert( $this->queue( 'Human resources', '2nd floor, room 204', 1 ) );
		$this->possession = (int) Queues::insert( $this->queue( 'Possession', '', 2 ) );
		$this->library    = (int) Queues::insert( $this->queue( 'Library', 'Annex', 3 ) );
		$this->empty      = (int) Queues::insert( $this->queue( 'Archive', '', 4 ) );
		foreach ( array( array( $this->hr, 'Holidays' ), array( $this->hr, 'Leave' ), array( $this->possession, 'Possession' ), array( $this->library, 'Loans' ) ) as $service ) {
			Services::insert(
				array(
					'location_id' => $this->location,
					'queue_id'    => $service[0],
					'name'        => $service[1],
				)
			);
		}
		// A service switched off does not make its queue a sector.
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->empty,
				'name'        => 'Old files',
				'active'      => false,
			)
		);
		// The location opens 08:00 to 17:00 on weekdays; the library only from 14:00.
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( 0, $day, '08:00', '16:30', '17:00' );
			$this->hours( $this->library, $day, '14:00', '16:30', '17:00' );
		}
		self::assertTrue( Queues::update( $this->library, array( 'own_hours' => true ) ) );
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Entrance', 1, self::NOW );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', self::NOW );
		self::assertIsArray( $claim );
		$this->device = $claim['device'];
	}

	/**
	 * A queue's columns.
	 *
	 * @param string $name     Name.
	 * @param string $place    Where it is.
	 * @param int    $position Position.
	 * @return array<string, mixed>
	 */
	private function queue( string $name, string $place, int $position ): array {
		return array(
			'location_id' => $this->location,
			'name'        => $name,
			'place'       => $place,
			'position'    => $position,
		);
	}

	/**
	 * Store a weekday's hours.
	 *
	 * @param int    $queue   A queue, 0 for the location's own.
	 * @param int    $weekday The weekday.
	 * @param string $opens   Opens.
	 * @param string $last    Last issue.
	 * @param string $closes  Closes.
	 */
	private function hours( int $queue, int $weekday, string $opens, string $last, string $closes ): void {
		self::assertIsInt(
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'queue_id'    => $queue,
					'weekday'     => $weekday,
					'opens'       => $opens,
					'last_issue'  => $last,
					'closes'      => $closes,
				)
			)
		);
	}

	public function test_the_issuer_lists_the_sectors_in_order_with_a_closed_one_greyed(): void {
		$state = Issuer::state( $this->device, self::NOW );
		self::assertSame(
			array(
				array(
					'id'       => $this->hr,
					'name'     => 'Human resources',
					'place'    => '2nd floor, room 204',
					'services' => 2,
					'open'     => true,
					'opens'    => '',
				),
				array(
					'id'       => $this->possession,
					'name'     => 'Possession',
					'place'    => '',
					'services' => 1,
					'open'     => true,
					'opens'    => '',
				),
				array(
					'id'       => $this->library,
					'name'     => 'Library',
					'place'    => 'Annex',
					'services' => 1,
					'open'     => false,
					'opens'    => OpeningHours::inWords( (int) OpeningHours::nextOpening( $this->location, self::NOW, $this->library ), self::NOW ),
				),
			),
			$state['sectors']
		);
		self::assertSame( 'at 14:00', $state['sectors'][2]['opens'] );
		self::assertSame( array( $this->hr, $this->hr, $this->possession ), array_column( $state['services'], 'queue' ), 'Each service names its queue; the closed one\'s are left out.' );
		self::assertSame( array( 'ask' => 'Which queue will serve you?' ), $state['terms'] );
		self::assertTrue( Locations::update( $this->location, array( 'queue_term' => QueueTerm::SECTOR ) ) );
		self::assertSame( array( 'ask' => 'Which sector will serve you?' ), Issuer::state( $this->device, self::NOW )['terms'] );
	}

	public function test_no_sector_step_per_service_with_one_queue_or_while_closed(): void {
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SERVICE ) ) );
		self::assertNull( Issuer::state( $this->device, self::NOW )['sectors'], 'Coded per service, the services stay in one step.' );
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		foreach ( Services::where( array( 'location_id' => $this->location ) ) as $service ) {
			if ( (int) $service['queue_id'] !== $this->hr ) {
				self::assertTrue( Services::update( (int) $service['id'], array( 'active' => false ) ) );
			}
		}
		self::assertNull( Issuer::state( $this->device, self::NOW )['sectors'], 'One queue offering services needs no sector step.' );
		self::assertTrue( Services::update( (int) Services::where( array( 'queue_id' => $this->possession ) )[0]['id'], array( 'active' => true ) ) );
		self::assertCount( 2, (array) Issuer::state( $this->device, self::NOW )['sectors'] );
		$night = Issuer::state( $this->device, strtotime( '2026-12-07 21:00:00' ) );
		self::assertFalse( $night['issuing'] );
		self::assertNull( $night['sectors'], 'A closed issuer shows its closed screen, not the sectors.' );
	}

	public function test_the_tab_saves_where_a_queue_is_even_under_the_numbering_lock(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		// An open desk locks the codes; where a queue is stays free.
		\WaitCast\Model\Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
				'is_open'     => true,
			)
		);
		LocationsPage::process(
			array(
				'waitcast_action' => 'save_queues',
				'location'        => (string) $this->location,
				'queues'          => array(
					$this->hr         => array(
						'name'  => 'Human resources',
						'code'  => 'ZZ',
						'place' => '  3rd floor  ',
					),
					$this->possession => array( 'name' => 'Possession' ),
				),
				'new_queues'      => array(
					1 => array(
						'name'  => 'Protocol',
						'place' => 'Ground floor, counter 1',
					),
				),
			)
		);
		self::assertSame( '3rd floor', Queues::find( $this->hr )['place'] ?? null );
		self::assertNotSame( 'ZZ', Queues::find( $this->hr )['code'] ?? null, 'The lock still holds the code.' );
		self::assertSame( '', Queues::find( $this->possession )['place'] ?? null, 'A form without the field keeps what is stored.' );
		$added = Queues::where(
			array(
				'location_id' => $this->location,
				'name'        => 'Protocol',
			)
		);
		self::assertSame( 'Ground floor, counter 1', $added[0]['place'] ?? null );
		self::assertInstanceOf( \WP_Error::class, Queues::update( $this->hr, array( 'place' => str_repeat( 'x', 41 ) ) ), 'Forty characters at most.' );
		$_REQUEST = array();

		// A refused save shows what was typed, and what is stored otherwise.
		$views = LocationStructure::queues(
			$this->location,
			array(
				'waitcast_action' => 'save_queues',
				'queues'          => array( $this->hr => array( 'place' => ' Typed ' ) ),
			)
		);
		$by    = array_column( $views, 'place', 'id' );
		self::assertSame( 'Typed', $by[ $this->hr ] ?? null );
		self::assertSame( 'Annex', $by[ $this->library ] ?? null );
	}
}
