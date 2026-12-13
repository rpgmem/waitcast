<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Console\OperatorLocations;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Capturing an access entry (#377): at an issuer, with or without a ticket,
 * and on the console under the operator's account; one record per CPF or
 * RF, the photo encrypted on disk, and an id-only entry in Free Form
 * Certificate's log.
 *
 * @covers \WaitCast\Access\Capture
 * @covers \WaitCast\Access\CaptureSettings
 * @covers \WaitCast\Access\PhotoStore
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Rest\AccessController
 * @covers \WaitCast\Rest\IssuerController
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Admin\IssuerSettings
 */
final class AccessCaptureTest extends WP_UnitTestCase {

	private const CPF = '529.982.247-25';

	private int $location;
	private int $service;

	/**
	 * What Free Form Certificate's log received.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$this->logged = array();
		add_action(
			'ffc_log_external_activity',
			function ( ...$args ): void {
				$this->logged[] = $args;
			},
			10,
			4
		);
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$queue          = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Visits',
				'prefix_general' => 'A',
			)
		);
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
		parent::tear_down();
	}

	public function test_a_cpf_or_rf_is_told_apart_by_its_digits(): void {
		self::assertSame( 'cpf', Capture::kind( '52998224725' ) );
		self::assertSame( '', Capture::kind( '52998224724' ), 'a wrong check digit' );
		self::assertSame( '', Capture::kind( '11111111111' ), 'every digit the same' );
		self::assertSame( 'rf', Capture::kind( '1234567' ) );
		self::assertSame( '', Capture::kind( '7777777' ) );
		self::assertSame( '', Capture::kind( '12345678' ) );
	}

	public function test_an_access_issuer_records_one_visitor_per_document(): void {
		$token = $this->issuer( Purpose::ACCESS );

		$first = $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF ) );
		self::assertSame( 201, $first->get_status() );
		self::assertSame( array( 'recorded' => true ), $first->get_data(), 'the device is told nothing about the record' );

		$second = $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria da Silva', 'document' => '52998224725' ) );
		self::assertSame( 201, $second->get_status() );

		self::assertSame( 1, $this->rowCount( Schema::VISITORS ), 'the same CPF is the same record' );
		self::assertSame( 2, $this->rowCount( Schema::ENTRIES ) );
		$visitor = Records::visitorByDocument( Encryption::hash( '52998224725', Capture::HASH_CONTEXT ) );
		self::assertIsArray( $visitor );
		self::assertSame( 'Maria da Silva', Encryption::decrypt( $visitor['name_encrypted'] ), 'the name follows the last entry' );
		self::assertSame( 'cpf', $visitor['document_kind'] );
		self::assertStringNotContainsString( '52998224725', $visitor['document_encrypted'] );
		self::assertSame( '52998224725', Encryption::decrypt( $visitor['document_encrypted'] ) );
		foreach ( Records::entries( $visitor['id'] ) as $entry ) {
			self::assertSame( Records::BY_VISITOR, $entry['declared_by'] );
			self::assertNull( $entry['user_id'] );
		}
	}

	public function test_the_log_receives_ids_only(): void {
		$token = $this->issuer( Purpose::ACCESS );
		$this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF ) );

		self::assertCount( 1, $this->logged );
		self::assertSame( Capture::LOG_SOURCE, $this->logged[0][0] );
		self::assertSame( Capture::LOG_ENTRY, $this->logged[0][1] );
		self::assertSame( array( 'entry', 'visitor', 'location', 'issuer', 'declared_by' ), array_keys( $this->logged[0][2] ) );
		$flat = (string) wp_json_encode( $this->logged );
		self::assertStringNotContainsString( 'Maria', $flat );
		self::assertStringNotContainsString( '52998224725', $flat );
		self::assertSame( 0, $this->logged[0][3], 'no account at an issuer' );
		self::assertArrayHasKey( 'external_waitcast_access_entry', Capture::labels( array() ) );
	}

	public function test_a_refused_field_stores_nothing_and_names_the_field(): void {
		$token = $this->issuer( Purpose::ACCESS );
		$cases = array(
			'name'     => array( 'name' => 'Maria' ),
			'document' => array( 'name' => 'Maria Silva' ),
		);
		$cases['document-invalid'] = array( 'name' => 'Maria Silva', 'document' => '123.456.789-00' );
		foreach ( $cases as $label => $params ) {
			$refused = $this->call( 'POST', '/issuer/access', $token, $params );
			self::assertSame( 400, $refused->get_status(), $label );
			self::assertStringStartsWith( 'waitcast_access_', $refused->get_data()['code'], $label );
		}
		self::assertSame( 0, $this->rowCount( Schema::VISITORS ) );
		self::assertSame( 0, $this->rowCount( Schema::ENTRIES ) );
		self::assertSame( array(), $this->logged );
	}

	public function test_the_settings_decide_what_is_asked(): void {
		$token = $this->issuer( Purpose::ACCESS );
		$id    = $this->deviceId( $token );
		self::assertTrue(
			CaptureSettings::save(
				$id,
				array(
					CaptureSettings::DOCUMENT => CaptureSettings::OFF,
					CaptureSettings::EMAIL    => CaptureSettings::REQUIRED,
					CaptureSettings::PHOTO    => CaptureSettings::OPTIONAL,
				),
				'Kept for 90 days.'
			)
		);
		self::assertSame( 'waitcast_access_email', $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva' ) )->get_data()['code'] );
		self::assertSame( 'waitcast_access_email', $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'email' => 'not-an-address' ) )->get_data()['code'] );
		self::assertSame( 201, $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'email' => 'Maria@Example.org', 'document' => 'ignored' ) )->get_status() );

		$entry = $this->rows( Schema::ENTRIES )[0];
		self::assertSame( 'Kept for 90 days.', $entry['notice'], 'the entry keeps the notice the person read' );
		$visitor = $this->rows( Schema::VISITORS )[0];
		self::assertNull( $visitor['document_hash'], 'no document asked, none kept' );
		self::assertSame( 'maria@example.org', Encryption::decrypt( (string) $visitor['email_encrypted'] ) );

		$state = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertSame( CaptureSettings::REQUIRED, $state['access']['fields'][ CaptureSettings::EMAIL ] );
		self::assertSame( 'Kept for 90 days.', $state['access']['notice'] );

		self::assertInstanceOf( WP_Error::class, CaptureSettings::save( $id, array( CaptureSettings::EMAIL => 'always' ), '' ) );
		self::assertInstanceOf( WP_Error::class, CaptureSettings::save( $id, array(), str_repeat( 'x', CaptureSettings::NOTICE_MAX + 1 ) ) );
	}

	public function test_the_photo_is_encrypted_on_disk_and_the_previous_one_kept(): void {
		$token = $this->issuer( Purpose::ACCESS );
		CaptureSettings::save( $this->deviceId( $token ), array( CaptureSettings::PHOTO => CaptureSettings::REQUIRED ), '' );

		self::assertSame( 'waitcast_access_photo', $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_data()['code'] );
		self::assertSame( 'waitcast_access_photo', $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF, 'photo' => base64_encode( 'not a jpeg' ) ) )->get_data()['code'] );

		$jpeg = self::jpeg();
		self::assertSame( 201, $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF, 'photo' => 'data:image/jpeg;base64,' . base64_encode( $jpeg ) ) )->get_status() );
		$visitor = $this->rows( Schema::VISITORS )[0];
		$first   = (string) $visitor['photo_file'];
		$file    = PhotoStore::file( $first );
		self::assertIsString( $file );
		self::assertStringNotContainsString( "\xFF\xD8\xFF", (string) file_get_contents( $file ), 'no JPEG on disk' );
		self::assertSame( $jpeg, PhotoStore::read( $first ) );
		self::assertFileExists( PhotoStore::path() . '/.htaccess', 'the folder carries the deny rule' );

		self::assertSame( 201, $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF, 'photo' => base64_encode( self::jpeg( 3 ) ) ) )->get_status() );
		self::assertNotSame( $first, $this->rows( Schema::VISITORS )[0]['photo_file'] );
		self::assertSame( $first, $this->rows( Schema::VISITORS )[0]['previous_photo_file'], 'the earlier photo becomes the previous one (#379)' );
		self::assertNotNull( PhotoStore::file( $first ), 'kept for its seven days' );
		self::assertNull( PhotoStore::file( '../wp-config.php' ) );
	}

	public function test_without_the_contract_nothing_is_captured(): void {
		$token = $this->issuer( Purpose::ACCESS );
		remove_all_filters( Identity::FILTER );

		self::assertSame( 403, $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_status() );
		self::assertNull( $this->call( 'GET', '/issuer', $token )->get_data()['access'] );
		self::assertSame( 0, $this->rowCount( Schema::ENTRIES ) );
	}

	public function test_a_queue_issuer_records_nothing(): void {
		$token = $this->issuer( Purpose::QUEUE );
		self::assertSame( 403, $this->call( 'POST', '/issuer/access', $token, array( 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_status() );
		self::assertSame( 201, $this->ticket( $token, array( 'document' => 'anything' ) )->get_status(), 'a queue issuer ignores capture fields' );
		self::assertSame( 0, $this->rowCount( Schema::ENTRIES ) );
	}

	public function test_queue_and_access_records_the_entry_with_its_ticket(): void {
		$token = $this->issuer( Purpose::BOTH );

		self::assertSame( 'waitcast_access_document', $this->ticket( $token )->get_data()['code'] );
		self::assertSame( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( Schema::TICKETS ) ), 'a refused capture issues no ticket' );

		$issued = $this->ticket( $token, array( 'document' => '1234567' ) );
		self::assertSame( 201, $issued->get_status() );
		$ticket = (int) $GLOBALS['wpdb']->get_var( 'SELECT id FROM ' . Schema::table( Schema::TICKETS ) );
		$entry  = $this->rows( Schema::ENTRIES )[0];
		self::assertSame( $ticket, (int) $entry['ticket_id'] );
		self::assertSame( 'rf', $this->rows( Schema::VISITORS )[0]['document_kind'] );
	}

	public function test_the_console_registers_under_the_operator(): void {
		$token   = $this->issuer( Purpose::ACCESS );
		$station = $this->deviceId( $token );
		$other   = (int) Locations::insert( array( 'name' => 'Back door' ) );
		$visitor = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$staff   = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );

		wp_set_current_user( $visitor );
		self::assertSame( 403, $this->console( 'GET' )->get_status(), 'a cookie without the capability' );

		wp_set_current_user( $staff );
		$stations = $this->console( 'GET' )->get_data();
		self::assertSame( '', $stations['unavailable'] );
		self::assertSame( array( $station ), array_column( $stations['stations'], 'id' ) );
		self::assertSame( 'Front desk', $stations['stations'][0]['location'] );

		self::assertSame( 'waitcast_access_document', $this->console( 'POST', array( 'issuer' => $station, 'name' => 'Maria Silva' ) )->get_data()['code'], 'the console always asks the document' );
		self::assertSame( 201, $this->console( 'POST', array( 'issuer' => $station, 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_status() );
		$entry = $this->rows( Schema::ENTRIES )[0];
		self::assertSame( $staff, (int) $entry['user_id'] );
		self::assertSame( Records::BY_OPERATOR, $entry['declared_by'] );
		self::assertSame( $staff, $this->logged[0][3], 'the log names the operator' );

		update_user_meta( $staff, OperatorLocations::META, array( $other ) );
		self::assertSame( array(), $this->console( 'GET' )->get_data()['stations'] );
		self::assertSame( 403, $this->console( 'POST', array( 'issuer' => $station, 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_status() );

		delete_user_meta( $staff, OperatorLocations::META );
		self::assertSame( 403, $this->console( 'POST', array( 'issuer' => $this->deviceId( $this->issuer( Purpose::QUEUE ) ), 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_status(), 'a queue issuer is no station' );

		remove_all_filters( Identity::FILTER );
		$gone = $this->console( 'GET' )->get_data();
		self::assertSame( array(), $gone['stations'] );
		self::assertStringContainsString( 'Free Form Certificate', $gone['unavailable'] );
	}

	public function test_the_devices_screen_saves_the_capture(): void {
		$id = $this->deviceId( $this->issuer( Purpose::ACCESS ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( array $fields, string $notice ): array => array(
			'waitcast_action'              => 'save_issuer',
			'device'                       => (string) $id,
			'purpose'                      => Purpose::ACCESS,
			CaptureSettings::FIELDS_KEY    => $fields,
			CaptureSettings::NOTICE_KEY    => $notice,
		);

		self::assertIsString( DevicesPage::process( $post( array( CaptureSettings::PHOTO => CaptureSettings::REQUIRED ), " Why we ask.\nHow long. " ) ) );
		$device = (array) Devices::find( $id );
		self::assertSame( CaptureSettings::REQUIRED, CaptureSettings::fields( $device )[ CaptureSettings::PHOTO ] );
		self::assertSame( CaptureSettings::DEFAULTS[ CaptureSettings::DOCUMENT ], CaptureSettings::fields( $device )[ CaptureSettings::DOCUMENT ], 'a field not posted keeps its default' );
		self::assertSame( "Why we ask.\nHow long.", CaptureSettings::notice( $device ) );

		self::assertNull( DevicesPage::process( $post( array( CaptureSettings::EMAIL => 'always' ), '' ) ) );
		self::assertSame( CaptureSettings::REQUIRED, CaptureSettings::fields( (array) Devices::find( $id ) )[ CaptureSettings::PHOTO ], 'a refusal writes nothing' );

		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'name="access_fields[photo]"', $html );
		self::assertStringContainsString( 'Choose whether this field is asked for.', $html );
		self::assertStringNotContainsString( 'Why we ask.', $html, 'a refused post shows what was posted' );
	}

	/**
	 * A small JPEG.
	 *
	 * @param int $side Its side, in pixels.
	 */
	private static function jpeg( int $side = 2 ): string {
		$image = imagecreatetruecolor( $side, $side );
		ob_start();
		imagejpeg( $image );
		return (string) ob_get_clean();
	}

	/**
	 * A paired issuer's token, with a purpose saved.
	 *
	 * @param string $purpose The purpose.
	 */
	private function issuer( string $purpose ): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		self::assertTrue( Purpose::save( $this->deviceId( $claim['token'] ), $purpose ) );
		return $claim['token'];
	}

	/**
	 * The id of the device a token belongs to.
	 *
	 * @param string $token The token.
	 */
	private function deviceId( string $token ): int {
		$device = DeviceAuth::authenticate( $token, time() );
		self::assertIsArray( $device );
		return (int) $device['device']['id'];
	}

	/**
	 * Issue a ticket as a device, with capture fields.
	 *
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $access What else is sent.
	 */
	private function ticket( string $token, array $access = array() ): WP_REST_Response {
		return $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_GENERAL,
				'name'    => 'Maria Silva',
			) + $access
		);
	}

	/**
	 * Dispatch a request as a device.
	 *
	 * @param string               $method The method.
	 * @param string               $route  Route under the namespace.
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $route, string $token, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Dispatch a request to the console's access route as the current user.
	 *
	 * @param string               $method The method.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function console( string $method, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/console/access' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A table's rows.
	 *
	 * @param string $table The table's short name.
	 * @return list<array<string, mixed>>
	 */
	private function rows( string $table ): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Schema::table( $table ) . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- a test reading the plugin's own table.
	}

	/**
	 * A table's row count.
	 *
	 * @param string $table The table's short name.
	 */
	private function rowCount( string $table ): int {
		return count( $this->rows( $table ) );
	}
}
