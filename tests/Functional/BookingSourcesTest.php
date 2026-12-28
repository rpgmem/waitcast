<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use RuntimeException;
use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\LocationStructure;
use WaitCast\Bookings\Sources;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\QueueChoice;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\Reinforcement;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Bookings as a source of tickets (#56): the registry other plugins join, the
 * issuer's two booking routes, the attendance told on finish and the calendar
 * a service links to.
 *
 * @covers \WaitCast\Bookings\Sources
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Rest\IssuerController
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Admin\LocationStructure
 */
final class BookingSourcesTest extends WP_UnitTestCase {

	/**
	 * The references the fake source was told were attended.
	 *
	 * @var list<string>
	 */
	public static array $attended = array();

	/**
	 * Keys the fake source adds to its default booking, such as `user`.
	 *
	 * @var array<string, mixed>
	 */
	public static array $extra = array();

	private int $location;
	private int $queue;
	private int $service;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		self::$attended = array();
		self::$extra    = array();
		Sources::reset();
		add_action( Sources::ACTION, array( self::class, 'register' ), 10, 2 );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id'      => $this->location,
				'queue_id'         => $this->queue,
				'name'             => 'Enrolment',
				'position'         => 1,
				'booking_calendar' => 'fake:7',
			)
		);
		$this->other    = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $this->queue,
				'name'           => 'Records',
				'prefix_general' => 'B',
				'position'       => 2,
			)
		);
	}

	public function tear_down(): void {
		remove_all_actions( Sources::ACTION );
		Sources::reset();
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * The fake source, and registrations the registry must ignore.
	 *
	 * @param Sources $sources The registry.
	 * @param int     $api     The contract's version.
	 */
	public static function register( Sources $sources, int $api ): void {
		if ( Sources::API_VERSION !== $api ) {
			return;
		}
		$sources->add(
			'fake',
			array(
				'label'     => 'Fake Bookings',
				'calendars' => array( self::class, 'calendars' ),
				'resolve'   => array( self::class, 'resolve' ),
				'attended'  => array( self::class, 'attended' ),
			)
		);
		$sources->add(
			'broken',
			array(
				'label'     => 'Broken',
				'calendars' => static function (): array {
					throw new RuntimeException( 'down' );
				},
				'resolve'   => static fn(): mixed => null,
				'attended'  => static function (): void {},
			)
		);
	}

	/**
	 * The fake source's calendars, with entries the registry drops.
	 *
	 * @return array<string, string>
	 */
	public static function calendars(): array {
		return array(
			'7'        => 'Enrolment <b>desk</b>',
			'8'        => 'Records',
			'bad ref!' => 'Dropped',
			'9'        => '  ',
		);
	}

	/**
	 * Claim `fake:<case>`, answering each case the issuer must handle.
	 *
	 * @param string $scanned The text read.
	 * @param int    $now     The moment.
	 * @return array<string, mixed>|WP_Error|null
	 */
	public static function resolve( string $scanned, int $now ): array|WP_Error|null {
		if ( ! str_starts_with( $scanned, 'fake:' ) ) {
			return null;
		}
		$today = (string) wp_date( 'Y-m-d', $now );
		$case  = substr( $scanned, 5 );
		switch ( $case ) {
			case 'refused':
				return new WP_Error( 'cancelled', 'This booking was cancelled.' );
			case 'throws':
				throw new RuntimeException( 'database gone' );
			case 'malformed':
				return array(
					'ref'      => '1',
					'name'     => 'Maria Silva',
					'calendar' => '7',
					'day'      => '2026-02-30',
				);
			case 'tomorrow':
				return array(
					'ref'      => '2',
					'name'     => 'Maria Silva',
					'calendar' => '7',
					'day'      => (string) wp_date( 'Y-m-d', $now + DAY_IN_SECONDS ),
				);
			case 'unlinked':
				return array(
					'ref'      => '3',
					'name'     => 'José Santos',
					'calendar' => '99',
					'day'      => $today,
				);
			case 'boom':
				return array(
					'ref'      => 'boom',
					'name'     => 'Ana Souza',
					'calendar' => '7',
					'day'      => $today,
				);
			default:
				return self::$extra + array(
					'ref'      => '42',
					'name'     => '  Maria <i>Aparecida</i> Silva ',
					'calendar' => '7',
					'day'      => $today,
				);
		}
	}

	/**
	 * Record an attendance; `boom` fails as a source might.
	 *
	 * @param string $ref The booking.
	 */
	public static function attended( string $ref ): void {
		if ( 'boom' === $ref ) {
			throw new RuntimeException( 'cannot write' );
		}
		self::$attended[] = $ref;
	}

	/**
	 * A paired issuer's token.
	 *
	 * @param int|null $location Location id.
	 */
	private function token( ?int $location = null ): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $location ?? $this->location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return $claim['token'];
	}

	/**
	 * Dispatch a POST as a device.
	 *
	 * @param string               $route  Route under the namespace.
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $route, string $token, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Read a code at the issuer.
	 *
	 * @param string $token The device's token.
	 * @param string $code  The code.
	 */
	private function read( string $token, string $code ): WP_REST_Response {
		return $this->call( '/issuer/booking', $token, array( 'code' => $code ) );
	}

	/**
	 * Issue a booking's ticket.
	 *
	 * @param string   $token   The device's token.
	 * @param string   $code    The code.
	 * @param int|null $service Service id.
	 */
	private function take( string $token, string $code, ?int $service = null ): WP_REST_Response {
		return $this->call(
			'/issuer/booking/ticket',
			$token,
			array(
				'code'    => $code,
				'service' => $service ?? $this->service,
				'type'    => TicketService::TYPE_GENERAL,
			)
		);
	}

	/**
	 * The error code of a response.
	 *
	 * @param WP_REST_Response $response The response.
	 */
	private static function code( WP_REST_Response $response ): string {
		$data = $response->get_data();
		return is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
	}

	/**
	 * The references of every ticket born from a booking.
	 *
	 * @return list<string>
	 */
	private static function bookingRefs(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the test reads the plugin's own table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT source_ref FROM %i WHERE source = %s ORDER BY id', Schema::table( Schema::TICKETS ), TicketService::SOURCE_BOOKING ) );
	}

	public function test_only_well_formed_sources_register_and_the_action_runs_once(): void {
		$runs = 0;
		add_action(
			Sources::ACTION,
			static function ( Sources $sources ) use ( &$runs ): void {
				++$runs;
				$callable = static fn(): mixed => null;
				$good     = array(
					'label'     => 'Other',
					'calendars' => $callable,
					'resolve'   => $callable,
					'attended'  => $callable,
				);
				self::assertFalse( $sources->add( 'Bad Id', $good ), 'an id outside the pattern' );
				self::assertFalse( $sources->add( 'fake', $good ), 'an id already taken' );
				self::assertFalse( $sources->add( 'nolabel', array( 'label' => ' ' ) + $good ) );
				self::assertFalse( $sources->add( 'nocall', array( 'resolve' => 'not_a_function_here' ) + $good ) );
				self::assertTrue( $sources->add( 'other', $good ) );
			},
			20
		);
		self::assertSame( array( 'fake', 'broken', 'other' ), array_keys( Sources::all() ) );
		Sources::all();
		self::assertSame( 1, $runs );
	}

	public function test_calendars_are_prefixed_by_their_source_and_bad_entries_dropped(): void {
		self::assertSame(
			array(
				'fake:7' => 'Fake Bookings: Enrolment desk',
				'fake:8' => 'Fake Bookings: Records',
			),
			Sources::calendars(),
			'a failing source adds none'
		);
	}

	public function test_a_source_answers_each_case_as_the_issuer_needs(): void {
		$booking = Sources::resolve( ' fake:ok ', time() );
		self::assertIsArray( $booking );
		self::assertSame( 'fake', $booking['source'] );
		self::assertSame( '42', $booking['ref'] );
		self::assertSame( 'Maria Aparecida Silva', $booking['name'], 'the name is cleaned as text' );

		foreach ( array(
			''               => 'waitcast_booking_unknown',
			'https://x.test' => 'waitcast_booking_unknown',
			'fake:refused'   => 'waitcast_booking_refused',
			'fake:throws'    => 'waitcast_booking_failed',
			'fake:malformed' => 'waitcast_booking_failed',
		) as $scanned => $code ) {
			$error = Sources::resolve( (string) $scanned, time() );
			self::assertInstanceOf( WP_Error::class, $error, (string) $scanned );
			self::assertSame( $code, $error->get_error_code(), (string) $scanned );
		}
		$refused = Sources::resolve( 'fake:refused', time() );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'This booking was cancelled.', $refused->get_error_message(), 'the source says why' );
	}

	public function test_the_issuer_offers_a_booking_only_while_a_source_is_registered(): void {
		$token   = $this->token();
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/issuer' );
		$request->set_header( DeviceAuth::HEADER, $token );
		self::assertTrue( rest_get_server()->dispatch( $request )->get_data()['bookings'] );

		remove_all_actions( Sources::ACTION );
		Sources::reset();
		self::assertFalse( rest_get_server()->dispatch( $request )->get_data()['bookings'], 'with no source, the issuer offers no booking' );
	}

	public function test_reading_a_booking_suggests_the_linked_service_and_lists_every_one(): void {
		$token  = $this->token();
		$linked = $this->read( $token, 'fake:ok' );
		self::assertSame( 200, $linked->get_status() );
		self::assertSame( 'Maria A. S.', $linked->get_data()['name'], 'the name is shown abbreviated' );
		self::assertSame( $this->service, $linked->get_data()['service'] );
		self::assertSame( array( $this->service, $this->other ), array_column( $linked->get_data()['services'], 'id' ) );

		$unlinked = $this->read( $token, 'fake:unlinked' );
		self::assertSame( 200, $unlinked->get_status(), 'a booking without a linked service is never refused' );
		self::assertNull( $unlinked->get_data()['service'] );

		Services::update( $this->other, array( 'booking_calendar' => 'fake:7' ) );
		self::assertNull( $this->read( $token, 'fake:ok' )->get_data()['service'], 'two linked services: the person chooses' );
	}

	public function test_a_booking_gives_one_ticket_under_its_own_name(): void {
		$token  = $this->token();
		$issued = $this->take( $token, 'fake:ok' );
		self::assertSame( 201, $issued->get_status() );
		self::assertSame( 'A001', $issued->get_data()['code'] );
		self::assertSame( array( 'fake:42' ), self::bookingRefs() );

		$again = $this->take( $token, 'fake:ok', $this->other );
		self::assertSame( 400, $again->get_status() );
		self::assertSame( 'waitcast_booking_used', self::code( $again ) );
		self::assertSame( 'waitcast_booking_used', self::code( $this->read( $token, 'fake:ok' ) ) );
	}

	public function test_a_booking_is_refused_for_another_day_a_source_refusal_or_an_alien_service(): void {
		$token = $this->token();
		self::assertSame( 'waitcast_booking_day', self::code( $this->read( $token, 'fake:tomorrow' ) ) );
		self::assertSame( 'waitcast_booking_refused', self::code( $this->take( $token, 'fake:refused' ) ) );
		self::assertSame( 'waitcast_booking_unknown', self::code( $this->read( $token, 'not a booking' ) ) );

		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue     = (int) Queues::insert(
			array(
				'location_id' => $elsewhere,
				'name'        => 'Annex',
			)
		);
		$alien     = (int) Services::insert(
			array(
				'location_id' => $elsewhere,
				'queue_id'    => $queue,
				'name'        => 'Annex',
			)
		);
		self::assertSame( 'waitcast_unavailable', self::code( $this->take( $token, 'fake:ok', $alien ) ) );
		self::assertSame( array(), self::bookingRefs() );
	}

	public function test_a_booking_offers_and_issues_only_for_the_issuers_queues(): void {
		$token = $this->token();
		$side  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Side',
			)
		);
		$aside = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $side,
				'name'           => 'Aside',
				'prefix_general' => 'C',
				'position'       => 3,
			)
		);
		$issuer = Devices::where( array( 'kind' => Devices::KIND_ISSUER ) );
		self::assertTrue( QueueChoice::save( (int) end( $issuer )['id'], array( $this->queue ) ) );

		self::assertSame( array( $this->service, $this->other ), array_column( $this->read( $token, 'fake:ok' )->get_data()['services'], 'id' ), 'a queue the issuer does not issue for is not offered (#799)' );
		self::assertSame( 'waitcast_unavailable', self::code( $this->take( $token, 'fake:ok', $aside ) ) );
		self::assertSame( array(), self::bookingRefs() );
	}

	public function test_reading_a_code_counts_against_the_issuers_rate(): void {
		Settings::update( array( 'issue_rate' => 2 ) );
		$token = $this->token();
		self::assertSame( 'waitcast_booking_unknown', self::code( $this->read( $token, 'guess-1' ) ) );
		self::assertSame( 200, $this->read( $token, 'fake:ok' )->get_status() );
		$limited = $this->read( $token, 'fake:ok' );
		self::assertSame( 429, $limited->get_status() );
		self::assertSame( 'waitcast_rate_limited', self::code( $limited ) );
	}

	/**
	 * A booking's ticket called at an open desk.
	 *
	 * @param string $code The code.
	 * @return array{0: int, 1: int} Ticket and desk.
	 */
	private function called( string $code ): array {
		self::assertSame( 201, $this->take( $this->token(), $code )->get_status() );
		$desk = Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk',
				'is_open'     => true,
			)
		);
		self::assertIsInt( $desk );
		$ticket = TicketService::callNext( $desk, 1 );
		self::assertIsArray( $ticket );
		return array( (int) $ticket['id'], $desk );
	}

	public function test_finishing_tells_the_source_once_and_absent_tells_nothing(): void {
		list( $ticket, $desk ) = $this->called( 'fake:ok' );
		self::assertIsArray( TicketService::finish( $ticket, $desk ) );
		self::assertInstanceOf( WP_Error::class, TicketService::finish( $ticket, $desk ) );
		self::assertSame( array( '42' ), self::$attended );

		$token = $this->token();
		self::assertSame( 'waitcast_booking_used', self::code( $this->read( $token, 'fake:ok' ) ), 'a served booking stays used' );
	}

	public function test_an_absent_booking_records_nothing_and_can_be_used_again(): void {
		list( $ticket, $desk ) = $this->called( 'fake:ok' );
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		self::assertIsArray( TicketService::absent( $ticket, $desk ) );
		self::assertSame( array(), self::$attended );
		self::assertSame( 200, $this->read( $this->token(), 'fake:ok' )->get_status() );
	}

	public function test_a_failing_source_never_stops_the_finish(): void {
		list( $ticket, $desk ) = $this->called( 'fake:boom' );
		$finished              = TicketService::finish( $ticket, $desk );
		self::assertIsArray( $finished );
		self::assertSame( TicketService::STATUS_FINISHED, $finished['status'] );

		Sources::attended( 'nosuch:1' );
		Sources::attended( 'no-separator' );
		Sources::attended( 'fake:bad ref!' );
		self::assertSame( array(), self::$attended, 'a reference no source owns is left alone' );
	}

	public function test_a_service_links_to_a_listed_calendar_on_the_location_screen(): void {
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$row                  = static fn( string $calendar ): array => array(
			'name'             => 'Enrolment',
			'queue_id'         => '0',
			'prefix_general'   => 'A',
			'position'         => '1',
			'active'           => '1',
			'booking_calendar' => $calendar,
		);
		$post                 = function ( string $calendar ) use ( $row ): ?string {
			$fields                       = $row( $calendar );
			$fields['queue_id']           = (string) $this->queue;
			return LocationsPage::process(
				array(
					'waitcast_action' => 'save_queues',
					'location'        => (string) $this->location,
					'services'        => array( $this->service => $fields ),
				)
			);
		};

		self::assertNotNull( $post( 'fake:8' ) );
		self::assertSame( 'fake:8', Services::find( $this->service )['booking_calendar'] ?? null );

		self::assertNull( $post( 'fake:999' ), 'a calendar no source lists is refused' );
		self::assertSame( 'fake:8', Services::find( $this->service )['booking_calendar'] ?? null );

		Services::update( $this->service, array( 'booking_calendar' => 'gone:1' ) );
		$calendars = LocationStructure::calendars( LocationStructure::queues( $this->location ) );
		self::assertArrayHasKey( 'gone:1', $calendars, 'a stored link no longer offered stays selectable' );
		self::assertNotNull( $post( 'gone:1' ), 'keeping the stored link is not refused' );
		self::assertNotNull( $post( '' ) );
		self::assertSame( '', Services::find( $this->service )['booking_calendar'] ?? null );
	}

	public function test_the_select_is_printed_only_while_a_source_offers_calendars(): void {
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$render = function (): string {
			$_GET = array(
				'page'     => Menu::SLUG,
				'section'  => Menu::LOCATIONS,
				'location' => (string) $this->location,
				'tab'      => LocationsPage::TAB_QUEUES,
			);
			ob_start();
			LocationsPage::render();
			return (string) ob_get_clean();
		};
		$html = $render();
		self::assertStringContainsString( '[booking_calendar]', $html );
		self::assertStringContainsString( 'Fake Bookings: Enrolment desk', $html );
		self::assertStringNotContainsString( '<b>desk</b>', $html );

		remove_all_actions( Sources::ACTION );
		Sources::reset();
		Services::update( $this->service, array( 'booking_calendar' => '' ) );
		self::assertStringNotContainsString( '[booking_calendar]', $render() );
	}

	/**
	 * The account of the ticket born from `fake:ok`.
	 */
	private function issuedAccount(): ?int {
		self::assertSame( 201, $this->take( $this->token(), 'fake:ok' )->get_status() );
		global $wpdb;
		$user = $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE source_ref = %s', Schema::table( Schema::TICKETS ), 'fake:42' ) );
		return null === $user ? null : (int) $user;
	}

	public function test_a_booking_without_an_account_issues_a_ticket_without_one(): void {
		self::assertNull( Sources::resolve( 'fake:ok', time() )['user'] );
		self::assertNull( $this->issuedAccount() );
	}

	public function test_a_booking_that_names_an_account_gives_it_to_the_ticket(): void {
		$user        = self::factory()->user->create();
		self::$extra = array( 'user' => $user );
		self::assertSame( $user, Sources::resolve( 'fake:ok', time() )['user'] );
		self::assertSame( $user, $this->issuedAccount() );
	}

	public function test_an_account_given_as_digits_is_read_as_its_id(): void {
		$user        = self::factory()->user->create();
		self::$extra = array( 'user' => (string) $user );
		self::assertSame( $user, Sources::resolve( 'fake:ok', time() )['user'] );
	}

	public function test_an_account_that_is_not_one_is_dropped_and_the_booking_still_works(): void {
		foreach ( array( 0, -3, '0', '12a', ' 5', 1.0, true, array( 1 ), PHP_INT_MAX, 'fake-user' ) as $value ) {
			self::$extra = array( 'user' => $value );
			$booking     = Sources::resolve( 'fake:ok', time() );
			self::assertIsArray( $booking, 'the booking is read: ' . wp_json_encode( $value ) );
			self::assertNull( $booking['user'], 'no account from ' . wp_json_encode( $value ) );
		}
		self::$extra = array( 'user' => PHP_INT_MAX );
		self::assertNull( $this->issuedAccount() );
	}

	public function test_the_ticket_of_a_booked_account_gets_its_call_notice(): void {
		$sent = array();
		add_action(
			'site_pwa_push',
			static function ( $users, $message, $kind ) use ( &$sent ): void {
				$sent[] = array( $users, $kind );
			},
			10,
			3
		);
		$user        = self::factory()->user->create();
		self::$extra = array( 'user' => $user );
		$this->called( 'fake:ok' );
		remove_all_actions( 'site_pwa_push' );
		self::assertContains( array( $user, Reinforcement::KIND_CALLED ), $sent );
	}
}
