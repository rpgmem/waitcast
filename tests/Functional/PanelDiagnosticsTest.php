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
use WaitCast\Panel\Diagnostics;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The diagnostic card shown on a panel on demand (#292): who may show it,
 * for how long, what the board and its tag carry, and the Devices screen's
 * commands.
 *
 * @covers \WaitCast\Panel\Diagnostics
 * @covers \WaitCast\Admin\DevicesPage
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 */
final class PanelDiagnosticsTest extends WP_UnitTestCase {

	private int $location;

	private int $panel;

	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( Diagnostics::OPTION );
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

	public function test_a_card_shows_for_its_minutes_and_hides_on_demand(): void {
		$now = time();
		self::assertTrue( Diagnostics::show( $this->panel, 3, $now ) );
		$card = Diagnostics::current( $this->panel, $now + 60 );
		self::assertIsArray( $card );
		self::assertSame( 3 * MINUTE_IN_SECONDS - 60, $card['seconds'] );
		self::assertNull( Diagnostics::current( $this->panel, $now + 3 * MINUTE_IN_SECONDS ), 'It leaves at its end.' );
		self::assertSame( get_current_user_id(), get_option( Diagnostics::OPTION )[ $this->panel ]['sent_by'] );
		self::assertFalse( wp_load_alloptions()[ Diagnostics::OPTION ] ?? false, 'The option is not autoloaded.' );

		$id = Diagnostics::current( $this->panel, $now )['id'] ?? '';
		self::assertTrue( Diagnostics::show( $this->panel, 1, $now ) );
		self::assertNotSame( $id, Diagnostics::current( $this->panel, $now )['id'] ?? '', 'Showing again is a new card.' );

		self::assertTrue( Diagnostics::hide( $this->panel, $now ) );
		self::assertNull( Diagnostics::current( $this->panel, $now ) );
		self::assertFalse( Diagnostics::hide( $this->panel, $now ), 'Nothing left to hide.' );
	}

	public function test_the_range_the_panel_and_the_capability_are_checked_inside(): void {
		$now = time();
		foreach ( array( 0, Diagnostics::MINUTES_MAX + 1 ) as $minutes ) {
			$refused = Diagnostics::show( $this->panel, $minutes, $now );
			self::assertInstanceOf( WP_Error::class, $refused, (string) $minutes );
			self::assertSame( 'waitcast_diagnostic_minutes', $refused->get_error_code() );
		}
		self::assertTrue( Diagnostics::show( $this->panel, Diagnostics::MINUTES_MAX, $now ) );

		[ $issuer ] = $this->pair( Devices::KIND_ISSUER, 'Totem' );
		foreach ( array( $issuer, 999999 ) as $device ) {
			$refused = Diagnostics::show( $device, 3, $now );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'waitcast_diagnostic_panel', $refused->get_error_code() );
		}
		[ $gone ] = $this->pair( Devices::KIND_PANEL, 'Gone' );
		self::assertTrue( Pairing::revoke( $gone, get_current_user_id(), $now ) );
		self::assertInstanceOf( WP_Error::class, Diagnostics::show( $gone, 3, $now ), 'A revoked panel is refused.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		foreach ( array( Diagnostics::show( $this->panel, 3, $now ), Diagnostics::hide( $this->panel, $now ) ) as $refused ) {
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( 'waitcast_diagnostic_forbidden', $refused->get_error_code() );
		}
		self::assertNotNull( Diagnostics::current( $this->panel, $now ), 'A refused hide leaves the card.' );
	}

	public function test_an_entry_out_of_shape_is_ignored(): void {
		update_option(
			Diagnostics::OPTION,
			array(
				$this->panel => array( 'id' => 5 ),
				'x'          => array(
					'id'    => 'a',
					'until' => time() + 60,
				),
			),
			false
		);
		self::assertNull( Diagnostics::current( $this->panel, time() ) );
		self::assertSame( array(), Diagnostics::live( time() ) );
	}

	public function test_the_board_carries_the_card_and_the_tag_follows_it(): void {
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['diagnostic'] );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		self::assertSame( 304, $this->poll( $etag )->get_status() );
		self::assertTrue( Diagnostics::show( $this->panel, 3, time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'Showing the card changes the tag.' );
		self::assertGreaterThan( 0, $moved->get_data()['diagnostic']['seconds'] );
		self::assertSame( array( 'id', 'seconds' ), array_keys( $moved->get_data()['diagnostic'] ), 'Nothing but its id and time.' );

		$etag = (string) $moved->get_headers()['ETag'];
		Diagnostics::hide( $this->panel, time() );
		self::assertSame( 200, $this->poll( $etag )->get_status(), 'Hiding it changes the tag.' );
	}

	public function test_the_screen_shows_and_hides_from_the_panel_page_only(): void {
		$before   = time();
		$redirect = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'diagnostic',
				'device'          => (string) $this->panel,
				'minutes'         => '5',
			)
		);
		self::assertStringContainsString( 'done=diagnostic_shown', $redirect );
		self::assertStringNotContainsString( 'panel=', $redirect );
		// The page reads the clock itself, so the card ends five minutes after a second within the call.
		$after = time();
		$until = $after + ( Diagnostics::current( $this->panel, $after )['seconds'] ?? 0 );
		self::assertGreaterThanOrEqual( $before + 5 * MINUTE_IN_SECONDS, $until );
		self::assertLessThanOrEqual( $after + 5 * MINUTE_IN_SECONDS, $until );

		$html = $this->render( array( 'done' => 'diagnostic_shown' ) );
		self::assertStringNotContainsString( 'Hide diagnostics', $html, 'The device list no longer carries it (#566).' );
		self::assertStringContainsString( esc_html( DevicesPage::diagnosticNotice( 'diagnostic_shown' ) ), $html );

		$panel = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'form="waitcast-panel-diagnostic"', $panel );
		self::assertStringContainsString( 'Hide diagnostics', $panel );

		$back = (string) DevicesPage::process(
			array(
				'waitcast_action' => 'diagnostic',
				'device'          => (string) $this->panel,
				'hide'            => '1',
				'back'            => 'panel',
			)
		);
		self::assertStringContainsString( 'done=diagnostic_hidden', $back );
		self::assertStringContainsString( 'panel=' . $this->panel, $back );
		self::assertNull( Diagnostics::current( $this->panel, time() ) );

		$panel = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'Show diagnostics', $panel );
		self::assertStringContainsString( 'name="minutes"', $panel );
		self::assertStringNotContainsString( 'Show diagnostics', $this->render() );
		self::assertStringNotContainsString( 'value="diagnostic"', $this->render() );
		self::assertSame( '', DevicesPage::diagnosticNotice( 'other' ) );
	}

	public function test_a_refused_command_says_why_and_needs_the_capability_and_nonce(): void {
		self::assertNull(
			DevicesPage::process(
				array(
					'waitcast_action' => 'diagnostic',
					'device'          => (string) $this->panel,
					'minutes'         => '30',
				)
			)
		);
		self::assertNull( Diagnostics::current( $this->panel, time() ) );
		self::assertStringContainsString( 'The diagnostics show for 1 to 10 minutes.', $this->render() );

		$this->resetPage();
		$_REQUEST = array();
		try {
			DevicesPage::process(
				array(
					'waitcast_action' => 'diagnostic',
					'device'          => (string) $this->panel,
				)
			);
			self::fail( 'A post without its nonce goes no further.' );
		} catch ( \WPDieException $e ) {
			self::assertNull( Diagnostics::current( $this->panel, time() ) );
		}
	}
}
