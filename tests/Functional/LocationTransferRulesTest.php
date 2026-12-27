<?php
/**
 * A location's file, from export to import, at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationTransfer;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WP_UnitTestCase;

/**
 * What moving a location between sites (#933) answers at its edges: each
 * action reaches its own step and an unknown one none; the file is pretty,
 * keeps its slashes and accents as written; a preview's token is twenty
 * characters, kept under the user's own key, and confirms once.
 *
 * @covers \WaitCast\Admin\LocationTransfer
 */
final class LocationTransferRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->location = (int) Locations::insert( array( 'name' => 'Recepção / Sul' ) );
		Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
	}

	/**
	 * The location's file.
	 */
	private function exported(): string {
		$errors = array();
		self::assertNull( LocationTransfer::process( LocationTransfer::EXPORT, $this->location, array(), $errors ) );
		$download = LocationTransfer::download();
		self::assertIsArray( $download );
		return $download['body'];
	}

	public function test_an_unknown_action_reaches_no_step(): void {
		$this->exported();
		$errors = array();
		self::assertNull( LocationTransfer::process( 'fake-action', $this->location, array(), $errors ) );
		self::assertNull( LocationTransfer::download() );
		self::assertNull( LocationTransfer::shown() );
		self::assertSame( array(), $errors );
	}

	public function test_the_file_is_pretty_and_keeps_slashes_and_accents(): void {
		$body = $this->exported();
		self::assertStringContainsString( "\n", $body );
		self::assertStringContainsString( 'Recepção / Sul', $body );
		self::assertStringNotContainsString( '\\u', $body );
		self::assertStringNotContainsString( '\\/', $body );
	}

	public function test_a_preview_is_kept_under_the_users_own_key_and_confirms_once(): void {
		$body   = $this->exported();
		$errors = array();
		self::assertNull( LocationTransfer::process( LocationTransfer::PREVIEW, 0, array( LocationTransfer::FIELD => $body ), $errors ) );
		self::assertSame( array(), $errors );
		$shown = LocationTransfer::shown();
		self::assertIsArray( $shown );
		self::assertSame( 20, strlen( $shown['token'] ) );
		self::assertIsArray( get_transient( 'waitcast_import_' . get_current_user_id() . '_' . $shown['token'] ) );

		$url = LocationTransfer::process(
			LocationTransfer::CREATE,
			0,
			array(
				'token' => $shown['token'],
				'name'  => 'Copy',
			),
			$errors
		);
		self::assertIsString( $url );
		self::assertStringContainsString( 'done=imported', $url );
		self::assertFalse( get_transient( 'waitcast_import_' . get_current_user_id() . '_' . $shown['token'] ) );
	}
}
