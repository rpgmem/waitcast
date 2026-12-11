<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\CallOrderMigration;
use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * The one-shot move of the call order off queues and locations (#365).
 *
 * @covers \WaitCast\Database\CallOrderMigration
 * @covers \WaitCast\Queue\CallOrder
 */
final class CallOrderMigrationTest extends WP_UnitTestCase {

	/**
	 * The old columns, as revision 29 declared them.
	 */
	private const OLD = array(
		Schema::QUEUES    => array(
			'priority_order'  => "varchar(10) NOT NULL DEFAULT 'always'",
			'priority_ratio'  => 'tinyint(3) unsigned NOT NULL DEFAULT 2',
			'return_position' => "varchar(10) NOT NULL DEFAULT 'second'",
			'return_after'    => 'tinyint(3) unsigned NOT NULL DEFAULT 3',
		),
		Schema::LOCATIONS => array(
			'absent_mode'    => "varchar(10) NOT NULL DEFAULT 'off'",
			'absent_returns' => 'tinyint(3) unsigned NOT NULL DEFAULT 1',
			'absent_window'  => 'smallint(5) unsigned NOT NULL DEFAULT 0',
			'absent_caller'  => "varchar(10) NOT NULL DEFAULT 'any'",
			'leftover_mode'  => "varchar(10) NOT NULL DEFAULT 'discard'",
		),
		Schema::TICKETS   => array(
			'return_calls' => 'smallint(5) unsigned NOT NULL DEFAULT 0',
		),
	);

	/**
	 * An old queue row.
	 *
	 * @param int                  $id       Queue id.
	 * @param int                  $location Location id.
	 * @param array<string, mixed> $settings The old settings.
	 * @return array{id: int, location_id: int, position: int, priority_order: string, priority_ratio: int, return_position: string, return_after: int}
	 */
	private static function queue( int $id, int $location, array $settings = array() ): array {
		return array(
			'id'              => $id,
			'location_id'     => $location,
			'position'        => (int) ( $settings['position'] ?? 0 ),
			'priority_order'  => (string) ( $settings['priority_order'] ?? 'always' ),
			'priority_ratio'  => (int) ( $settings['priority_ratio'] ?? 2 ),
			'return_position' => (string) ( $settings['return_position'] ?? 'second' ),
			'return_after'    => (int) ( $settings['return_after'] ?? 3 ),
		);
	}

	/**
	 * An old location row.
	 *
	 * @param int                  $id       Location id.
	 * @param array<string, mixed> $settings The old settings.
	 * @return array{id: int, absent_mode: string, absent_returns: int, absent_window: int, absent_caller: string, leftover_mode: string}
	 */
	private static function location( int $id, array $settings = array() ): array {
		return array(
			'id'             => $id,
			'absent_mode'    => (string) ( $settings['absent_mode'] ?? 'off' ),
			'absent_returns' => (int) ( $settings['absent_returns'] ?? 1 ),
			'absent_window'  => (int) ( $settings['absent_window'] ?? 0 ),
			'absent_caller'  => (string) ( $settings['absent_caller'] ?? 'any' ),
			'leftover_mode'  => (string) ( $settings['leftover_mode'] ?? 'discard' ),
		);
	}

	/**
	 * A block of an order, by id.
	 *
	 * @param list<array<string, mixed>> $order The order.
	 * @param string                     $id    The block.
	 * @return array<string, mixed>
	 */
	private static function blockOf( array $order, string $id ): array {
		foreach ( $order as $block ) {
			if ( $id === $block['id'] ) {
				return $block;
			}
		}
		self::fail( 'No block ' . $id );
	}

	public function test_uniform_default_settings_give_todays_default_order(): void {
		$plan = CallOrderMigration::plan(
			array( self::queue( 1, 1 ), self::queue( 2, 2 ) ),
			array( self::location( 1 ), self::location( 2 ) )
		);
		self::assertSame( CallOrder::defaults(), $plan['general'], 'Nothing set means the default order, which calls as before.' );
		self::assertSame( array(), $plan['own'] );
		self::assertSame( array(), $plan['mixed'] );
		self::assertSame(
			array(
				1 => false,
				2 => false,
			),
			$plan['marking']
		);
	}

	public function test_one_divergent_location_gets_its_own_order(): void {
		$plan = CallOrderMigration::plan(
			array(
				self::queue( 1, 1 ),
				self::queue( 2, 2 ),
				self::queue(
					3,
					3,
					array(
						'priority_order' => 'ratio',
						'priority_ratio' => 3,
					)
				),
			),
			array( self::location( 1 ), self::location( 2 ), self::location( 3 ) )
		);
		self::assertSame( CallOrder::PRIORITY_ALWAYS, self::blockOf( $plan['general'], CallOrder::NORMAL )['priority'], 'Most queues win.' );
		self::assertSame( array( 3 ), array_keys( $plan['own'] ) );
		$normal = self::blockOf( $plan['own'][3], CallOrder::NORMAL );
		self::assertSame( CallOrder::PRIORITY_RATIO, $normal['priority'] );
		self::assertSame( 3, $normal['ratio'] );
	}

	public function test_a_location_whose_queues_disagree_takes_its_first_and_is_recorded(): void {
		$plan = CallOrderMigration::plan(
			array(
				self::queue(
					2,
					1,
					array(
						'position'        => 1,
						'return_position' => 'end',
					)
				),
				self::queue(
					1,
					1,
					array(
						'position'        => 0,
						'return_position' => 'after',
						'return_after'    => 2,
					)
				),
				self::queue( 3, 2 ),
				self::queue( 4, 3 ),
			),
			array( self::location( 1 ), self::location( 2 ), self::location( 3 ) )
		);
		self::assertSame( array( 1 ), $plan['mixed'] );
		self::assertSame( CallOrder::RETURN_SECOND, self::blockOf( $plan['general'], CallOrder::RETURNED )['position'] );
		$returned = self::blockOf( $plan['own'][1], CallOrder::RETURNED );
		self::assertSame( CallOrder::RETURN_NTH, $returned['position'], 'The first queue by position.' );
		self::assertSame( 3, $returned['nth'] );
	}

	public function test_the_return_place_becomes_a_position(): void {
		$cases = array(
			array( 'next', 3, CallOrder::RETURN_FIRST, CallOrder::NTH_DEFAULT ),
			array( 'second', 3, CallOrder::RETURN_SECOND, CallOrder::NTH_DEFAULT ),
			array( 'after', 0, CallOrder::RETURN_NTH, CallOrder::NTH_MIN ),
			array( 'after', 5, CallOrder::RETURN_NTH, 6 ),
			array( 'after', 40, CallOrder::RETURN_NTH, CallOrder::NTH_MAX ),
			array( 'end', 3, CallOrder::RETURN_END, CallOrder::NTH_DEFAULT ),
		);
		foreach ( $cases as $case ) {
			$plan     = CallOrderMigration::plan(
				array(
					self::queue(
						1,
						1,
						array(
							'return_position' => $case[0],
							'return_after'    => $case[1],
						)
					),
				),
				array( self::location( 1 ) )
			);
			$returned = self::blockOf( $plan['general'], CallOrder::RETURNED );
			self::assertSame( array( $case[2], $case[3] ), array( $returned['position'], $returned['nth'] ), $case[0] . ' ' . $case[1] );
		}
	}

	public function test_absent_and_leftover_settings_map_onto_the_blocks(): void {
		$returning = array(
			'absent_mode'    => 'return',
			'absent_returns' => 3,
			'absent_window'  => 45,
			'absent_caller'  => 'desk',
			'leftover_mode'  => 'carry',
		);
		$plan      = CallOrderMigration::plan(
			array( self::queue( 1, 1 ), self::queue( 2, 2 ), self::queue( 3, 3 ), self::queue( 4, 4 ) ),
			array(
				self::location( 1, $returning ),
				self::location(
					2,
					array(
						'absent_mode'   => 'see',
						'leftover_mode' => 'carry',
					)
				),
				self::location( 3 ),
				self::location( 4, $returning ),
			)
		);
		self::assertSame(
			array(
				1 => true,
				2 => true,
				3 => false,
				4 => true,
			),
			$plan['marking'],
			'See and return both let operators mark absent.'
		);
		$returned = self::blockOf( $plan['general'], CallOrder::RETURNED );
		self::assertTrue( $returned['enabled'] );
		self::assertSame( array( 3, 45, CallOrder::CALLER_DESK ), array( $returned['max_returns'], $returned['window'], $returned['caller'] ), 'The settings most returning locations used.' );
		self::assertSame( Locations::LEFTOVER_CARRY, self::blockOf( $plan['general'], CallOrder::NORMAL )['leftover'] );

		self::assertSame( array( 2, 3 ), array_keys( $plan['own'] ) );
		self::assertFalse( self::blockOf( $plan['own'][2], CallOrder::RETURNED )['enabled'], 'See lists absent tickets and never returns them.' );
		self::assertSame( Locations::LEFTOVER_DISCARD, self::blockOf( $plan['own'][3], CallOrder::NORMAL )['leftover'], 'The location that discarded keeps discarding.' );
		self::assertTrue( self::blockOf( $plan['own'][3], CallOrder::RETURNED )['enabled'], 'A location that did not mark absent keeps the general Returned settings.' );
	}

	public function test_the_migration_moves_the_stored_settings_once_and_drops_the_columns(): void {
		global $wpdb;
		$ids = array();
		try {
			foreach ( self::OLD as $table => $columns ) {
				foreach ( $columns as $column => $definition ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the definition is a constant of this test.
					$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN %i {$definition}", Schema::table( $table ), $column ) );
				}
			}
			$same      = (int) Locations::insert( array( 'name' => 'Same' ) );
			$different = (int) Locations::insert( array( 'name' => 'Different' ) );
			$ids       = array( $same, $different );
			$wpdb->update(
				Schema::table( Schema::LOCATIONS ),
				array(
					'absent_mode'   => 'return',
					'leftover_mode' => 'carry',
				),
				array( 'id' => $different )
			);
			$main    = (int) Queues::insert( array( 'location_id' => $same, 'name' => 'Main' ) );
			$other   = (int) Queues::insert( array( 'location_id' => $different, 'name' => 'Main' ) );
			$service = (int) Services::insert( array( 'location_id' => $same, 'queue_id' => $main, 'name' => 'Enrolment' ) );
			$wpdb->update( Schema::table( Schema::QUEUES ), array( 'return_position' => 'end' ), array( 'id' => $other ) );
			$issued = TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER );
			self::assertIsArray( $issued );
			$ticket = (int) $issued['ticket']['id'];
			$wpdb->update( Schema::table( Schema::TICKETS ), array( 'called_at' => time() ), array( 'id' => $ticket ) );

			self::assertTrue( CallOrderMigration::run() );

			self::assertSame( CallOrder::defaults(), CallOrder::general(), 'One location each way: the first found wins the tie.' );
			self::assertNull( CallOrder::own( $same ) );
			$own = CallOrder::own( $different );
			self::assertNotNull( $own );
			self::assertSame( CallOrder::RETURN_END, self::blockOf( $own, CallOrder::RETURNED )['position'] );
			self::assertSame( Locations::LEFTOVER_CARRY, CallOrder::leftover( $different ) );
			self::assertFalse( Locations::find( $same )['absent_marking'] ?? null );
			self::assertTrue( Locations::find( $different )['absent_marking'] ?? null );
			self::assertSame( array(), CallOrder::mixed() );
			self::assertSame( CallOrder::NORMAL, Tickets::find( $ticket )['call_block'] ?? null, 'A call made before counts as the Normal queue block\'s.' );
			foreach ( self::OLD as $table => $columns ) {
				$present = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( $table ) ) );
				self::assertSame( array(), array_intersect( array_keys( $columns ), $present ), $table );
			}

			CallOrder::saveGeneral( array() );
			self::assertFalse( CallOrderMigration::run(), 'Once moved, nothing is moved again.' );
			self::assertSame( CallOrder::sanitize( array() ), CallOrder::general() );
		} finally {
			$this->cleanUp( $ids );
		}
	}

	/**
	 * Undo what the ALTER statements committed: the old columns, the rows and
	 * the options, then commit the undoing, because a schema change ends the
	 * test's transaction.
	 *
	 * @param list<int> $locations The locations made.
	 */
	private function cleanUp( array $locations ): void {
		global $wpdb;
		foreach ( self::OLD as $table => $columns ) {
			$present = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( $table ) ) );
			foreach ( array_intersect( array_keys( $columns ), $present ) as $column ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', Schema::table( $table ), $column ) );
			}
		}
		foreach ( $locations as $location ) {
			foreach ( array( Schema::TICKETS, Schema::SEQUENCES, Schema::SERVICES, Schema::QUEUES ) as $table ) {
				$wpdb->delete( Schema::table( $table ), array( 'location_id' => $location ) );
			}
			$wpdb->delete( Schema::table( Schema::LOCATIONS ), array( 'id' => $location ) );
		}
		delete_option( CallOrder::OPTION );
		delete_option( CallOrder::MIXED_OPTION );
		$wpdb->query( 'COMMIT' );
	}
}
