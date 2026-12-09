<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\PrivateMedia;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WaitCast\Rest\AlertsController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Messages and emergency notices over REST (#326): what each route sends,
 * lists and ends, and that the models' rules answer a refused request.
 *
 * @covers \WaitCast\Rest\AlertsController
 */
final class AlertsRestTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( Messages::OPTION );
		delete_option( Emergency::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::INTEGRATION_EMERGENCY ) ) );
	}

	public function tear_down(): void {
		unset( $_POST[ PrivateMedia::PARAM ] );
		parent::tear_down();
	}

	/**
	 * A paired panel of a location.
	 *
	 * @param int $location The location.
	 */
	private function panel( int $location ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/waitcast/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_message_is_sent_listed_and_ended(): void {
		$one  = $this->panel( $this->location );
		$two  = $this->panel( $this->location );
		$sent = $this->call(
			'POST',
			'/messages',
			array(
				'panels'  => array( $one, $two, 999999 ),
				'title'   => '  Short <b>break</b> ',
				'body'    => 'Back at 2 pm.',
				'minutes' => 10,
				'source'  => 'school_system',
			)
		);
		self::assertSame( 201, $sent->get_status() );
		$message = $sent->get_data();
		self::assertSame( 'Short break', $message['title'], 'Messages::send() makes the text plain.' );
		self::assertSame( array( $one, $two ), $message['panels'], 'An unknown panel is left out.' );
		self::assertSame( 'school_system', $message['source'] );
		self::assertSame( $message['id'], Messages::current( $one, time() )['id'] ?? null );

		self::assertSame( array( $message ), $this->call( 'GET', '/messages' )->get_data() );
		self::assertSame( 204, $this->call( 'DELETE', '/messages/' . $message['id'] )->get_status() );
		self::assertNull( Messages::current( $two, time() ) );
		self::assertSame( 404, $this->call( 'DELETE', '/messages/' . $message['id'] )->get_status(), 'Nothing shows with that id any more.' );
	}

	public function test_a_message_without_a_source_says_it_came_from_the_api(): void {
		$sent = $this->call(
			'POST',
			'/messages',
			array(
				'panels'  => array( $this->panel( $this->location ) ),
				'title'   => 'Short break',
				'minutes' => 5,
			)
		);
		self::assertSame( AlertsController::SOURCE, $sent->get_data()['source'] );
	}

	public function test_a_refused_message_answers_the_models_reason(): void {
		$panel = $this->panel( $this->location );
		foreach ( array(
			'waitcast_message_title'   => array(
				'title'   => ' ',
				'minutes' => 5,
				'panels'  => array( $panel ),
			),
			'waitcast_message_minutes' => array(
				'title'   => 'Break',
				'minutes' => 0,
				'panels'  => array( $panel ),
			),
			'waitcast_message_panels'  => array(
				'title'   => 'Break',
				'minutes' => 5,
				'panels'  => array( 999999 ),
			),
		) as $code => $params ) {
			$answer = $this->call( 'POST', '/messages', $params );
			self::assertSame( 400, $answer->get_status(), $code );
			self::assertSame( $code, $answer->get_data()['code'] );
		}
		self::assertSame( array(), Messages::live( time() ) );
	}

	public function test_an_emergency_goes_to_locations_and_panels_as_one_notice(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$here  = $this->panel( $this->location );
		$there = $this->panel( $annex );
		$sent  = $this->call(
			'POST',
			'/emergencies',
			array(
				'locations' => array( $this->location ),
				'panels'    => array( $here, $there ),
				'level'     => 'orange',
				'title'     => 'Heavy rain',
				'body'      => 'Stay inside.',
				'minutes'   => 30,
			)
		);
		self::assertSame( 201, $sent->get_status() );
		$notice = $sent->get_data();
		self::assertSame( 'orange', $notice['level'] );
		self::assertFalse( $notice['everywhere'] );
		self::assertSame( array( $this->location ), $notice['locations'] );
		self::assertSame( array( $there ), $notice['panels'], 'A panel of a chosen location is covered by it.' );
		self::assertSame( $notice['id'], Emergency::current( $annex, time(), $there )['id'] ?? null );

		self::assertSame( array( $notice ), $this->call( 'GET', '/emergencies' )->get_data() );
		self::assertSame( 204, $this->call( 'DELETE', '/emergencies/' . $notice['id'] )->get_status() );
		self::assertSame( array(), Emergency::live( time() ) );
		self::assertSame( 404, $this->call( 'DELETE', '/emergencies/' . $notice['id'] )->get_status() );
	}

	public function test_an_emergency_can_go_everywhere(): void {
		$sent = $this->call(
			'POST',
			'/emergencies',
			array(
				'everywhere' => true,
				'level'      => 'red',
				'title'      => 'Evacuate',
				'minutes'    => 15,
			)
		);
		self::assertSame( 201, $sent->get_status() );
		self::assertTrue( $sent->get_data()['everywhere'] );
		self::assertSame( array(), $sent->get_data()['locations'] );
	}

	public function test_a_refused_emergency_answers_the_models_reason(): void {
		$nowhere = $this->call(
			'POST',
			'/emergencies',
			array(
				'level'   => 'red',
				'title'   => 'Evacuate',
				'minutes' => 15,
			)
		);
		self::assertSame( 400, $nowhere->get_status() );
		self::assertSame( 'waitcast_emergency_where', $nowhere->get_data()['code'] );

		$level = $this->call(
			'POST',
			'/emergencies',
			array(
				'everywhere' => true,
				'level'      => 'blue',
				'title'      => 'Evacuate',
				'minutes'    => 15,
			)
		);
		self::assertSame( 400, $level->get_status(), 'The level is one of Emergency::levels().' );
		self::assertSame( array(), Emergency::live( time() ) );
	}

	public function test_a_multipart_upload_may_ask_to_be_panels_only(): void {
		$file = wp_tempnam( 'h264.mp4' );
		copy( dirname( __DIR__ ) . '/fixtures/media/h264.mp4', $file );
		// Under the test suite WordPress names the upload action
		// `wp_handle_mock_upload`, so its prefilter hook carries that name;
		// on a site it is the `wp_handle_upload_prefilter` PrivateMedia hooks.
		add_filter( 'wp_handle_mock_upload_prefilter', array( PrivateMedia::class, 'prefilter' ) );
		$_POST[ PrivateMedia::PARAM ] = '1';
		$request                      = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_file_params(
			array(
				'file' => array(
					'name'     => 'clip.mp4',
					'type'     => 'video/mp4',
					'size'     => filesize( $file ),
					'tmp_name' => $file,
					'error'    => 0,
				),
			)
		);
		$upload = rest_get_server()->dispatch( $request );
		PrivateMedia::undivert();
		self::assertSame( 201, $upload->get_status() );
		$attachment = (int) $upload->get_data()['id'];
		self::assertTrue( PrivateMedia::is( $attachment ), 'The field waitcast_panels_only=1 sends the file to the folder.' );
		self::assertStringNotContainsString( 'clip', (string) get_attached_file( $attachment ), 'Under a random name.' );
	}
}
