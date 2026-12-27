<?php
/**
 * A sync group's delete at its edge.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WP_UnitTestCase;

/**
 * Deleting a sync group frees its own panels only (#890).
 *
 * @covers \WaitCast\Model\SyncGroups
 */
final class SyncGroupsRulesTest extends WP_UnitTestCase {

	public function test_deleting_a_group_frees_its_own_panels_only(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$groups   = array();
		$panels   = array();
		foreach ( array( 'Hall', 'Corridor' ) as $label ) {
			$group = SyncGroups::insert(
				array(
					'location_id' => $location,
					'label'       => $label,
					'mode'        => SyncGroups::MODE_SYNC,
				)
			);
			self::assertIsInt( $group );
			$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, 1, time() );
			self::assertIsArray( $pairing );
			$claim = Pairing::claim( $pairing['code'], '', time() );
			self::assertIsArray( $claim );
			$panel = (int) $claim['device']['id'];
			self::assertTrue( Devices::update( $panel, array( 'sync_group_id' => $group ) ) );
			$groups[] = $group;
			$panels[] = $panel;
		}

		self::assertTrue( SyncGroups::delete( $groups[0] ) );
		self::assertNull( Devices::find( $panels[0] )['sync_group_id'] ?? null );
		self::assertSame( $groups[1], Devices::find( $panels[1] )['sync_group_id'] ?? null, 'The other group keeps its panel.' );
	}
}
