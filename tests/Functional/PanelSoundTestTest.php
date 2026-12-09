<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\SettingsPage;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\SoundTest;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * A sound of the Sound card tested on a panel (#321): who may send it, what
 * and at which levels, how long it waits, what the board and its tag carry,
 * the REST route and the card's picker.
 *
 * @covers \WaitCast\Panel\SoundTest
 * @covers \WaitCast\Admin\SettingsPage
 * @covers \WaitCast\Rest\DevicesController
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
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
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
	 * Post a test through the REST route.
	 *
	 * @param array<string, mixed> $body The body.
	 */
	private function post( int $panel, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/' . $panel . '/sound-test' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_command_carries_what_and_the_levels_and_waits_for_its_panel(): void {
		$now = time();
		self::assertNull( SoundTest::current( $this->panel, $now ) );
		self::assertTrue( SoundTest::send( $this->panel, 'content', 80, 60, $now ) );
		$view = SoundTest::current( $this->panel, $now + SoundTest::SECONDS - 1 );
		self::assertIsArray( $view );
		self::assertSame( array( 'id', 'what', 'chime', 'content' ), array_keys( $view ), 'Nothing but the test.' );
		self::assertSame( array( 'content', 80, 60 ), array( $view['what'], $view['chime'], $view['content'] ) );
		self::assertNull( SoundTest::current( $this->panel, $now + SoundTest::SECONDS ), 'It is dropped at its end.' );
		self::assertSame( get_current_user_id(), get_option( SoundTest::OPTION )[ $this->panel ]['sent_by'] );
		self::assertFalse( wp_load_alloptions()[ SoundTest::OPTION ] ?? false, 'The option is not autoloaded.' );

		self::assertTrue( SoundTest::send( $this->panel, 'voice', 90, 70, $now ) );
		self::assertNotSame( $view['id'], SoundTest::current( $this->panel, $now )['id'] ?? '', 'Sending again is a new test.' );

		self::assertTrue( SoundTest::send( $this->panel, 'chime', 90, 70, $now + SoundTest::SECONDS ) );
		self::assertCount( 1, SoundTest::live( $now + SoundTest::SECONDS ), 'An expired command is dropped on the next write.' );
	}

	public function test_the_kind_the_levels_the_panel_and_the_capability_are_checked_inside(): void {
		$now = time();
		foreach (
			array(
				array( 'music', 90, 70, 'waitcast_sound_test_kind' ),
				array( 'chime', Settings::CHIME_VOLUME_MIN - 1, 30, 'waitcast_sound_test_volume' ),
				array( 'chime', Settings::CHIME_VOLUME_MAX + 1, 70, 'waitcast_sound_test_volume' ),
				array( 'content', 90, Settings::CONTENT_VOLUME_MIN - 1, 'waitcast_sound_test_volume' ),
				array( 'content', 75, 56, 'waitcast_sound_test_volume' ),
			) as [ $what, $chime, $content, $code ]
		) {
			$refused = SoundTest::send( $this->panel, $what, $chime, $content, $now );
			self::assertInstanceOf( WP_Error::class, $refused, "$what $chime $content" );
			self::assertSame( $code, $refused->get_error_code() );
		}
		self::assertTrue( SoundTest::send( $this->panel, 'content', 75, 55, $now ), 'The content may reach the chime minus the gap.' );

		[ $issuer ] = $this->pair( Devices::KIND_ISSUER, 'Totem' );
		[ $gone ]   = $this->pair( Devices::KIND_PANEL, 'Gone' );
		self::assertTrue( Pairing::revoke( $gone, get_current_user_id(), $now ) );
		foreach ( array( $issuer, $gone, 999999 ) as $device ) {
			$refused = SoundTest::send( $device, 'voice', 90, 70, $now );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'waitcast_sound_test_panel', $refused->get_error_code() );
		}

		delete_option( SoundTest::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$refused = SoundTest::send( $this->panel, 'voice', 90, 70, $now );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_sound_test_forbidden', $refused->get_error_code() );
		self::assertNull( SoundTest::current( $this->panel, $now ) );
	}

	public function test_an_entry_out_of_shape_is_ignored_and_missing_levels_read_as_the_defaults(): void {
		update_option(
			SoundTest::OPTION,
			array(
				$this->panel => array(
					'id'    => 'a',
					'what'  => 'voice',
					'until' => time() + 60,
				),
				'x'          => array(
					'id'    => 'b',
					'what'  => 'voice',
					'until' => time() + 60,
				),
				999          => array(
					'id'    => 'c',
					'what'  => 'loud',
					'until' => time() + 60,
				),
			),
			false
		);
		self::assertSame(
			array(
				'id'      => 'a',
				'what'    => 'voice',
				'chime'   => Settings::CHIME_VOLUME_DEFAULT,
				'content' => Settings::CONTENT_VOLUME_DEFAULT,
			),
			SoundTest::current( $this->panel, time() )
		);
		self::assertSame( array( $this->panel ), array_keys( SoundTest::live( time() ) ) );
	}

	public function test_the_board_carries_the_command_and_the_tag_follows_it(): void {
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['sound_test'] );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		self::assertSame( 304, $this->poll( $etag )->get_status() );
		self::assertTrue( SoundTest::send( $this->panel, 'emergency', 90, 70, time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'A test changes the tag.' );
		self::assertSame( 'emergency', $moved->get_data()['sound_test']['what'] );
	}

	public function test_the_rest_route_sends_it_for_a_manager_only(): void {
		$sent = $this->post(
			$this->panel,
			array(
				'what'    => 'chime',
				'chime'   => 70,
				'content' => 40,
			)
		);
		self::assertSame( 202, $sent->get_status() );
		self::assertSame( 'no-store', $sent->get_headers()['Cache-Control'] );
		self::assertSame( 70, SoundTest::current( $this->panel, time() )['chime'] ?? 0 );

		$refused = $this->post(
			$this->panel,
			array(
				'what'    => 'chime',
				'chime'   => 70,
				'content' => 70,
			)
		);
		self::assertSame( 400, $refused->get_status(), 'The content above the chime minus the gap.' );
		self::assertSame(
			400,
			$this->post(
				$this->panel,
				array(
					'what'    => 'loud',
					'chime'   => 70,
					'content' => 40,
				)
			)->get_status()
		);
		self::assertSame(
			404,
			$this->post(
				999999,
				array(
					'what'    => 'voice',
					'chime'   => 90,
					'content' => 70,
				)
			)->get_status()
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame(
			403,
			$this->post(
				$this->panel,
				array(
					'what'    => 'voice',
					'chime'   => 90,
					'content' => 70,
				)
			)->get_status()
		);
	}

	public function test_the_sound_card_lists_the_active_panels_for_whoever_manages_devices(): void {
		[ $gone ] = $this->pair( Devices::KIND_PANEL, 'Gone' );
		self::assertTrue( Pairing::revoke( $gone, get_current_user_id(), time() ) );
		$this->pair( Devices::KIND_ISSUER, 'Totem' );
		$groups = SettingsPage::soundPanels();
		self::assertSame(
			array(
				array(
					'location' => 'Reception',
					'panels'   => array( $this->panel => 'Hall' ),
				),
			),
			$groups
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => SettingsPage::TAB_PANELS,
		);
		ob_start();
		SettingsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-wc-sound-target', $html );
		self::assertStringContainsString( '<option value="' . $this->panel . '">Hall</option>', $html );
		foreach ( SoundTest::KINDS as $what ) {
			self::assertStringContainsString( 'data-wc-sound-test="' . $what . '"', $html, $what );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( array(), SettingsPage::soundPanels(), 'Without managing devices, the tests play on this computer.' );
	}
}
