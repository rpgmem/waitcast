<?php
/**
 * A location's setup to a file and back (#742).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationTransfer;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationFile;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WP_Error;
use WP_UnitTestCase;

/**
 * Export, the checks on a file, the import and its rollback, and the screen's
 * two steps.
 */
final class LocationFileTest extends WP_UnitTestCase {

	private int $location;

	/**
	 * A location with two queues, the second with its own hours, three
	 * services, two desks with what they serve, closed days past and ahead
	 * and a call order of its own.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Central',
				'place'          => 'Main street, 10',
				'absent_marking' => false,
				'day_turnover'   => '02:00',
			)
		);
		$front   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Front', 'position' => 1 ) );
		$records = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Records', 'position' => 2, 'own_hours' => true, 'place' => 'Room 3' ) );
		$enrol   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $front, 'name' => 'Enrolment', 'prefix_general' => 'E', 'position' => 1, 'wait_target' => 20, 'card_color' => '#1d4ed8' ) );
		$docs    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $front, 'name' => 'Documents', 'prefix_general' => 'D', 'position' => 2, 'booking_calendar' => 'ffc:12' ) );
		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $records, 'name' => 'Transcripts', 'prefix_general' => 'T', 'position' => 3, 'active' => false ) );
		$one = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1', 'service_id' => $enrol, 'position' => 1 ) );
		Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'position' => 2 ) );
		self::assertTrue( Desks::setQueues( $one, array( $front ) ) );
		self::assertTrue( Desks::setModes( $one, array( $docs => Desks::MODE_PRIORITY ) ) );
		foreach ( array( 1, 2 ) as $weekday ) {
			OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $weekday, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		}
		OpeningHours::insert( array( 'location_id' => $this->location, 'queue_id' => $records, 'weekday' => 3, 'opens' => '09:00', 'closes' => '12:00', 'last_issue' => '11:45' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2020-01-01', 'label' => 'Gone' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2099-01-02', 'label' => 'Inventory' ) );
		$order          = CallOrder::defaults();
		$order['ratio'] = 3;
		self::assertTrue( CallOrder::saveOwn( $this->location, $order ) );
	}

	/**
	 * The file of the fixture location.
	 *
	 * @return array<string, mixed>
	 */
	private function file(): array {
		$file = LocationFile::export( $this->location, '2026-12-25' );
		self::assertIsArray( $file );
		return $file;
	}

	/**
	 * How many rows the structure tables hold, all locations together.
	 *
	 * @return array<string, int>
	 */
	private function rows(): array {
		global $wpdb;
		$counts = array();
		foreach ( array( Schema::LOCATIONS, Schema::HOURS, Schema::CLOSURES, Schema::QUEUES, Schema::SERVICES, Schema::DESKS, Schema::DESK_QUEUES, Schema::DESK_SERVICES ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count of the plugin's own table in a test.
			$counts[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( $table ) ) );
		}
		return $counts;
	}

	/**
	 * Every key of a nested array, at any depth.
	 *
	 * @param array<mixed> $data The array.
	 * @return list<string>
	 */
	private static function keys( array $data ): array {
		$keys = array();
		foreach ( $data as $key => $value ) {
			$keys[] = (string) $key;
			if ( is_array( $value ) ) {
				$keys = array_merge( $keys, self::keys( $value ) );
			}
		}
		return $keys;
	}

	public function test_an_export_names_rows_by_local_keys_and_carries_no_id_state_or_history(): void {
		$file = $this->file();
		self::assertSame( LocationFile::FORMAT, $file['format'] );
		self::assertSame( array( 'queue:1', 'queue:2' ), array_column( $file['queues'], 'key' ) );
		self::assertSame( array( 'queue:1', 'queue:1', 'queue:2' ), array_column( $file['services'], 'queue' ) );
		self::assertSame( array( 'key' => 'desk:1', 'label' => 'Desk 1', 'service' => 'service:1', 'position' => 1, 'queues' => array( 'queue:1' ), 'modes' => array( 'service:2' => Desks::MODE_PRIORITY ) ), $file['desks'][0] );
		self::assertSame( array( 'queue' => 'queue:2', 'weekday' => 3, 'opens' => '09:00', 'closes' => '12:00', 'last_issue' => '11:45' ), $file['hours'][2] );
		self::assertSame( array( array( 'day' => '2099-01-02', 'label' => 'Inventory' ) ), $file['closures'], 'A closed day already past is history.' );
		self::assertSame( 3, $file['call_order']['ratio'] ?? null );

		// A call-order block's id is its name, never a database id.
		foreach ( $file['call_order']['blocks'] ?? array() as $block ) {
			self::assertMatchesRegularExpression( '/^[a-z_]+$/', $block['id'] );
		}
		$keys = self::keys( array_diff_key( $file, array( 'call_order' => true ) ) );
		foreach ( array( 'id', 'location_id', 'queue_id', 'service_id', 'desk_id', 'device_id', 'user_id', 'opened_by', 'is_open', 'closed_day', 'closing_by', 'attachment_id' ) as $forbidden ) {
			self::assertNotContains( $forbidden, $keys, $forbidden );
		}
		self::assertNull( LocationFile::export( 999999, '2026-12-25' ) );
	}

