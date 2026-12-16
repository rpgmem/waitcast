<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Issuer\Display;
use WaitCast\Model\Holidays;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Panel\Config;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WaitCast\Panel\Signal;
use WaitCast\Panel\Weather;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The change signal a panel reads between its polls (#450): where it lives,
 * what it holds and which writes move it.
 *
 * @covers \WaitCast\Panel\Signal
 * @covers \WaitCast\Rest\PanelController
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Panel\Weather
 * @covers \WaitCast\Rest\ContentController
 * @covers \WaitCast\Model\Devices
 */
final class PanelSignalTest extends WP_UnitTestCase {

	private int $location;
	private int $other;
	private int $service;
	private int $desk;
	private int $operator;
	private int $panel;
	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel = (int) $claim['device']['id'];
		$this->token = $claim['token'];
		$this->clear();
	}

	public function tear_down(): void {
		$this->clear();
		parent::tear_down();
	}

	/**
	 * Empty the folder and what this request marked.
	 */
	private function clear(): void {
		Signal::flush();
		$files = glob( Signal::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			unlink( $file );
		}
	}

	/**
	 * What a location's file holds, null when there is none.
	 */
	private function said( int $location ): ?string {
		$file = Signal::path() . '/' . Signal::name( $location ) . '.txt';
		return file_exists( $file ) ? (string) file_get_contents( $file ) : null;
	}

	private function poll(): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_name_is_a_keyed_hash_of_the_location_and_nothing_else(): void {
		$name = Signal::name( $this->location );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $name );
		self::assertSame( substr( Encryption::hash( 'location:' . $this->location, 'signal' ), 0, 32 ), $name );
		self::assertNotSame( $name, Signal::name( $this->other ) );
		// The name is the keyed hash and nothing else, which the assertion
		// above proves; a check that the id's digits are absent from it was
		// random, since a hash holds any three digits about once in a
		// hundred locations.
		self::assertNotSame( md5( 'location:' . $this->location ), $name, 'The name is keyed, never a plain hash of the id.' );
	}

	public function test_the_file_holds_the_moment_of_the_change_only(): void {
		$before = (int) floor( microtime( true ) * 1000 );
		self::assertTrue( Signal::write( $this->location ) );
		$said = (string) $this->said( $this->location );
		self::assertMatchesRegularExpression( '/^\d+$/', $said );
		self::assertGreaterThanOrEqual( $before, (int) $said );
		self::assertFileExists( Signal::path() . '/index.php', 'A server that lists folders lists nothing.' );
	}

	public function test_a_ticket_issued_or_called_moves_its_own_location_only(): void {
		Signal::write( $this->other );
		$other = $this->said( $this->other );

		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		self::assertNull( $this->said( $this->location ), 'Nothing is written before the end of the request.' );
		Signal::flush();
		$first = $this->said( $this->location );
		self::assertNotNull( $first );
		self::assertSame( $other, $this->said( $this->other ), 'Another location is left alone.' );

		usleep( 2000 );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator ) );
		Signal::flush();
		self::assertNotSame( $first, $this->said( $this->location ), 'A call moves it again.' );
		self::assertSame( $other, $this->said( $this->other ) );
	}

	public function test_a_message_moves_its_panels_location_and_the_settings_every_location(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertIsArray( Messages::send( array( $this->panel ), 'Notice', 'Text', 5, 'admin', time() ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNull( $this->said( $this->other ), 'A message to one panel leaves the other locations alone.' );

		$this->clear();
		self::assertIsArray( Messages::send( array( $this->panel ), 'Notice', 'Another', 5, 'admin', time() ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'A message replacing another moves it again.' );

		$this->clear();
		Messages::end( $this->panel, time() );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'Ending it moves it again.' );
		self::assertNull( $this->said( $this->other ) );

		$this->clear();
		update_option( 'waitcast_settings', array( 'panel_names' => true ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNotNull( $this->said( $this->other ) );
	}

	public function test_an_emergency_moves_only_the_locations_it_reaches(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$notice = Emergency::sendToPanels( array( $this->panel ), Emergency::DEFAULT_LEVEL, 'Leave', 'Now', 5, time() );
		self::assertIsArray( $notice );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNull( $this->said( $this->other ), 'A notice to one panel leaves the other locations alone.' );

		$this->clear();
		self::assertIsArray( Emergency::send( $this->other, Emergency::DEFAULT_LEVEL, 'Leave', 'Now', 5, time() ) );
		Signal::flush();
		self::assertNull( $this->said( $this->location ), 'A notice to a location leaves the others alone.' );
		self::assertNotNull( $this->said( $this->other ) );

		$this->clear();
		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, Emergency::DEFAULT_LEVEL, 'Leave', 'Now', 5, time() ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNotNull( $this->said( $this->other ) );
	}

	public function test_a_forecast_moves_the_locations_at_its_coordinates_only(): void {
		self::assertTrue( Locations::update( $this->location, array( 'latitude' => '-23.55', 'longitude' => '-46.63' ) ) );
		$this->clear();
		$key = Weather::keyOf( Locations::find( $this->location ) );
		self::assertNotNull( $key );
		update_option( Weather::OPTION, array( $key => array( 'fetched_at' => time() ) ), false );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNull( $this->said( $this->other ) );
	}

	public function test_a_panels_configuration_and_a_service_move_it(): void {
		self::assertIsArray( Config::save( $this->panel, Config::defaults() ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNull( $this->said( $this->other ), 'A panel names its own location.' );

		$this->clear();
		Services::update( $this->service, array( 'name' => 'Transfers' ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
	}

	public function test_a_devices_health_moves_nothing(): void {
		Devices::seen( $this->panel, time() + DAY_IN_SECONDS, 60 );
		Signal::flush();
		self::assertNull( $this->said( $this->location ), 'A device seen every minute would wake every panel.' );
	}

	public function test_an_issuers_settings_move_its_own_location_only(): void {
		$issuer = $this->issuer( $this->location );
		self::assertTrue( Display::save( $issuer, array( Display::BOOKING_CARD => false ), null ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'An issuer sees its settings within a read of the file (#520).' );
		self::assertNull( $this->said( $this->other ) );

		$this->clear();
		self::assertTrue( Display::save( $issuer, array( Display::BOOKING_CARD => false ), null ) );
		Signal::flush();
		self::assertNull( $this->said( $this->location ), 'A save that changes nothing moves nothing.' );
	}

	public function test_an_issuer_moved_or_revoked_moves_both_locations(): void {
		$issuer = $this->issuer( $this->location );
		self::assertTrue( Devices::update( $issuer, array( 'location_id' => $this->other ) ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'The location it left.' );
		self::assertNotNull( $this->said( $this->other ), 'The location it is at.' );

		$this->clear();
		self::assertTrue( Pairing::revoke( $issuer, 1, time() ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->other ) );
		self::assertNull( $this->said( $this->location ) );
	}

	public function test_a_device_label_health_or_token_moves_nothing(): void {
		$issuer = $this->issuer( $this->location );
		self::assertTrue( Devices::update( $issuer, array( 'label' => 'Lobby' ) ) );
		Devices::report( $issuer, '{}', time() );
		Devices::offer( $issuer, str_repeat( 'a', 64 ) );
		Devices::promote( $issuer, str_repeat( 'a', 64 ), time() );
		Signal::flush();
		self::assertNull( $this->said( $this->location ), 'What a device writes every few minutes wakes no screen.' );
	}

	public function test_the_priority_levels_move_every_location(): void {
		$tiers = PriorityTiers::all();
		$tiers[0]['name'] = 'Changed';
		PriorityTiers::save( $tiers );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'The issuer and the panels draw the levels (#520).' );
		self::assertNotNull( $this->said( $this->other ) );
	}

	public function test_a_holiday_added_or_removed_moves_every_location(): void {
		self::assertTrue( Holidays::add( '2031-01-01', Holidays::KIND_HOLIDAY, 'New Year' ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'A holiday closes every location (#526).' );
		self::assertNotNull( $this->said( $this->other ) );

		$this->clear();
		self::assertTrue( Holidays::remove( '2031-01-01' ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNotNull( $this->said( $this->other ) );
	}

	public function test_free_form_certificates_holidays_move_every_location(): void {
		update_option( Holidays::FFC_OPTION, array( array( 'date' => '2031-01-01', 'description' => 'New Year' ) ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'FFC\'s global holidays are in force while it is active (#526).' );
		self::assertNotNull( $this->said( $this->other ) );
	}

	public function test_the_general_call_order_moves_every_location(): void {
		$order          = CallOrder::general();
		$order['ratio'] = 3;
		CallOrder::saveGeneral( $order );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ), 'The call order sorts a panel\'s next tickets (#532).' );
		self::assertNotNull( $this->said( $this->other ) );
	}

	/**
	 * A paired issuer's id, with this request's marks cleared.
	 *
	 * @param int $location Location id.
	 */
	private function issuer( int $location ): int {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->clear();
		return (int) $claim['device']['id'];
	}

	public function test_the_route_names_the_file_and_the_heartbeat(): void {
		$answer = $this->poll();
		self::assertSame( 200, $answer->get_status() );
		$headers = $answer->get_headers();
		self::assertSame( (string) Signal::HEARTBEAT, $headers[ Signal::HEARTBEAT_HEADER ] );
		$uploads = wp_upload_dir( null, false );
		self::assertSame( $uploads['baseurl'] . '/' . Signal::FOLDER . '/' . Signal::name( $this->location ) . '.txt', $headers[ Signal::HEADER ] );
		self::assertNotNull( $this->said( $this->location ), 'The first ask writes the file it names.' );
	}

	public function test_the_route_names_no_file_on_another_host(): void {
		$cdn = static function ( array $uploads ): array {
			$uploads['baseurl'] = 'https://cdn.example.net/uploads';
			return $uploads;
		};
		add_filter( 'upload_dir', $cdn );
		$headers = $this->poll()->get_headers();
		remove_filter( 'upload_dir', $cdn );
		self::assertArrayNotHasKey( Signal::HEADER, $headers, 'A file the panel could not fetch is not offered.' );
		self::assertArrayNotHasKey( Signal::HEARTBEAT_HEADER, $headers );
	}

	/**
	 * What a location's content file holds, null when there is none.
	 */
	private function contentSaid( int $location ): ?string {
		$file = Signal::path() . '/' . Signal::name( $location, Signal::CONTENT ) . '.txt';
		return file_exists( $file ) ? (string) file_get_contents( $file ) : null;
	}

	public function test_the_content_file_is_another_file(): void {
		self::assertNotSame( Signal::name( $this->location ), Signal::name( $this->location, Signal::CONTENT ) );
		self::assertSame( 32, strlen( Signal::name( $this->location, Signal::CONTENT ) ) );
	}

	public function test_a_ticket_moves_the_board_and_an_item_the_content_only(): void {
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNull( $this->contentSaid( $this->location ), 'A ticket leaves the content file alone.' );

		$this->clear();
		self::assertIsInt( ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_PAGE, 'url' => 'https://example.org/news' ) ) );
		Signal::flush();
		self::assertNotNull( $this->contentSaid( $this->location ) );
		self::assertNull( $this->said( $this->location ), 'An item leaves the board file alone.' );
	}

	public function test_a_location_moves_both(): void {
		self::assertTrue( Locations::update( $this->location, array( 'name' => 'Front desk' ) ) );
		Signal::flush();
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNotNull( $this->contentSaid( $this->location ) );
	}

	public function test_a_published_post_moves_the_content_and_a_draft_does_not(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_update_post( array( 'ID' => $draft, 'post_title' => 'Still a draft' ) );
		update_post_meta( $draft, '_edit_lock', time() . ':1' );
		Signal::flush();
		self::assertNull( $this->contentSaid( $this->location ), 'A draft reaches no panel.' );

		wp_publish_post( $draft );
		Signal::flush();
		$published = $this->contentSaid( $this->location );
		self::assertNotNull( $published, 'Publishing moves it.' );

		$this->clear();
		wp_update_post( array( 'ID' => $draft, 'post_title' => 'Edited' ) );
		Signal::flush();
		self::assertNotNull( $this->contentSaid( $this->location ), 'Editing a published post moves it.' );

		$this->clear();
		update_post_meta( $draft, '_edit_lock', time() . ':1' );
		Signal::flush();
		self::assertNull( $this->contentSaid( $this->location ), 'The edit lock does not.' );

		$this->clear();
		wp_trash_post( $draft );
		Signal::flush();
		self::assertNotNull( $this->contentSaid( $this->location ), 'Unpublishing moves it.' );
		self::assertNull( $this->said( $this->location ), 'A post leaves the board alone.' );
	}

	public function test_a_files_metadata_moves_the_content(): void {
		$file = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->clear();
		update_post_meta( $file, '_wp_attachment_metadata', array( 'width' => 10 ) );
		Signal::flush();
		self::assertNotNull( $this->contentSaid( $this->location ) );
	}

	public function test_the_manifest_names_the_content_file_and_its_heartbeat(): void {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel/content' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		$headers = $response->get_headers();
		self::assertStringEndsWith( '/' . Signal::FOLDER . '/' . Signal::name( $this->location, Signal::CONTENT ) . '.txt', $headers[ Signal::HEADER ] );
		self::assertSame( (string) Signal::CONTENT_HEARTBEAT, $headers[ Signal::HEARTBEAT_HEADER ] );
	}

	public function test_a_file_no_location_names_is_pruned(): void {
		Signal::write( $this->location );
		$stale = Signal::path() . '/0123456789abcdef0123456789abcdef.txt';
		file_put_contents( $stale, '1' );
		Locations::update( $this->location, array( 'name' => 'Front desk' ) );
		Signal::flush();
		self::assertFileDoesNotExist( $stale );
		self::assertNotNull( $this->said( $this->location ) );
		self::assertNotNull( $this->contentSaid( $this->location ), 'The content file stays.' );
		self::assertFileExists( Signal::path() . '/index.php' );
	}
}
