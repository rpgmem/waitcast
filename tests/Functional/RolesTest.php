<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WP_UnitTestCase;

/**
 * The two roles, what each may do, and that they appear after an update with
 * no reactivation.
 *
 * @covers \WaitCast\Access\Roles
 */
final class RolesTest extends WP_UnitTestCase {

	public function test_the_roles_are_synced_when_the_stored_revision_is_behind(): void {
		remove_role( Roles::OPERATOR );
		remove_role( Roles::MANAGER );
		update_option( Roles::ROLES_OPTION, Roles::REVISION );
		Roles::maybeSync();
		self::assertNull( get_role( Roles::OPERATOR ), 'A current revision costs one option read and nothing else.' );

		delete_option( Roles::ROLES_OPTION );
		Roles::maybeSync();
		self::assertSame( 'WaitCast - Operator', wp_roles()->role_names[ Roles::OPERATOR ] );
		self::assertSame( 'WaitCast - Manager', wp_roles()->role_names[ Roles::MANAGER ] );
		self::assertSame( Roles::REVISION, (int) get_option( Roles::ROLES_OPTION ) );
	}

	public function test_a_role_gains_what_its_definition_grants_and_keeps_what_it_had(): void {
		Roles::sync();
		$role = get_role( Roles::MANAGER );
		self::assertNotNull( $role );
		$role->remove_cap( Roles::MANAGE_DEVICES );
		$role->add_cap( 'waitcast_custom' );
		Roles::sync();
		$role = get_role( Roles::MANAGER );
		self::assertNotNull( $role );
		self::assertTrue( $role->has_cap( Roles::MANAGE_DEVICES ) );
		self::assertTrue( $role->has_cap( 'waitcast_custom' ), 'A sync never takes a capability away.' );
	}

	public function test_an_operator_calls_a_manager_also_pairs_and_an_administrator_does_both(): void {
		Roles::sync();
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$manager  = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );

		self::assertTrue( user_can( $operator, Roles::CALL ) );
		self::assertFalse( user_can( $operator, Roles::MANAGE_DEVICES ) );
		self::assertFalse( user_can( $operator, 'edit_posts' ), 'An operator only calls tickets.' );
		self::assertTrue( user_can( $manager, Roles::CALL ) );
		self::assertTrue( user_can( $manager, Roles::MANAGE_DEVICES ) );
		foreach ( Roles::capabilities() as $cap ) {
			self::assertTrue( user_can( $admin, $cap ), "An administrator has {$cap} without a WaitCast role." );
			self::assertFalse( user_can( $editor, $cap ) );
		}
		self::assertFalse( get_role( 'administrator' )?->has_cap( Roles::CALL ) ?? true, 'Nothing is written onto WordPress\'s own roles.' );
	}

	public function test_the_hooks_are_registered(): void {
		Roles::register();
		self::assertSame( 10, has_action( 'plugins_loaded', array( Roles::class, 'maybeSync' ) ) );
		self::assertSame( 10, has_filter( 'user_has_cap', array( Roles::class, 'grant' ) ) );
	}
}
