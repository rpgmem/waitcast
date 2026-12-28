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
use WaitCast\Content\ContentFile;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\ContentItems;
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
		self::assertSame( array( 'queues' => 2, 'services' => 3, 'desks' => 2, 'hours' => 3, 'closures' => 1, 'content' => 0 ), LocationFile::counts( $read ) );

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
		$queue   = array( 'key' => 'queue:1', 'name' => 'Q', 'code' => '', 'place' => '', 'position' => 0, 'own_hours' => false, 'leftover' => '', 'accept_forwarded_late' => false );
		$desk    = array( 'key' => 'desk:1', 'label' => 'D', 'service' => null, 'position' => 0, 'queues' => array( 'queue:1' ), 'modes' => array() );
		$hours   = array( 'queue' => null, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:00' );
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
			'a call order not a list' => array( $valid( array( 'call_order' => 'x' ) ), '"call_order"' ),
			'a part not a list'       => array( $valid( array( 'closures' => 'x' ) ), '"closures"' ),
			'a part keyed by name'    => array( $valid( array( 'closures' => array( 'a' => array( 'day' => '2099-01-01', 'label' => '' ) ) ) ), '"closures"' ),
			'a row not an object'     => array( $valid( array( 'closures' => array( 1 ) ) ), '"closures"' ),
			'a closure with no day'   => array( $valid( array( 'closures' => array( array( 'label' => '' ) ) ) ), '"closures"' ),
			'a key not a string'      => array( $valid( array( 'queues' => array( array( 'key' => array( 'queue:1' ) ) + $queue ) ) ), '"queues"' ),
			'a queue with no name'    => array( $valid( array( 'queues' => array( array_diff_key( $queue, array( 'name' => 0 ) ) ) ) ), '"queues"' ),
			'a queue with no place'   => array( $valid( array( 'queues' => array( array_diff_key( $queue, array( 'leftover' => 0 ) ) ) ) ), '"queues"' ),
			'a position as text'      => array( $valid( array( 'queues' => array( array( 'position' => '0' ) + $queue ) ) ), '"queues"' ),
			'a switch as a number'    => array( $valid( array( 'queues' => array( array( 'own_hours' => 0 ) + $queue ) ) ), '"queues"' ),
			'the last switch missing' => array( $valid( array( 'queues' => array( array_diff_key( $queue, array( 'accept_forwarded_late' => 0 ) ) ) ) ), '"queues"' ),
			'a service under a service' => array( $valid( array( 'services' => array( $service, array( 'key' => 'service:2', 'queue' => 'service:1' ) + $service ) ) ), '"services"' ),
			'a service with no colour'  => array( $valid( array( 'services' => array( array_diff_key( $service, array( 'card_color' => 0 ) ) ) ) ), '"services"' ),
			'a target as text'          => array( $valid( array( 'services' => array( array( 'wait_target' => '0' ) + $service ) ) ), '"services"' ),
			'a service on as text'      => array( $valid( array( 'services' => array( array( 'active' => 'yes' ) + $service ) ) ), '"services"' ),
			'a desk with no label'      => array( $valid( array( 'desks' => array( array_diff_key( $desk, array( 'label' => 0 ) ) ) ) ), '"desks"' ),
			'a desk with no position'   => array( $valid( array( 'desks' => array( array_diff_key( $desk, array( 'position' => 0 ) ) ) ) ), '"desks"' ),
			'a desk\'s queues by name'  => array( $valid( array( 'desks' => array( array( 'queues' => array( 'a' => 'queue:1' ) ) + $desk ) ) ), '"desks"' ),
			'a desk\'s modes as text'   => array( $valid( array( 'desks' => array( array( 'modes' => 'x' ) + $desk ) ) ), '"desks"' ),
			'a mode for a queue'        => array( $valid( array( 'desks' => array( array( 'modes' => array( 'queue:1' => 'all' ) ) + $desk ) ) ), '"desks"' ),
			'a mode as a number'        => array( $valid( array( 'services' => array( $service ), 'desks' => array( array( 'modes' => array( 'service:1' => 1 ) ) + $desk ) ) ), '"desks"' ),
			'hours with no weekday'     => array( $valid( array( 'hours' => array( array_diff_key( $hours, array( 'weekday' => 0 ) ) ) ) ), '"hours"' ),
			'hours with no last issue'  => array( $valid( array( 'hours' => array( array_diff_key( $hours, array( 'last_issue' => 0 ) ) ) ) ), '"hours"' ),
			'hours of a service'        => array( $valid( array( 'services' => array( $service ), 'hours' => array( array( 'queue' => 'service:1' ) + $hours ) ) ), '"hours"' ),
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
		self::assertSame( array( 'status' => 400 ), $read->get_error_data() );
		self::assertSame( $before, $this->rows() );
	}

	/**
	 * A file of one queue and one service, with changes.
	 *
	 * @param array<string, mixed> $change Parts to replace.
	 */
	private static function small( array $change = array() ): string {
		return (string) wp_json_encode(
			array_replace(
				array(
					'format'   => 1,
					'location' => array( 'name' => 'X' ),
					'queues'   => array(
						array( 'key' => 'queue:1', 'name' => 'Q', 'code' => '', 'place' => '', 'position' => 0, 'own_hours' => false, 'leftover' => '', 'accept_forwarded_late' => false ),
					),
					'services' => array(
						array( 'key' => 'service:1', 'queue' => 'queue:1', 'name' => 'S', 'prefix_general' => 'A', 'position' => 0, 'active' => true, 'booking_calendar' => 'ffc:1', 'wait_target' => 0, 'card_color' => '' ),
						array( 'key' => 'service:2', 'queue' => 'queue:1', 'name' => 'T', 'prefix_general' => 'B', 'position' => 1, 'active' => true, 'booking_calendar' => 'ffc:2', 'wait_target' => 0, 'card_color' => '' ),
					),
				),
				$change
			)
		);
	}

	public function test_a_file_at_the_limits_is_read(): void {
		$body = self::small();
		self::assertIsArray( LocationFile::read( str_pad( $body, LocationFile::MAX_BYTES ) ), 'A file of exactly the largest size is read.' );
		$full = LocationFile::read( self::small( array( 'closures' => array_fill( 0, LocationFile::MAX_ROWS, array( 'day' => '2099-01-01', 'label' => '' ) ) ) ) );
		self::assertIsArray( $full, 'A part of exactly the most rows is read.' );
		self::assertCount( LocationFile::MAX_ROWS, $full['closures'] );

		$read = LocationFile::read( self::small( array( 'desks' => array( array( 'key' => 'desk:1', 'label' => 'D', 'service' => 'service:1', 'position' => 0, 'queues' => array( 'queue:1' ), 'modes' => array( 'service:2' => 'none' ) ) ) ) ) );
		self::assertIsArray( $read );
		self::assertSame( array( 'S' => 'ffc:1', 'T' => 'ffc:2' ), LocationFile::calendars( $read ), 'Every linked calendar is named.' );
	}

	public function test_an_import_of_a_file_that_does_not_say_whether_it_is_on_switches_it_on(): void {
		$read = LocationFile::read( self::small() );
		self::assertIsArray( $read );
		$copy = LocationFile::import( $read, 'Copy' );
		self::assertIsInt( $copy );
		self::assertTrue( Locations::find( $copy )['active'] ?? null );
	}

	public function test_a_row_this_site_refuses_answers_400(): void {
		$read = LocationFile::read( self::small( array( 'location' => array( 'name' => 'X', 'numbering' => 'nonsense' ) ) ) );
		self::assertIsArray( $read );
		$copy = LocationFile::import( $read, 'Broken' );
		self::assertInstanceOf( WP_Error::class, $copy );
		self::assertSame( array( 'status' => 400 ), $copy->get_error_data() );
	}

	public function test_an_export_puts_what_a_desk_serves_and_the_hours_in_a_fixed_order(): void {
		$queues   = Queues::where( array( 'location_id' => $this->location ), 'position' );
		$services = Services::where( array( 'location_id' => $this->location ), 'position' );
		// The first rows by id go last by position, so ids and keys disagree.
		self::assertTrue( Queues::update( (int) $queues[0]['id'], array( 'position' => 9 ) ) );
		self::assertTrue( Services::update( (int) $services[0]['id'], array( 'position' => 9 ) ) );
		$desk = (int) Desks::where( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) )[0]['id'];
		self::assertTrue( Desks::setQueues( $desk, array( (int) $queues[0]['id'], (int) $queues[1]['id'] ) ) );
		self::assertTrue( Desks::setModes( $desk, array( (int) $services[0]['id'] => Desks::MODE_NONE, (int) $services[1]['id'] => Desks::MODE_PRIORITY ) ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 5, 'opens' => '08:00', 'closes' => '12:00', 'last_issue' => '11:00' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- hours of a queue that is gone, which the model would refuse.
		$wpdb->insert( Schema::table( Schema::HOURS ), array( 'location_id' => $this->location, 'queue_id' => 999999, 'weekday' => 0, 'opens' => '08:00:00', 'closes' => '09:00:00', 'last_issue' => '08:30:00' ) );

		$file  = LocationFile::export( $this->location, '2099-01-02' );
		self::assertIsArray( $file );
		$desk2 = $file['desks'][1];
		self::assertSame( array( 'queue:1', 'queue:2' ), $desk2['queues'] );
		self::assertSame( array( 'service:1', 'service:3' ), array_keys( $desk2['modes'] ) );
		self::assertSame(
			array( array( null, 1 ), array( null, 2 ), array( null, 5 ), array( 'queue:1', 3 ) ),
			array_map( static fn( array $line ): array => array( $line['queue'], $line['weekday'] ), $file['hours'] ),
			'The location\'s hours by weekday, then each queue\'s; a queue that is gone leaves its hours out.'
		);
		self::assertSame( array( array( 'day' => '2099-01-02', 'label' => 'Inventory' ) ), $file['closures'], 'A closure on the day of the export travels.' );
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

	/**
	 * Answer every outgoing request with an empty page.
	 *
	 * @return array<string, mixed>
	 */
	public static function page(): array {
		return array(
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => '<html><head><title>News</title></head></html>',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Add an item to the fixture location.
	 *
	 * @param array<string, mixed> $data Columns.
	 */
	private function item( array $data ): int {
		$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $data ) );
		self::assertIsInt( $id, $id instanceof WP_Error ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * The fixture's content: an image (a file), a chosen post, a text kept
	 * under a ticker, a page with a card image and a ticker of two categories, one of which the
	 * importing site will not have.
	 *
	 * @return array{image: int, text: int, page: int, ticker: int}
	 */
	private function content(): array {
		$image  = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$post   = self::factory()->post->create( array( 'post_title' => 'News' ) );
		$kept   = self::factory()->category->create( array( 'slug' => 'kept' ) );
		$gone   = self::factory()->category->create( array( 'slug' => 'gone' ) );
		$items  = array(
			'image' => $this->item( array( 'kind' => ContentItems::KIND_IMAGE, 'attachment_id' => $image, 'position' => 0, 'caption_title' => 'Welcome' ) ),
		);
		$this->item( array( 'kind' => ContentItems::KIND_POST, 'post_id' => $post, 'position' => 1 ) );
		$items['text']   = $this->item( array( 'kind' => ContentItems::KIND_TEXT, 'caption_title' => 'Opening soon', 'position' => 2, 'weekdays' => 62 ) );
		$items['page']   = $this->item( array( 'kind' => ContentItems::KIND_PAGE, 'url' => 'https://news.example/', 'card_image' => $image, 'position' => 3 ) );
		$items['ticker'] = $this->item(
			array(
				'kind'            => ContentItems::KIND_TICKER,
				'post_count'      => 3,
				'post_categories' => $kept . ',' . $gone,
				'ticker_under'    => ContentItems::UNDER_ITEMS,
				'ticker_items'    => $items['image'] . ',' . $items['text'],
				'position'        => 4,
			)
		);
		return $items;
	}

	public function test_the_content_that_works_anywhere_travels_and_the_rest_is_named(): void {
		add_filter( 'pre_http_request', array( self::class, 'page' ) );
		$this->content();
		$file = $this->file();

		self::assertSame( array( 'content:1', 'content:2', 'content:3' ), array_column( $file['content'], 'key' ) );
		self::assertSame( array( ContentItems::KIND_TEXT, ContentItems::KIND_PAGE, ContentItems::KIND_TICKER ), array_column( $file['content'], 'kind' ) );
		self::assertSame( array( ContentFile::LEFT_FILE, ContentFile::LEFT_POST ), array_column( $file['content_left_out'], 'reason' ) );
		self::assertSame( 'Welcome', $file['content_left_out'][0]['title'] );
		self::assertSame( array(), $file['content'][0]['dropped'] );
		self::assertSame( array( ContentFile::DROPPED_CARD ), $file['content'][1]['dropped'], 'A card image is a file of this site.' );
		self::assertSame( array( 'content:1' ), $file['content'][2]['ticker_items'], 'The ticker keeps the item that travels and drops the image.' );
		self::assertSame( array( 'kept', 'gone' ), $file['content'][2]['post_categories'], 'A category travels by its slug.' );
		$keys = self::keys( $file['content'] );
		foreach ( array( 'id', 'location_id', 'attachment_id', 'post_id', 'card_image', 'subtitle_id', 'panels' ) as $forbidden ) {
			self::assertNotContains( $forbidden, $keys, $forbidden );
		}

		wp_delete_term( (int) get_term_by( 'slug', 'gone', 'category' )->term_id, 'category' );
		$read = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read );
		self::assertSame( 3, LocationFile::counts( $read )['content'] );
		$notes = implode( "\n", LocationFile::notes( $read ) );
		self::assertStringContainsString( 'Welcome: not imported', $notes );
		self::assertStringContainsString( 'https://news.example/: imported without its card image.', $notes );
		self::assertStringContainsString( 'no category gone', $notes );

		$copy = LocationFile::import( $read, 'North' );
		self::assertIsInt( $copy );
		$items = ContentItems::forLocation( $copy );
		self::assertSame( array( 'Opening soon', '', '' ), array_column( $items, 'caption_title' ) );
		self::assertSame( 62, $items[0]['weekdays'], 'The schedule travels.' );
		self::assertNull( $items[1]['card_image'] );
		self::assertSame( 'https://news.example/', $items[1]['url'] );
		self::assertSame( array( $items[0]['id'] ), ContentItems::tickerItems( $items[2] ), 'The ticker points at the new item.' );
		self::assertSame( array( (int) get_term_by( 'slug', 'kept', 'category' )->term_id ), ContentItems::categoryIds( $items[2] ) );
	}

	public function test_an_item_this_site_refuses_undoes_the_whole_import(): void {
		add_filter( 'pre_http_request', array( self::class, 'page' ) );
		$this->content();
		$file                          = $this->file();
		$file['content'][1]['url']     = 'not an address';
		$read                          = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read );
		$before = $this->rows();
		$items  = count( ContentItems::where( array() ) );

		$copy = LocationFile::import( $read, 'Broken' );
		self::assertInstanceOf( WP_Error::class, $copy );
		self::assertStringContainsString( 'not an address', $copy->get_error_message(), 'The refusal names the item.' );
		self::assertSame( $before, $this->rows() );
		self::assertSame( $items, count( ContentItems::where( array() ) ), 'The items written before the refusal are gone with the location.' );
	}

	/**
	 * Content parts a reader must refuse.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function refused_content(): array {
		return array(
			'not a list'        => array( array( 'a' => array() ) ),
			'a key out of form' => array( array( array( 'key' => 'item:1', 'kind' => 'text' ) ) ),
			'a key twice'       => array( array( array( 'key' => 'content:1', 'kind' => 'text' ), array( 'key' => 'content:1', 'kind' => 'text' ) ) ),
			'an unknown kind'   => array( array( array( 'key' => 'content:1', 'kind' => 'hologram' ) ) ),
			'a nested value'    => array( array( array( 'key' => 'content:1', 'kind' => 'text', 'caption_title' => array( 'x' ) ) ) ),
			'a dangling ticker' => array( array( array( 'key' => 'content:1', 'kind' => 'ticker', 'ticker_items' => array( 'content:9' ) ) ) ),
			'a category id'     => array( array( array( 'key' => 'content:1', 'kind' => 'ticker', 'post_categories' => array( 4 ) ) ) ),
		);
	}

	/**
	 * @dataProvider refused_content
	 *
	 * @param mixed $content The file's `content`.
	 */
	public function test_a_damaged_content_part_is_refused( mixed $content ): void {
		$file            = $this->file();
		$file['content'] = $content;
		$read            = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertInstanceOf( WP_Error::class, $read );
		self::assertStringContainsString( '"content"', $read->get_error_message() );
	}

	public function test_a_file_without_content_still_reads(): void {
		$file = $this->file();
		unset( $file['content'], $file['content_left_out'] );
		$read = LocationFile::read( (string) wp_json_encode( $file ) );
		self::assertIsArray( $read );
		self::assertSame( array(), $read['content'] );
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
