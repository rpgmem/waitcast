<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\IssuerSettings;
use WaitCast\Admin\LocationsPage;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\DeviceHealth;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\Page as FollowPage;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\PaperHeader;
use WaitCast\Issuer\PaperNotes;
use WaitCast\Issuer\PrinterProfiles;
use WaitCast\Issuer\Printing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Printing on an issuer (#599): its settings, the setup code that opens its
 * printer panel, what its state carries, its printer's health and the
 * location's paper header.
 *
 * @covers \WaitCast\Issuer\Printing
 * @covers \WaitCast\Issuer\PaperHeader
 * @covers \WaitCast\Issuer\PaperNotes
 * @covers \WaitCast\Issuer\PrinterProfiles
 * @covers \WaitCast\Model\Devices
 * @covers \WaitCast\Devices\DeviceHealth
 * @covers \WaitCast\Rest\IssuerController
 * @covers \WaitCast\Admin\IssuerSettings
 * @covers \WaitCast\Admin\DevicesPage
 */
final class IssuerPrintingTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception of the Central Unit of Education' ) );
		$_GET           = array();
		unset( $_REQUEST['_wpnonce'] );
	}

	/**
	 * A paired device's token.
	 *
	 * @param string $kind The kind.
	 */
	private function token( string $kind = Devices::KIND_ISSUER ): string {
		$pairing = Pairing::create( $kind, $this->location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return $claim['token'];
	}

	private function deviceId( string $token ): int {
		$device = DeviceAuth::authenticate( $token, time() );
		self::assertIsArray( $device );
		return (int) $device['device']['id'];
	}

	/**
	 * Post a setup code as the issuer.
	 *
	 * @param string $token The device's token.
	 * @param string $code  What was typed.
	 */
	private function claim( string $token, string $code ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/issuer/printer/setup' );
		$request->set_param( 'code', $code );
		$request->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A wrong code of the right shape.
	 *
	 * @param string $right The right code.
	 */
	private static function wrong( string $right ): string {
		return '000000' === $right ? '111111' : '000000';
	}

	public function test_an_issuer_prints_nothing_until_it_is_turned_on(): void {
		$id     = $this->deviceId( $this->token() );
		$device = (array) Devices::find( $id );
		self::assertSame(
			array(
				'print'      => false,
				'connection' => 'usb',
				'width'      => 80,
				'codepage'   => 'cp860',
				'qr'              => 'image',
				'qr_size'         => 'large',
				'columns'         => 0,
				'codepage_number' => null,
				'profile'         => 'generic',
			),
			Printing::of( $device ),
			'off, over USB, on 80 mm paper by default'
		);
		$state = Issuer::state( $device, time() );
		self::assertFalse( $state['printing']['print'] );
		self::assertNull( $state['printing']['setup_until'] );
	}

	public function test_saving_keeps_the_other_settings_and_refuses_what_is_not_offered(): void {
		$id = $this->deviceId( $this->token() );
		Devices::update( $id, array( 'settings' => '{"camera":"user"}' ) );

		self::assertTrue( Printing::save( $id, true, 'bluetooth', 58, 'cp860' ) );
		$device = (array) Devices::find( $id );
		self::assertSame(
			array(
				'print'      => true,
				'connection' => 'bluetooth',
				'width'      => 58,
				'codepage'   => 'cp860',
				'qr'              => 'image',
				'qr_size'         => 'medium',
				'columns'         => 0,
				'codepage_number' => null,
				'profile'         => 'generic',
			),
			Printing::of( $device )
		);
		self::assertStringContainsString( '"camera":"user"', (string) $device['settings'] );

		self::assertInstanceOf( WP_Error::class, Printing::save( $id, true, 'serial', 80, 'cp860' ) );
		self::assertInstanceOf( WP_Error::class, Printing::save( $id, true, 'usb', 72, 'cp860' ) );
		self::assertInstanceOf( WP_Error::class, Printing::save( $id, true, 'usb', 80, 'cp437' ) );
		self::assertSame( 58, Printing::of( (array) Devices::find( $id ) )['width'], 'a refusal writes nothing' );

		$panel = $this->deviceId( $this->token( Devices::KIND_PANEL ) );
		self::assertSame( 'waitcast_not_issuer', ( Printing::save( $panel, true, 'usb', 80, 'cp860' ) )->get_error_code() ?? '' );
		self::assertInstanceOf( WP_Error::class, Printing::setup( $panel, time() ) );
	}

	public function test_a_stored_value_out_of_shape_reads_as_its_default(): void {
		$id = $this->deviceId( $this->token() );
		Devices::update( $id, array( 'settings' => '{"print":"yes","print_connection":"serial","print_width":72,"print_codepage":"cp437","print_qr":"svg","print_qr_size":"huge","print_columns":40,"print_codepage_number":256}' ) );
		self::assertSame(
			array(
				'print'      => false,
				'connection' => 'usb',
				'width'      => 80,
				'codepage'   => 'cp860',
				'qr'              => 'image',
				'qr_size'         => 'large',
				'columns'         => 0,
				'codepage_number' => null,
				'profile'         => 'generic',
			),
			Printing::of( (array) Devices::find( $id ) )
		);
	}

	public function test_a_setup_code_opens_the_panel_once_and_marks_the_signal(): void {
		$token = $this->token();
		$id    = $this->deviceId( $token );
		Signal::flush();
		$file = Signal::path() . '/' . Signal::name( $this->location ) . '.txt';
		if ( file_exists( $file ) ) {
			unlink( $file );
		}

		$now  = time();
		$made = Printing::setup( $id, $now );
		self::assertIsArray( $made );
		self::assertMatchesRegularExpression( '/^\d{6}$/', $made['code'] );
		self::assertSame( $now + Printing::CODE_TTL, $made['until'] );
		Signal::flush();
		self::assertFileExists( $file, 'making a code tells the issuer to ask for it' );

		$device = (array) Devices::find( $id );
		self::assertStringNotContainsString( $made['code'], (string) $device['settings'], 'only a hash is kept' );
		self::assertSame( $made['until'], Issuer::state( $device, $now )['printing']['setup_until'] );

		$answer = $this->claim( $token, $made['code'] );
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( array( 'ok' => true ), $answer->get_data() );
		self::assertNull( Issuer::state( (array) Devices::find( $id ), $now )['printing']['setup_until'] );

		$again = $this->claim( $token, $made['code'] );
		self::assertSame( 403, $again->get_status(), 'spent once; 403, never 401, so the device keeps its token' );
		self::assertSame( 'waitcast_print_no_code', $again->get_data()['code'] );
	}

	public function test_a_new_code_replaces_the_waiting_one(): void {
		$token = $this->token();
		$id    = $this->deviceId( $token );
		$first = Printing::setup( $id, time() );
		$next  = Printing::setup( $id, time() );
		self::assertIsArray( $first );
		self::assertIsArray( $next );
		if ( $first['code'] !== $next['code'] ) {
			self::assertSame( 'waitcast_print_wrong', $this->claim( $token, $first['code'] )->get_data()['code'] );
		}
		self::assertSame( 200, $this->claim( $token, $next['code'] )->get_status() );
	}

	public function test_wrong_codes_count_and_the_last_try_spends_the_code(): void {
		$token = $this->token();
		$id    = $this->deviceId( $token );
		$made  = Printing::setup( $id, time() );
		self::assertIsArray( $made );
		$wrong = self::wrong( $made['code'] );

		for ( $try = 2; $try < Printing::MAX_TRIES; $try++ ) {
			$answer = $this->claim( $token, $wrong );
			self::assertSame( 403, $answer->get_status() );
			self::assertSame( 'waitcast_print_wrong', $answer->get_data()['code'], 'try ' . $try );
		}
		self::assertSame( 'waitcast_print_wrong', $this->claim( $token, 'abc' )->get_data()['code'], 'a code out of shape counts too' );
		self::assertSame( 'waitcast_print_locked', $this->claim( $token, $wrong )->get_data()['code'] );
		self::assertNull( Printing::until( (array) Devices::find( $id ), time() ), 'the last try spent it' );
		self::assertSame( 'waitcast_print_no_code', $this->claim( $token, $made['code'] )->get_data()['code'], 'even the right code is refused after' );
	}

	public function test_the_lock_comes_at_the_last_allowed_try(): void {
		$id   = $this->deviceId( $this->token() );
		$made = Printing::setup( $id, time() );
		self::assertIsArray( $made );
		$wrong = self::wrong( $made['code'] );
		for ( $try = 1; $try < Printing::MAX_TRIES; $try++ ) {
			Printing::claim( $id, $wrong, time() );
		}
		$last = Printing::claim( $id, $wrong, time() );
		self::assertInstanceOf( WP_Error::class, $last );
		self::assertSame( 'waitcast_print_locked', $last->get_error_code() );
	}

	public function test_a_code_ends_when_its_time_does(): void {
		$id   = $this->deviceId( $this->token() );
		$now  = time();
		$made = Printing::setup( $id, $now );
		self::assertIsArray( $made );
		$device = (array) Devices::find( $id );
		self::assertSame( $made['until'], Printing::until( $device, $made['until'] - 1 ) );
		self::assertNull( Printing::until( $device, $made['until'] ) );
		$late = Printing::claim( $id, $made['code'], $made['until'] );
		self::assertInstanceOf( WP_Error::class, $late );
		self::assertSame( 'waitcast_print_no_code', $late->get_error_code() );
	}

	public function test_settings_change_only_when_they_are_still_what_was_read(): void {
		$id     = $this->deviceId( $this->token() );
		$before = (array) Devices::find( $id );
		self::assertNull( $before['settings'] );
		self::assertTrue( Devices::swapSettings( $id, null, '{"a":1}' ) );
		self::assertFalse( Devices::swapSettings( $id, null, '{"a":2}' ), 'another request wrote first' );
		self::assertFalse( Devices::swapSettings( $id, '{"a":2}', '{"a":3}' ) );
		self::assertTrue( Devices::swapSettings( $id, '{"a":1}', '{"a":3}' ) );
		self::assertSame( '{"a":3}', ( (array) Devices::find( $id ) )['settings'] );
		self::assertFalse( Devices::swapSettings( $id, '{"a":3}', str_repeat( 'x', 2001 ) ), 'never more than the column holds' );
	}

	public function test_a_code_typed_after_the_settings_moved_is_refused_without_spending_it(): void {
		$id   = $this->deviceId( $this->token() );
		$made = Printing::setup( $id, time() );
		self::assertIsArray( $made );
		add_filter(
			'query',
			$move = static function ( string $sql ) use ( $id ): string {
				if ( str_contains( $sql, 'SET settings = ' ) && str_contains( $sql, 'CAST(settings AS BINARY)' ) ) {
					global $wpdb;
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings = CONCAT(settings, %s) WHERE id = %d', $wpdb->prefix . 'waitcast_devices', ' ', $id ) );
				}
				return $sql;
			}
		);
		$claimed = Printing::claim( $id, $made['code'], time() );
		remove_filter( 'query', $move );
		self::assertInstanceOf( WP_Error::class, $claimed );
		self::assertSame( 'waitcast_print_busy', $claimed->get_error_code() );
	}

	public function test_the_paper_header_fits_both_papers_and_falls_back_to_the_name(): void {
		self::assertSame( "SME\nUnidade Centro", PaperHeader::normalize( "  SME  \r\n\n Unidade   Centro \n" ) );
		self::assertTrue( PaperHeader::fits( '' ) );
		self::assertTrue( PaperHeader::fits( implode( "\n", array_fill( 0, PaperHeader::LINES, str_repeat( 'é', PaperHeader::WIDTH ) ) ) ), 'counted in characters, not bytes' );
		self::assertFalse( PaperHeader::fits( str_repeat( 'a', PaperHeader::WIDTH + 1 ) ) );
		self::assertFalse( PaperHeader::fits( implode( "\n", array_fill( 0, PaperHeader::LINES + 1, 'a' ) ) ) );

		$location = (array) Locations::find( $this->location );
		self::assertSame( array( 'Reception of the Central Unit of' ), PaperHeader::lines( $location ), 'empty prints the name, cut to a line' );
		self::assertSame( array(), PaperHeader::lines( null ) );

		self::assertTrue( Locations::update( $this->location, array( 'paper_header' => "SME\nUnidade Centro" ) ) );
		self::assertSame( array( 'SME', 'Unidade Centro' ), PaperHeader::lines( (array) Locations::find( $this->location ) ) );

		foreach ( array( str_repeat( 'a', PaperHeader::WIDTH + 1 ), "a\nb\nc\nd", "SME\n\nCentro" ) as $bad ) {
			$refused = Locations::update( $this->location, array( 'paper_header' => $bad ) );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( array( 'status' => 400, 'column' => 'paper_header' ), $refused->get_error_data() );
		}
		self::assertSame( "SME\nUnidade Centro", ( (array) Locations::find( $this->location ) )['paper_header'] );

		$id = $this->deviceId( $this->token() );
		self::assertSame( array( 'SME', 'Unidade Centro' ), Issuer::state( (array) Devices::find( $id ), time() )['printing']['header'] );
	}

	public function test_the_general_tab_saves_the_paper_header_and_says_why_it_refuses_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post                 = fn( string $header ): array => array(
			'waitcast_action' => 'save_general',
			'location'        => (string) $this->location,
			'name'            => 'Reception',
			'active'          => '1',
			'paper_header'    => $header,
		);

		self::assertIsString( LocationsPage::process( $post( "  <b>SME</b>\r\n\r\nUnidade Centro  " ) ) );
		self::assertSame( "SME\nUnidade Centro", ( (array) Locations::find( $this->location ) )['paper_header'], 'tags, blank lines and outer spaces are dropped' );

		self::assertNull( LocationsPage::process( $post( str_repeat( 'a', PaperHeader::WIDTH + 1 ) ) ) );
		self::assertSame( "SME\nUnidade Centro", ( (array) Locations::find( $this->location ) )['paper_header'], 'a refusal writes nothing' );

		$_GET = array(
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_GENERAL,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Write the paper header in up to 3 lines of up to 32 characters.', $html );
		self::assertStringContainsString( 'name="paper_header"', $html );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_the_two_lines_under_the_qr_print_the_defaults_until_the_location_writes_them(): void {
		$defaults = array(
			'follow' => 'Follow your ticket with the QR code above.',
			'panel'  => 'Wait for your call on the panel.',
		);
		self::assertSame( $defaults, PaperNotes::of( null ) );
		self::assertSame( $defaults, PaperNotes::of( (array) Locations::find( $this->location ) ), 'empty prints the default' );

		self::assertTrue( Locations::update( $this->location, array( 'paper_panel_note' => 'Painel no térreo, ao lado da entrada.' ) ) );
		self::assertSame( array( 'follow' => $defaults['follow'], 'panel' => 'Painel no térreo, ao lado da entrada.' ), PaperNotes::of( (array) Locations::find( $this->location ) ) );

		self::assertTrue( Locations::update( $this->location, array( 'paper_follow_note' => "  Siga\n pelo   QR " ) ) );
		self::assertSame( 'Siga pelo QR', ( (array) Locations::find( $this->location ) )['paper_follow_note'], 'one line, its spaces collapsed' );
		self::assertTrue( Locations::update( $this->location, array( 'paper_follow_note' => str_repeat( 'é', PaperNotes::MAX ) ) ), 'counted in characters, not bytes' );
		self::assertTrue( Locations::update( $this->location, array( 'paper_follow_note' => '' ) ) );
		foreach ( PaperNotes::COLUMNS as $column ) {
			$refused = Locations::update( $this->location, array( $column => str_repeat( 'a', PaperNotes::MAX + 1 ) ) );
			self::assertInstanceOf( WP_Error::class, $refused );
			self::assertSame( array( 'status' => 400, 'column' => $column ), $refused->get_error_data() );
		}

		$id = $this->deviceId( $this->token() );
		self::assertSame( array( 'follow' => $defaults['follow'], 'panel' => 'Painel no térreo, ao lado da entrada.' ), Issuer::state( (array) Devices::find( $id ), time() )['printing']['notes'] );
	}

	public function test_the_general_tab_saves_the_two_lines_and_says_why_it_refuses_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post                 = fn( string $follow, string $panel ): array => array(
			'waitcast_action'   => 'save_general',
			'location'          => (string) $this->location,
			'name'              => 'Reception',
			'active'            => '1',
			'paper_follow_note' => $follow,
			'paper_panel_note'  => $panel,
		);

		self::assertIsString( LocationsPage::process( $post( '  <b>Siga</b>   pelo QR ', 'Painel na sala 3' ) ) );
		$row = (array) Locations::find( $this->location );
		self::assertSame( array( 'Siga pelo QR', 'Painel na sala 3' ), array( $row['paper_follow_note'], $row['paper_panel_note'] ), 'tags and extra spaces are dropped' );

		self::assertNull( LocationsPage::process( $post( 'Siga pelo QR', str_repeat( 'a', PaperNotes::MAX + 1 ) ) ) );
		self::assertSame( 'Painel na sala 3', ( (array) Locations::find( $this->location ) )['paper_panel_note'], 'a refusal writes nothing' );

		$_GET = array(
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_GENERAL,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Write the line in up to 64 characters.', $html );
		self::assertStringContainsString( 'id="waitcast-location-paper-panel-note-error"', $html );
		self::assertStringContainsString( 'name="paper_follow_note" value="Siga pelo QR"', $html );
		self::assertStringContainsString( 'placeholder="Wait for your call on the panel."', $html );

		self::assertIsString( LocationsPage::process( $post( '', '' ) ) );
		self::assertSame( array( 'follow' => 'Follow your ticket with the QR code above.', 'panel' => 'Wait for your call on the panel.' ), PaperNotes::of( (array) Locations::find( $this->location ) ), 'cleared, the defaults print again' );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_the_printer_s_health_warns_only_of_what_stops_printing(): void {
		$id     = $this->deviceId( $this->token() );
		$now    = time();
		$device = (array) Devices::find( $id );

		$health = DeviceHealth::report( $device, array( 'printer' => 'ready', 'printed_ago' => 125 ), $now );
		self::assertSame( 'ready', $health['printer'] );
		self::assertSame( intdiv( $now - 125, MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS, $health['printed_at'] );
		self::assertNotContains( DeviceHealth::WARN_PRINTER_PAPER, DeviceHealth::describe( (array) Devices::find( $id ), $now )['warnings'] );

		$health = DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => 'no_paper' ), $now + 60 );
		self::assertSame( intdiv( $now - 125, MINUTE_IN_SECONDS ) * MINUTE_IN_SECONDS, $health['printed_at'], 'kept until it prints again' );
		self::assertContains( DeviceHealth::WARN_PRINTER_PAPER, DeviceHealth::describe( (array) Devices::find( $id ), $now + 60 )['warnings'] );

		DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => 'disconnected' ), $now + 120 );
		$warnings = DeviceHealth::describe( (array) Devices::find( $id ), $now + 120 )['warnings'];
		self::assertContains( DeviceHealth::WARN_PRINTER_GONE, $warnings );
		self::assertNotContains( DeviceHealth::WARN_PRINTER_PAPER, $warnings );

		foreach ( array( 'none', 'smoking', null ) as $state ) {
			DeviceHealth::report( (array) Devices::find( $id ), array( 'printer' => $state ), $now + 180 );
			$described = DeviceHealth::describe( (array) Devices::find( $id ), $now + 180 );
			self::assertSame( array(), array_intersect( array( DeviceHealth::WARN_PRINTER_PAPER, DeviceHealth::WARN_PRINTER_GONE ), $described['warnings'] ) );
		}
		self::assertNull( DeviceHealth::clean( array( 'printer' => 'smoking' ) )['printer'] );

		$panel = $this->deviceId( $this->token( Devices::KIND_PANEL ) );
		DeviceHealth::report( (array) Devices::find( $panel ), array( 'printer' => 'no_paper' ), $now );
		self::assertNotContains( DeviceHealth::WARN_PRINTER_PAPER, DeviceHealth::describe( (array) Devices::find( $panel ), $now )['warnings'], 'only an issuer prints' );
	}

	public function test_the_devices_list_names_the_printer_of_an_issuer_that_prints(): void {
		$id     = $this->deviceId( $this->token() );
		$device = (array) Devices::find( $id );
		self::assertSame( '', DevicesPage::printer( $device, array() ), 'nothing while printing is off' );

		Printing::save( $id, true, 'usb', 80, 'cp860' );
		$device = (array) Devices::find( $id );
		self::assertSame( 'No printer connected', DevicesPage::printer( $device, array() ) );
		self::assertSame( 'No printer connected', DevicesPage::printer( $device, array( 'printer' => 'none' ) ) );
		self::assertSame( 'Printer ready', DevicesPage::printer( $device, array( 'printer' => 'ready' ) ) );
		self::assertStringStartsWith( 'Printer ready, last print at ', DevicesPage::printer( $device, array( 'printer' => 'ready', 'printed_at' => time() ) ) );
		self::assertSame( '', DevicesPage::printer( $device, array( 'printer' => 'no_paper' ) ), 'a warning says that one' );
		self::assertSame( '', DevicesPage::printer( $device, array( 'printer' => 'disconnected' ) ) );

		$panel = $this->deviceId( $this->token( Devices::KIND_PANEL ) );
		Devices::update( $panel, array( 'settings' => '{"print":true}' ) );
		self::assertSame( '', DevicesPage::printer( (array) Devices::find( $panel ), array() ), 'only an issuer prints, whatever its settings say' );

		self::assertStringContainsString( 'out of paper', DevicesPage::warning( DeviceHealth::WARN_PRINTER_PAPER ) );
		self::assertStringContainsString( 'disconnected', DevicesPage::warning( DeviceHealth::WARN_PRINTER_GONE ) );

		$rows = DevicesPage::devices( 0, DevicesPage::locationNames(), time() );
		$row  = array_values( array_filter( $rows, static fn( array $row ): bool => $id === $row['id'] ) )[0];
		self::assertSame( 'No printer connected', $row['printer'] );
	}

	public function test_the_local_bridge_is_a_connection_and_its_download_is_this_release_s(): void {
		$id = $this->deviceId( $this->token() );
		self::assertTrue( Printing::save( $id, true, 'bridge', 80, 'cp860' ) );
		self::assertSame( 'bridge', Printing::of( (array) Devices::find( $id ) )['connection'] );
		self::assertSame( 'bridge', Issuer::state( (array) Devices::find( $id ), time() )['printing']['connection'] );

		$version = \WaitCast\Plugin::VERSION;
		$base    = 'https://github.com/rpgmem/waitcast/releases/download/v' . $version . '/';
		self::assertSame(
			array(
				'windows'   => $base . 'waitcast-bridge-' . $version . '-windows-amd64.exe',
				'linux'     => $base . 'waitcast-bridge-' . $version . '-linux-amd64',
				'checksums' => $base . 'waitcast-bridge-' . $version . '.sha256',
			),
			Printing::bridgeDownloads(),
			'the bridge of the running version, never releases/latest'
		);
		// The names bin/build-bridge.sh gives the release assets.
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/bin/build-bridge.sh' );
		foreach ( Printing::BRIDGE_ASSETS as $asset ) {
			self::assertStringContainsString( str_replace( '%s', '$version', $asset ), $script );
		}
	}

	public function test_the_bridge_s_health_raises_one_warning_per_cause_only_while_printing_through_it(): void {
		$id  = $this->deviceId( $this->token() );
		$now = time();
		Printing::save( $id, true, 'bridge', 80, 'cp860' );
		$warnings = function ( array $report ) use ( $id, $now ): array {
			DeviceHealth::report( (array) Devices::find( $id ), $report, $now );
			return array_values(
				array_intersect(
					DeviceHealth::describe( (array) Devices::find( $id ), $now )['warnings'],
					array( DeviceHealth::WARN_BRIDGE_MISSING, DeviceHealth::WARN_BRIDGE_NO_PRINTER, DeviceHealth::WARN_BRIDGE_OUTDATED, DeviceHealth::WARN_PRINTER_GONE, DeviceHealth::WARN_PRINTER_PAPER )
				)
			);
		};

		self::assertSame( array(), $warnings( array( 'printer' => 'ready', 'bridge' => 'found', 'bridge_version' => '1.9.0' ) ) );
		self::assertSame( array( DeviceHealth::WARN_BRIDGE_NO_PRINTER ), $warnings( array( 'printer' => 'none', 'bridge' => 'found' ) ) );
		self::assertSame( array( DeviceHealth::WARN_BRIDGE_MISSING ), $warnings( array( 'printer' => 'none', 'bridge' => 'missing' ) ) );
		self::assertSame( array( DeviceHealth::WARN_BRIDGE_MISSING ), $warnings( array( 'printer' => 'disconnected', 'bridge' => 'missing' ) ), 'a bridge gone loses its printer too: one warning' );
		self::assertSame( array( DeviceHealth::WARN_BRIDGE_OUTDATED ), $warnings( array( 'printer' => 'none', 'bridge' => 'outdated', 'bridge_version' => '0.9.0' ) ) );
		self::assertSame( array( DeviceHealth::WARN_PRINTER_GONE ), $warnings( array( 'printer' => 'disconnected', 'bridge' => 'found' ) ), 'the printer offline behind a bridge that answers' );
		self::assertSame( array( DeviceHealth::WARN_PRINTER_PAPER ), $warnings( array( 'printer' => 'no_paper', 'bridge' => 'found' ) ) );
		self::assertSame( array(), $warnings( array( 'printer' => 'none' ) ), 'nothing before the issuer looked for the bridge' );

		Printing::save( $id, true, 'usb', 80, 'cp860' );
		self::assertSame( array(), $warnings( array( 'printer' => 'ready', 'bridge' => 'missing' ) ), 'an older report of the bridge says nothing once the issuer prints by USB' );
		Printing::save( $id, false, 'bridge', 80, 'cp860' );
		self::assertSame( array(), $warnings( array( 'printer' => 'none', 'bridge' => 'missing' ) ), 'nothing while printing is off' );
	}

	public function test_the_bridge_s_fields_are_kept_only_in_their_shape(): void {
		$clean = DeviceHealth::clean(
			array(
				'bridge'         => 'found',
				'bridge_version' => '1.9.0-rc.1+abc',
				'printer_name'   => "  EPSON TM-T20X\nReceipt\x07  ",
			)
		);
		self::assertSame( 'found', $clean['bridge'] );
		self::assertSame( '1.9.0-rc.1+abc', $clean['bridge_version'] );
		self::assertSame( 'EPSON TM-T20X Receipt', $clean['printer_name'] );

		$odd = DeviceHealth::clean(
			array(
				'bridge'         => 'lost',
				'bridge_version' => '<script>',
				'printer_name'   => str_repeat( 'x', 200 ),
			)
		);
		self::assertNull( $odd['bridge'] );
		self::assertNull( $odd['bridge_version'] );
		self::assertSame( DeviceHealth::PRINTER_NAME_MAX, mb_strlen( (string) $odd['printer_name'] ) );
		self::assertNull( DeviceHealth::clean( array( 'printer_name' => " \t " ) )['printer_name'] );
		self::assertNull( DeviceHealth::clean( array( 'printer_name' => 42 ) )['printer_name'] );
		self::assertNull( DeviceHealth::clean( array( 'bridge_version' => str_repeat( '1', 33 ) ) )['bridge_version'] );
		self::assertSame( 0x04B8, DeviceHealth::clean( array( 'printer_vendor' => 0x04B8 ) )['printer_vendor'] );
		self::assertSame( array( 0, 0xFFFF ), array( DeviceHealth::clean( array( 'printer_vendor' => 0 ) )['printer_vendor'], DeviceHealth::clean( array( 'printer_vendor' => 0xFFFF ) )['printer_vendor'] ) );
		foreach ( array( -1, 0x10000, '1208', 4.5, null ) as $wrong ) {
			self::assertNull( DeviceHealth::clean( array( 'printer_vendor' => $wrong ) )['printer_vendor'], (string) wp_json_encode( $wrong ) );
		}
	}

	public function test_the_devices_list_names_the_bridge_s_printer_and_says_what_the_bridge_needs(): void {
		$id = $this->deviceId( $this->token() );
		Printing::save( $id, true, 'bridge', 80, 'cp860' );
		$device = (array) Devices::find( $id );

		self::assertSame( 'Printer ready · EPSON TM-T20X Receipt · Bridge 1.9.0', DevicesPage::printer( $device, array( 'printer' => 'ready', 'printer_name' => 'EPSON TM-T20X Receipt', 'bridge' => 'found', 'bridge_version' => '1.9.0' ) ) );
		self::assertSame( 'Printer ready · Bridge 1.9.0', DevicesPage::printer( $device, array( 'printer' => 'ready', 'printer_name' => '', 'bridge' => 'found', 'bridge_version' => '1.9.0' ) ) );
		self::assertSame( '', DevicesPage::printer( $device, array( 'printer' => 'none', 'bridge' => 'found' ) ), 'the warning says that one' );
		self::assertSame( '', DevicesPage::printer( $device, array( 'printer' => 'none', 'bridge' => 'missing' ) ) );

		Printing::save( $id, true, 'usb', 80, 'cp860' );
		self::assertSame( 'Printer ready · TM-T20X', DevicesPage::printer( (array) Devices::find( $id ), array( 'printer' => 'ready', 'printer_name' => 'TM-T20X', 'bridge_version' => '1.9.0' ) ), 'no bridge for a USB printer' );

		self::assertStringStartsWith( 'Bridge not found', DevicesPage::warning( DeviceHealth::WARN_BRIDGE_MISSING ) );
		self::assertStringStartsWith( 'Bridge without a printer', DevicesPage::warning( DeviceHealth::WARN_BRIDGE_NO_PRINTER ) );
		self::assertStringStartsWith( 'Bridge out of date (0.9.0)', DevicesPage::warning( DeviceHealth::WARN_BRIDGE_OUTDATED, array( 'bridge_version' => '0.9.0' ) ) );
		self::assertStringStartsWith( 'Bridge out of date:', DevicesPage::warning( DeviceHealth::WARN_BRIDGE_OUTDATED ) );
	}

	public function test_the_issuer_screen_saves_printing_and_shows_a_setup_code_once(): void {
		$id = $this->deviceId( $this->token() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( array $fields ): array => array(
			'waitcast_action' => 'save_issuer',
			'device'          => (string) $id,
		) + $fields;

		self::assertIsString(
			DevicesPage::process(
				$post(
					array(
						Printing::PRINT      => '1',
						Printing::CONNECTION => 'bluetooth',
						Printing::WIDTH      => '58',
						Printing::CODEPAGE   => 'cp850',
					)
				)
			)
		);
		self::assertSame(
			array(
				'print'      => true,
				'connection' => 'bluetooth',
				'width'      => 58,
				'codepage'   => 'cp850',
				'qr'              => 'image',
				'qr_size'         => 'medium',
				'columns'         => 0,
				'codepage_number' => null,
				'profile'         => 'generic',
			),
			Printing::of( (array) Devices::find( $id ) )
		);

		self::assertNull( DevicesPage::process( $post( array( Printing::CONNECTION => 'serial' ) ) ) );
		self::assertNull( DevicesPage::process( $post( array( Printing::WIDTH => '72' ) ) ) );
		self::assertNull( DevicesPage::process( $post( array( Printing::CODEPAGE => 'cp437' ) ) ) );
		self::assertTrue( Printing::of( (array) Devices::find( $id ) )['print'], 'a refusal writes nothing' );
		$values = IssuerSettings::values( (array) Devices::find( $id ), array( Printing::WIDTH => '58' ) );
		self::assertFalse( $values['print'], 'a refused post shows what was posted' );
		self::assertSame( 58, $values['print_width'] );
		self::assertSame( 'cp850', $values['print_codepage'], 'the stored table shows when the post did not send one' );
		self::assertSame( 'cp860', IssuerSettings::values( (array) Devices::find( $id ), array( Printing::CODEPAGE => 'cp860' ) )['print_codepage'] );

		self::assertIsString( DevicesPage::process( $post( array() ) ) );
		self::assertFalse( Printing::of( (array) Devices::find( $id ) )['print'], 'an unticked switch turns it off' );
		self::assertIsString( DevicesPage::process( $post( array( Printing::PRINT => '1' ) ) ) );

		self::assertNull( DevicesPage::process( array( 'waitcast_action' => 'printer', 'device' => (string) $id ) ), 'the code is rendered, never redirected' );
		$made = IssuerSettings::madeCode();
		self::assertIsArray( $made );
		self::assertNotNull( Printing::until( (array) Devices::find( $id ), time() ) );

		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( '<strong>' . $made['code'] . '</strong>', $html );
		self::assertStringContainsString( 'value="printer"', $html );
		self::assertMatchesRegularExpression( '/id="waitcast-issuer-print"[^>]*checked/', $html, 'the screen shows what is stored, not the setup post' );

		self::assertNull( DevicesPage::process( array( 'waitcast_action' => 'printer', 'device' => '0' ) ) );
		self::assertNull( IssuerSettings::madeCode(), 'no code for what is not an issuer' );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( '<strong>' . $made['code'] . '</strong>', $html, 'shown once' );
		self::assertStringContainsString( 'This device is not an active issuer.', $html );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
	}

	public function test_the_qr_the_columns_and_the_table_number_are_saved_and_reach_the_issuer(): void {
		$id = $this->deviceId( $this->token() );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp850', 'printer', 42, 16 ) );
		$device = (array) Devices::find( $id );
		self::assertSame( array( 'printer', 42, 16 ), array( Printing::of( $device )['qr'], Printing::of( $device )['columns'], Printing::of( $device )['codepage_number'] ) );
		$state = Issuer::state( $device, time() )['printing'];
		self::assertSame( array( 'printer', 42, 16 ), array( $state['qr'], $state['columns'], $state['codepage_number'] ), 'the test print and the ticket read the same state' );

		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp850', 'image', 0, 0 ) );
		self::assertSame( 0, Printing::of( (array) Devices::find( $id ) )['codepage_number'], 'table 0 is a number, not empty' );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp850' ) );
		self::assertStringNotContainsString( Printing::CODEPAGE_NUMBER, (string) ( (array) Devices::find( $id ) )['settings'], 'no number keeps nothing' );
		self::assertNull( Printing::of( (array) Devices::find( $id ) )['codepage_number'] );

		self::assertSame( 'waitcast_print_qr', $this->code( Printing::save( $id, true, 'usb', 80, 'cp850', 'svg' ) ) );
		self::assertSame( 'waitcast_print_columns', $this->code( Printing::save( $id, true, 'usb', 80, 'cp850', 'image', 40 ) ) );
		self::assertSame( 'waitcast_print_codepage_number', $this->code( Printing::save( $id, true, 'usb', 80, 'cp850', 'image', 0, 256 ) ) );
		self::assertSame( 'waitcast_print_codepage_number', $this->code( Printing::save( $id, true, 'usb', 80, 'cp850', 'image', 0, -1 ) ) );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp850', 'image', 0, 255 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( array $fields ): array => array(
			'waitcast_action'      => 'save_issuer',
			'device'               => (string) $id,
			Printing::PRINT        => '1',
		) + $fields;
		self::assertIsString( DevicesPage::process( $post( array( Printing::QR => 'printer', Printing::COLUMNS => '32', Printing::CODEPAGE_NUMBER => ' 7 ' ) ) ) );
		$device = (array) Devices::find( $id );
		self::assertSame( array( 'printer', 32, 7 ), array( Printing::of( $device )['qr'], Printing::of( $device )['columns'], Printing::of( $device )['codepage_number'] ) );
		self::assertIsString( DevicesPage::process( $post( array( Printing::CODEPAGE_NUMBER => '' ) ) ) );
		$device = (array) Devices::find( $id );
		self::assertSame( array( 'image', 0, null ), array( Printing::of( $device )['qr'], Printing::of( $device )['columns'], Printing::of( $device )['codepage_number'] ), 'an empty number is the usual one; absent fields their defaults' );

		$_GET['issuer'] = (string) $id;
		foreach ( array( array( Printing::QR => 'svg' ), array( Printing::COLUMNS => '40' ), array( Printing::CODEPAGE_NUMBER => '256' ), array( Printing::CODEPAGE_NUMBER => '1e2' ), array( Printing::CODEPAGE_NUMBER => '-3' ) ) as $wrong ) {
			self::assertNull( DevicesPage::process( $post( $wrong ) ), (string) wp_json_encode( $wrong ) );
			ob_start();
			DevicesPage::render();
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'id="waitcast-issuer-' . array_key_first( $wrong ) . '-error"', $html, 'the field says why: ' . wp_json_encode( $wrong ) );
		}
		self::assertSame( 'image', Printing::of( (array) Devices::find( $id ) )['qr'], 'a refusal writes nothing' );

		$values = IssuerSettings::values( (array) Devices::find( $id ), array( Printing::QR => 'printer', Printing::COLUMNS => '42', Printing::CODEPAGE_NUMBER => '300' ) );
		self::assertSame( array( 'printer', 42, '300' ), array( $values['print_qr'], $values['print_columns'], $values['print_codepage_number'] ), 'a refused post shows what was posted' );
		self::assertIsString( DevicesPage::process( $post( array( Printing::QR => 'printer', Printing::COLUMNS => '48', Printing::CODEPAGE_NUMBER => '3' ) ) ) );
		$values = IssuerSettings::values( (array) Devices::find( $id ), array() );
		self::assertSame( array( 'printer', 48, '3' ), array( $values['print_qr'], $values['print_columns'], $values['print_codepage_number'] ) );

		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/name="print_qr" value="printer"\s+checked/', $html );
		self::assertMatchesRegularExpression( '/name="print_columns" value="48"\s+checked/', $html );
		self::assertMatchesRegularExpression( '/name="print_codepage_number" value="3"/', $html );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
	}

	public function test_the_qr_size_is_saved_reaches_the_issuer_and_follows_the_paper_until_chosen(): void {
		$id = $this->deviceId( $this->token() );
		self::assertSame( array( 'large', 'medium', 'small' ), Printing::QR_SIZES );

		self::assertTrue( Printing::save( $id, true, 'usb', 58, 'cp860' ) );
		$device = (array) Devices::find( $id );
		self::assertSame( 'medium', Printing::of( $device )['qr_size'], 'never chosen, 58 mm prints as it did' );
		self::assertStringNotContainsString( Printing::QR_SIZE, (string) $device['settings'], 'no size keeps nothing' );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp860' ) );
		self::assertSame( 'large', Printing::of( (array) Devices::find( $id ) )['qr_size'], 'never chosen, 80 mm prints as it did' );

		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp860', 'image', 0, null, 'generic', 'small' ) );
		$device = (array) Devices::find( $id );
		self::assertSame( 'small', Printing::of( $device )['qr_size'] );
		self::assertSame( 'small', Issuer::state( $device, time() )['printing']['qr_size'], 'the ticket and the test print read the same size' );
		self::assertTrue( Printing::save( $id, true, 'usb', 58, 'cp860', 'image', 0, null, 'generic', 'small' ) );
		self::assertSame( 'small', Printing::of( (array) Devices::find( $id ) )['qr_size'], 'a chosen size stays when the paper changes' );

		self::assertSame( 'waitcast_print_qr_size', $this->code( Printing::save( $id, true, 'usb', 80, 'cp860', 'image', 0, null, 'generic', 'tiny' ) ) );
		self::assertSame( 'small', Printing::of( (array) Devices::find( $id ) )['qr_size'], 'a refusal writes nothing' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( array $fields ): array => array(
			'waitcast_action' => 'save_issuer',
			'device'          => (string) $id,
			Printing::PRINT   => '1',
		) + $fields;
		self::assertIsString( DevicesPage::process( $post( array( Printing::QR_SIZE => 'medium' ) ) ) );
		self::assertSame( 'medium', Printing::of( (array) Devices::find( $id ) )['qr_size'] );

		$_GET['issuer'] = (string) $id;
		self::assertNull( DevicesPage::process( $post( array( Printing::QR_SIZE => 'tiny' ) ) ) );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="waitcast-issuer-' . Printing::QR_SIZE . '-error"', $html, 'the field says why' );
		self::assertSame( 'medium', Printing::of( (array) Devices::find( $id ) )['qr_size'], 'a refused post writes nothing' );
		self::assertSame( 'tiny', IssuerSettings::values( (array) Devices::find( $id ), array( Printing::QR_SIZE => 'tiny' ) )['print_qr_size'], 'a refused post shows what was posted' );

		self::assertIsString( DevicesPage::process( $post( array( Printing::QR_SIZE => 'medium' ) ) ) );
		$_GET = array( 'issuer' => (string) $id );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/name="print_qr_size" value="medium"\s+checked/', $html );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
	}

	public function test_a_brand_names_its_fields_and_a_printer_suggests_one(): void {
		self::assertSame( array( 'generic', 'epson', 'elgin', 'bematech', PrinterProfiles::CUSTOM ), PrinterProfiles::ids() );
		self::assertSame( array( 'Generic', 'Epson', 'Custom' ), array( PrinterProfiles::label( 'generic' ), PrinterProfiles::label( 'epson' ), PrinterProfiles::label( 'other' ) ) );
		self::assertSame( array( 'image', 'printer', 'printer', 'image' ), array_column( PrinterProfiles::PROFILES, 'qr' ), 'Bematech has no QR command' );

		$fields = array( 'qr' => 'printer', 'columns' => 0, 'codepage_number' => null );
		self::assertFalse( PrinterProfiles::adjusted( 'epson', $fields ) );
		self::assertTrue( PrinterProfiles::adjusted( 'generic', $fields ) );
		self::assertTrue( PrinterProfiles::adjusted( 'epson', array( 'columns' => 42 ) + $fields ) );
		self::assertTrue( PrinterProfiles::adjusted( 'epson', array( 'codepage_number' => 0 ) + $fields ), 'table 0 is not the default' );
		self::assertFalse( PrinterProfiles::adjusted( PrinterProfiles::CUSTOM, $fields ), 'no brand is never adjusted' );

		self::assertSame( 'epson', PrinterProfiles::suggest( 0x04B8, 'Bematech MP-4200' ), 'the vendor id comes first' );
		self::assertSame( 'elgin', PrinterProfiles::suggest( 0x20D1, null ) );
		self::assertSame( 'bematech', PrinterProfiles::suggest( 0x0B1B, null ) );
		self::assertSame( 'bematech', PrinterProfiles::suggest( 0x1234, 'MP-4200 TH' ), 'an unknown vendor falls back to the name' );
		self::assertSame( 'epson', PrinterProfiles::suggest( null, 'TM-T20X Receipt' ) );
		self::assertSame( 'elgin', PrinterProfiles::suggest( null, 'ELGIN i9' ) );
		self::assertNull( PrinterProfiles::suggest( null, 'Daruma DR800' ) );
		self::assertNull( PrinterProfiles::suggest( null, 'Bematechnical' ), 'a whole word only' );
		self::assertNull( PrinterProfiles::suggest( null, null ) );

		self::assertSame( array( 'qr' => 'printer', 'columns' => 0, 'number' => '' ), PrinterProfiles::forScript()['epson'] );
		self::assertSame( array( 'generic', 'epson', 'elgin', 'bematech' ), array_keys( PrinterProfiles::forScript() ) );
	}

	public function test_the_brand_is_saved_and_the_screen_suggests_the_printer_s(): void {
		$id = $this->deviceId( $this->token() );
		self::assertSame( 'generic', Printing::of( (array) Devices::find( $id ) )['profile'] );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp860', 'printer', 0, null, 'epson' ) );
		self::assertSame( 'epson', Printing::of( (array) Devices::find( $id ) )['profile'] );
		self::assertSame( 'epson', Issuer::state( (array) Devices::find( $id ), time() )['printing']['profile'], 'the issuer reads it for the paper' );
		self::assertSame( 'waitcast_print_profile', $this->code( Printing::save( $id, true, 'usb', 80, 'cp860', 'image', 0, null, 'daruma' ) ) );
		self::assertSame( 'epson', Printing::of( (array) Devices::find( $id ) )['profile'], 'a refusal writes nothing' );
		Devices::update( $id, array( 'settings' => '{"print":true,"print_profile":"daruma"}' ) );
		self::assertSame( 'generic', Printing::of( (array) Devices::find( $id ) )['profile'], 'a stored brand out of the list reads as the default' );

		$device = static fn(): array => (array) Devices::find( $id );
		self::assertNull( IssuerSettings::printerSuggestion( $device(), time() ), 'nothing reported, nothing suggested' );
		Devices::update( $id, array( 'health' => (string) wp_json_encode( array( 'printer_name' => 'Daruma DR800' ) ) ) );
		self::assertNull( IssuerSettings::printerSuggestion( $device(), time() ), 'a printer no brand matches' );
		Devices::update( $id, array( 'health' => (string) wp_json_encode( array( 'printer_name' => 'MP-4200 TH', 'printer_vendor' => 0x0B1B ) ) ) );
		self::assertSame( array( 'id' => 'bematech', 'label' => 'Bematech', 'seen' => 'MP-4200 TH · USB 0B1B' ), IssuerSettings::printerSuggestion( $device(), time() ) );
		Devices::update( $id, array( 'health' => (string) wp_json_encode( array( 'printer_vendor' => 0x04B8 ) ) ) );
		self::assertSame( 'USB 04B8', IssuerSettings::printerSuggestion( $device(), time() )['seen'] ?? '' );
		self::assertTrue( Printing::save( $id, true, 'usb', 80, 'cp860', 'printer', 0, null, 'epson' ) );
		self::assertNull( IssuerSettings::printerSuggestion( $device(), time() ), 'the brand already saved is not suggested again' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( array $fields ): array => array(
			'waitcast_action' => 'save_issuer',
			'device'          => (string) $id,
			Printing::PRINT   => '1',
		) + $fields;
		self::assertIsString( DevicesPage::process( $post( array( Printing::PROFILE => 'elgin', Printing::QR => 'printer', Printing::COLUMNS => '42' ) ) ) );
		self::assertSame( array( 'elgin', 42 ), array( Printing::of( $device() )['profile'], Printing::of( $device() )['columns'] ), 'edited fields keep the brand' );

		$_GET['issuer'] = (string) $id;
		Devices::update( $id, array( 'health' => (string) wp_json_encode( array( 'printer_vendor' => 0x0B1B ) ) ) );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<option value="elgin"\s+selected/', $html );
		self::assertMatchesRegularExpression( '/<span[^>]*data-wc-printer-adjusted(?![^>]*hidden)[^>]*>/', $html, 'a brand with edited fields reads as adjusted' );
		self::assertStringContainsString( 'data-wc-printer-suggest="bematech"', $html );
		self::assertStringContainsString( 'seems to be made by Bematech (USB 0B1B)', $html );
		self::assertStringContainsString( 'data-wc-printer-profiles="', $html );

		self::assertIsString( DevicesPage::process( $post( array( Printing::PROFILE => 'bematech' ) ) ) );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-wc-printer-suggest=', $html, 'saving the suggested brand ends the suggestion' );
		self::assertMatchesRegularExpression( '/<span[^>]*data-wc-printer-adjusted[^>]*hidden/', $html );

		self::assertNull( DevicesPage::process( $post( array( Printing::PROFILE => 'daruma' ) ) ) );
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="waitcast-issuer-print_profile-error"', $html, 'the field says why' );
		self::assertSame( 'bematech', Printing::of( $device() )['profile'], 'a refusal writes nothing' );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
	}

	/**
	 * The code of an error, or '' for a success.
	 *
	 * @param true|WP_Error $result What a save answered.
	 */
	private function code( true|WP_Error $result ): string {
		return $result instanceof WP_Error ? $result->get_error_code() : '';
	}

	public function test_the_test_print_samples_the_first_active_service_as_the_issuer_shows_it(): void {
		$location = fn(): array => (array) Locations::find( $this->location );
		self::assertNull( Printing::sample( $location() ), 'nothing to sample without an active service' );

		$hr      = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Recursos Humanos', 'code' => 'RH', 'place' => 'Sala 3' ) );
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Financeiro', 'code' => 'FN' ) );
		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $hr, 'name' => 'Closed desk', 'prefix_general' => 'Z', 'active' => false, 'position' => 0 ) );
		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $hr, 'name' => 'Protocolo', 'prefix_general' => 'P', 'position' => 1 ) );
		self::assertSame(
			array( 'prefix' => 'P', 'sector' => '', 'place' => '', 'service' => 'Protocolo' ),
			Printing::sample( $location() ),
			'by service, one sector: the general letter, and no sector'
		);

		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $finance, 'name' => 'Payment', 'prefix_general' => 'F', 'position' => 2 ) );
		self::assertSame(
			array( 'prefix' => 'P', 'sector' => 'Recursos Humanos', 'place' => 'Sala 3', 'service' => 'Protocolo' ),
			Printing::sample( $location() ),
			'by service, several sectors: the letter, and the sector where it is'
		);

		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		self::assertSame(
			array( 'prefix' => 'RH ', 'sector' => 'Recursos Humanos', 'place' => 'Sala 3', 'service' => 'Protocolo' ),
			Printing::sample( $location() ),
			'by sector, several sectors: the queue code, set apart'
		);

		Services::update( (int) Services::where( array( 'location_id' => $this->location, 'name' => 'Payment' ) )[0]['id'], array( 'active' => false ) );
		self::assertSame(
			array( 'prefix' => '', 'sector' => '', 'place' => '', 'service' => 'Protocolo' ),
			Printing::sample( $location() ),
			'by sector, one sector: the number alone'
		);

		$state = Printing::state( (array) Devices::find( $this->deviceId( $this->token() ) ), $location(), time() );
		self::assertSame( $state['sample'], Printing::sample( $location() ) );
		self::assertSame( mb_strlen( FollowPage::url( str_repeat( 'x', 43 ) ) ), $state['follow_length'], 'a follow address holds a 43-character token' );
		self::assertNull( Printing::state( (array) Devices::find( $this->deviceId( $this->token() ) ), null, time() )['sample'] );
	}
}
