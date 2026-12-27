<?php
/**
 * The panel routes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Panel\Wake;
use WaitCast\Queue\DayClose;
use WaitCast\Model\LocationDay;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\PanelController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What the panel routes (#884) rely on: a close past its Undo window
 * applied before the board is read, a tag that changes when a wake alert
 * is raised, and a saved configuration no cache keeps.
 *
 * @covers \WaitCast\Rest\PanelController
 */
final class PanelControllerRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $panel;
	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Wake::OPTION );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		$this->token = $claim['token'];
	}

	public function tear_down(): void {
		delete_option( Wake::OPTION );
		parent::tear_down();
	}

	public function test_a_close_past_its_undo_window_is_applied_before_the_board_is_read(): void {
		$queue = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$day   = LocationDay::day( $this->location, time() );
		self::assertTrue( Queues::beginClose( $queue, $day, Locations::LEFTOVER_DISCARD, 1, time() - DayClose::UNDO_SECONDS - 5 ) );

		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		self::assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		self::assertNull( Queues::find( $queue )['closing_at'] ?? null, 'Settled by the read.' );
	}

	public function test_the_tag_changes_when_a_wake_alert_is_raised(): void {
		$device = (array) Devices::find( $this->panel );
		$day    = LocationDay::day( $this->location, time() );
		$before = PanelController::etag( $device, $day );
		update_option(
			Wake::OPTION,
			array(
				$this->panel => array(
					'id' => 'fake-wake',
					'at' => time(),
				),
			)
		);
		self::assertNotSame( $before, PanelController::etag( $device, $day ) );
	}

	public function test_a_saved_configuration_is_not_kept(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/' . $this->panel . '/panel' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{}' );
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( 'no-store', $answer->get_headers()['Cache-Control'] ?? '' );
	}
}
