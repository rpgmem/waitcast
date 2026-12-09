<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\SoundTest;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The test call sent to a panel from Devices (#321): who may send it, how
 * long it waits, what the board and its tag carry, and the screen's button.
 *
 * @covers \WaitCast\Panel\SoundTest
 * @covers \WaitCast\Admin\DevicesPage
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 */
final class PanelSoundTestTest extends WP_UnitTestCase {

	private int $location;

	private int $panel;

	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( SoundTest::OPTION );
		$this->location                = (int) Locations::insert( array( 'name' => 'Reception' ) );
		[ $this->panel, $this->token ] = $this->pair( Devices::KIND_PANEL, 'Hall' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$this->resetPage();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetPage();
		parent::tear_down();
	}

	private function resetPage(): void {
		foreach ( array( 'errors' => array(), 'old' => array(), 'code' => null ) as $name => $value ) {
			$property = new \ReflectionProperty( DevicesPage::class, $name );
			$property->setValue( null, $value );
		}
	}

	/**
	 * Pair a device at the location.
	 *
	 * @return array{0: int, 1: string} Id and token.
	 */
	private function pair( string $kind, string $label ): array {
		$pairing = Pairing::create( $kind, $this->location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return array( (int) $claim['device']['id'], $claim['token'] );
	}

	private function poll( string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::DEVICES );
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	public function test_a_command_waits_for_its_panel_and_each_send_is_new(): void {
		$now = time();
		self::assertNull( SoundTest::current( $this->panel, $now ) );
		self::assertTrue( SoundTest::send( $this->panel, $now ) );
		$id = SoundTest::current( $this->panel, $now + SoundTest::SECONDS - 1 )['id'] ?? '';
		self::assertNotSame( '', $id );
		self::assertNull( SoundTest::current( $this->panel, $now + SoundTest::SECONDS ), 'It is dropped at its end.' );
		self::assertSame( get_current_user_id(), get_option( SoundTest::OPTION )[ $this->panel ]['sent_by'] );
		self::assertFalse( wp_load_alloptions()[ SoundTest::OPTION ] ?? false, 'The option is not autoloaded.' );

		self::assertTrue( SoundTest::send( $this->panel, $now ) );
		self::assertNotSame( $id, SoundTest::current( $this->panel, $now )['id'] ?? '', 'Sending again is a new test.' );

		self::assertTrue( SoundTest::send( $this->panel, $now + SoundTest::SECONDS ) );
		self::assertCount( 1, SoundTest::live( $now + SoundTest::SECONDS ), 'An expired command is dropped on the next write.' );
	}

	public function test_the_panel_and_the_capability_are_checked_inside(): void {
		$now        = time();
		[ $issuer ] = $this->pair( Devices::KIND_ISSUER, 'Totem' );
		[ $gone ]   = $this->pair( Devices::KIND_PANEL, 'Gone' );
		self::assertTrue( Pairing::revoke( $gone, get_current_user_id(), $now ) );
		foreach ( array( $issuer, $gone, 999999 ) as $device ) {
			$refused = SoundTest::send( $device, $now );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'waitcast_sound_test_panel', $refused->get_error_code() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$refused = SoundTest::send( $this->panel, $now );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_sound_test_forbidden', $refused->get_error_code() );
		self::assertNull( SoundTest::current( $this->panel, $now ) );
	}

	public function test_an_entry_out_of_shape_is_ignored(): void {
		update_option(
			SoundTest::OPTION,
			array(
				$this->panel => array( 'id' => 5 ),
				'x'          => array(
					'id'    => 'a',
					'until' => time() + 60,
				),
			),
			false
		);
		self::assertNull( SoundTest::current( $this->panel, time() ) );
		self::assertSame( array(), SoundTest::live( time() ) );
	}

	public function test_the_board_carries_the_command_and_the_tag_follows_it(): void {
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['sound_test'] );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		self::assertSame( 304, $this->poll( $etag )->get_status() );
		self::assertTrue( SoundTest::send( $this->panel, time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'A test changes the tag.' );
		self::assertSame( array( 'id' ), array_keys( $moved->get_data()['sound_test'] ), 'Nothing but its id.' );
	}

	public function test_the_row_sends_it_and_a_refusal_needs_the_nonce(): void {
		self::assertStringContainsString( 'Test sound', $this->render() );

		$redirect = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'sound_test',
				'device'          => (string) $this->panel,
			)
		);
		self::assertStringContainsString( 'done=sound_test', $redirect );
		self::assertNotNull( SoundTest::current( $this->panel, time() ) );
		self::assertStringContainsString( esc_html( DevicesPage::diagnosticNotice( 'sound_test' ) ), $this->render( array( 'done' => 'sound_test' ) ) );

		$this->resetPage();
		self::assertNull(
			DevicesPage::process(
				array(
					'waitcast_action' => 'sound_test',
					'device'          => '999999',
				)
			)
		);
		self::assertStringContainsString( 'This device is not an active panel.', $this->render() );

		delete_option( SoundTest::OPTION );
		$this->resetPage();
		$_REQUEST = array();
		try {
			DevicesPage::process(
				array(
					'waitcast_action' => 'sound_test',
					'device'          => (string) $this->panel,
				)
			);
			self::fail( 'A post without its nonce goes no further.' );
		} catch ( \WPDieException $e ) {
			self::assertNull( SoundTest::current( $this->panel, time() ) );
		}
	}
}
