<?php
/**
 * The device routes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\SoundTest;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What the device routes (#888) answer: a sound test sent is accepted as
 * `{sent: true}`, and a model's error without a status becomes a 400.
 *
 * @covers \WaitCast\Rest\DevicesController
 */
final class DevicesControllerRulesTest extends WP_UnitTestCase {

	public function test_a_sound_test_sent_answers_sent_true(): void {
		Roles::sync();
		delete_option( SoundTest::OPTION );
		do_action( 'rest_api_init', rest_get_server() );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/' . (int) $claim['device']['id'] . '/sound-test' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'what'    => 'chime',
					'chime'   => Settings::CHIME_VOLUME_DEFAULT,
					'content' => Settings::CONTENT_VOLUME_DEFAULT,
				)
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 202, $answer->get_status() );
		self::assertSame( array( 'sent' => true ), $answer->get_data() );
		delete_option( SoundTest::OPTION );
	}

	public function test_a_models_error_without_a_status_is_a_bad_request(): void {
		self::assertSame( array( 'status' => 400 ), DevicesController::badRequest( new WP_Error( 'fake-code', 'No.' ) )->get_error_data() );
	}
}