	public function test_export_then_import_then_export_gives_the_same_file_apart_from_the_name_and_the_calendar_link(): void {
		$file = $this->file();
		$read = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read );
		self::assertSame( array( 'Documents' => 'ffc:12' ), LocationFile::calendars( $read ) );
		self::assertSame( array( 'queues' => 2, 'services' => 3, 'desks' => 2, 'hours' => 3, 'closures' => 1 ), LocationFile::counts( $read ) );

		$copy = LocationFile::import( $read, 'North' );
		self::assertIsInt( $copy );
		self::assertNotSame( $this->location, $copy );
		self::assertSame( 'North', Locations::find( $copy )['name'] ?? null );
		self::assertSame( '', Services::where( array( 'location_id' => $copy, 'name' => 'Documents' ) )[0]['booking_calendar'] ?? null, 'The calendar belongs to the location it came from.' );

		$again = LocationFile::export( $copy, '2026-12-25' );
		self::assertIsArray( $again );
		$file['location']['name']                   = 'North';
		$file['services'][1]['booking_calendar'] = '';
		self::assertSame( $file, $again );
	}

	public function test_an_import_keeps_a_location_switched_off_as_it_was(): void {
		Locations::update( $this->location, array( 'active' => false ) );
		$read = LocationFile::read( (string) wp_json_encode( $this->file() ) );
		self::assertIsArray( $read );
		$copy = LocationFile::import( $read, 'Off copy' );
		self::assertIsInt( $copy );
		self::assertFalse( Locations::find( $copy )['active'] ?? null );
	}

	/**
	 * Files the reader refuses, each with a word of its message.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function refused_files(): array {
		$valid  = static fn( array $change ): string => (string) wp_json_encode(
			array_replace(
				array(
					'format'   => 1,
					'location' => array( 'name' => 'X' ),
					'queues'   => array(
						array( 'key' => 'queue:1', 'name' => 'Q', 'code' => '', 'place' => '', 'position' => 0, 'own_hours' => false, 'leftover' => '', 'accept_forwarded_late' => false ),
					),
				),
				$change
			)
		);
		$service = array( 'key' => 'service:1', 'queue' => 'queue:1', 'name' => 'S', 'prefix_general' => 'A', 'position' => 0, 'active' => true, 'booking_calendar' => '', 'wait_target' => 0, 'card_color' => '' );
		return array(
			'empty'             => array( ' ', 'empty' ),
			'not JSON'          => array( '{"format": 1,', 'JSON' ),
			'unknown format'    => array( $valid( array( 'format' => 2 ) ), 'format' ),
			'no location'       => array( $valid( array( 'location' => 'x' ) ), 'no location' ),
			'no queue'          => array( $valid( array( 'queues' => array() ) ), 'no queue' ),
			'a missing field'   => array( $valid( array( 'queues' => array( array( 'key' => 'queue:1', 'name' => 'Q' ) ) ) ), '"queues"' ),
			'a wrong type'      => array( $valid( array( 'services' => array( array( 'position' => '1' ) + $service ) ) ), '"services"' ),
			'a duplicate key'   => array( $valid( array( 'services' => array( $service, $service ) ) ), '"services"' ),
			'a dangling queue'  => array( $valid( array( 'services' => array( array( 'queue' => 'queue:9' ) + $service ) ) ), '"services"' ),
			'a desk to nowhere' => array( $valid( array( 'desks' => array( array( 'key' => 'desk:1', 'label' => 'D', 'service' => 'service:9', 'position' => 0, 'queues' => array(), 'modes' => array() ) ) ) ), '"desks"' ),
			'a key of a kind'   => array( $valid( array( 'desks' => array( array( 'key' => 'desk:1', 'label' => 'D', 'service' => null, 'position' => 0, 'queues' => array( 'desk:1' ), 'modes' => array() ) ) ) ), '"desks"' ),
			'a database id'     => array( $valid( array( 'hours' => array( array( 'queue' => 12, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:00' ) ) ) ), '"hours"' ),
			'too many rows'     => array( $valid( array( 'closures' => array_fill( 0, LocationFile::MAX_ROWS + 1, array( 'day' => '2099-01-01', 'label' => '' ) ) ) ), '"closures"' ),
			'too large'         => array( str_repeat( ' ', LocationFile::MAX_BYTES ) . '{}', 'too large' ),
		);
	}

	/**
	 * @dataProvider refused_files
	 *
	 * @param string $body The file.
	 * @param string $says A word of the refusal.
	 */
	public function test_a_damaged_file_is_refused_before_anything_is_written( string $body, string $says ): void {
		$before = $this->rows();
		$read   = LocationFile::read( $body );
		self::assertInstanceOf( WP_Error::class, $read );
		self::assertStringContainsString( $says, $read->get_error_message() );
		self::assertSame( $before, $this->rows() );
	}

	public function test_a_row_this_site_refuses_undoes_the_whole_import(): void {
		$file = $this->file();
		// Two services on one letter, which a location numbering by service refuses.
		$file['services'][2]['prefix_general'] = 'E';
		$read                                  = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read, 'The shape is right; the site refuses the row.' );
		$before = $this->rows();

		$copy = LocationFile::import( $read, 'Broken' );
		self::assertInstanceOf( WP_Error::class, $copy );
		self::assertStringContainsString( 'Transcripts', $copy->get_error_message(), 'The refusal names the row.' );
		self::assertSame( $before, $this->rows(), 'The location and every row written before the refusal are gone.' );
		self::assertSame( array(), Locations::where( array( 'name' => 'Broken' ) ) );

		$file['hours'][0]['last_issue'] = '18:00';
		$file['services'][2]['prefix_general'] = 'T';
		$read                                  = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read );
		self::assertInstanceOf( WP_Error::class, LocationFile::import( $read, 'Late' ) );
		self::assertSame( $before, $this->rows(), 'A refusal after the desks would have been written undoes them too.' );
	}

	public function test_the_screen_exports_previews_and_creates_in_two_steps(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );

		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::EXPORT, 'location' => (string) $this->location ) ) );
		$download = LocationTransfer::download();
		self::assertIsArray( $download );
		self::assertSame( 'waitcast-location-central.json', $download['filename'] );
		self::assertSame( $this->file(), json_decode( $download['body'], true ) );

		$before = $this->rows();
		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::PREVIEW, LocationTransfer::FIELD => $download['body'] ) ) );
		$preview = LocationTransfer::shown();
		self::assertIsArray( $preview );
		self::assertSame( 'Central', $preview['name'] );
		self::assertSame( 2, $preview['counts']['queues'] );
		self::assertSame( $before, $this->rows(), 'A preview writes nothing.' );

		ob_start();
		LocationsPage::render();
		$screen = (string) ob_get_clean();
		self::assertStringContainsString( '<li>Queues: 2</li>', $screen );
		self::assertStringContainsString( '<li>Closed days ahead: 1</li>', $screen );
		self::assertStringContainsString( 'Documents — ffc:12', $screen );
		self::assertStringContainsString( 'value="' . $preview['token'] . '"', $screen );

		$other = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		wp_set_current_user( $other );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::CREATE, 'token' => $preview['token'], 'name' => 'Theirs' ) ), 'A preview belongs to who read the file.' );
		self::assertSame( $before, $this->rows() );
	}

	public function test_the_screen_creates_the_location_the_preview_showed_once(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		LocationsPage::process( array( 'waitcast_action' => LocationTransfer::PREVIEW, LocationTransfer::FIELD => (string) wp_json_encode( $this->file() ) ) );
		$token = LocationTransfer::shown()['token'] ?? '';

		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::CREATE, 'token' => $token, 'name' => ' ' ) ), 'A name is still required.' );
		self::assertSame( $token, LocationTransfer::shown()['token'] ?? null, 'The preview stays to fix the name.' );

		$redirect = LocationsPage::process( array( 'waitcast_action' => LocationTransfer::CREATE, 'token' => $token, 'name' => 'East' ) );
		$created  = Locations::where( array( 'name' => 'East' ) );
		self::assertCount( 1, $created );
		self::assertSame( LocationsPage::url( (int) $created[0]['id'], LocationsPage::TAB_GENERAL, array( 'done' => 'imported' ) ), $redirect );

		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::CREATE, 'token' => $token, 'name' => 'East' ) ), 'A preview creates once.' );
		self::assertCount( 1, Locations::where( array( 'name' => 'East' ) ) );

		self::assertNull( LocationsPage::process( array( 'waitcast_action' => LocationTransfer::PREVIEW, LocationTransfer::FIELD => '{"format": 9}' ) ) );
		self::assertNull( LocationTransfer::shown() );
		ob_start();
		LocationsPage::render();
		self::assertStringContainsString( 'format this version reads', (string) ob_get_clean() );
	}

	public function test_an_operator_cannot_export_or_import(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$this->expectException( \WPDieException::class );
		LocationsPage::process( array( 'waitcast_action' => LocationTransfer::EXPORT, 'location' => (string) $this->location ) );
	}
}
