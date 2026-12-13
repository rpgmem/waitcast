<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use RuntimeException;
use WaitCast\Bookings\Booker;
use WaitCast\Bookings\Sources;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Booking;
use WaitCast\Issuer\Mode;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Booking a later day at the issuer (#305): the optional half of the booking
 * contract, the issuer's mode and the routes that book.
 *
 * @covers \WaitCast\Bookings\Sources
 * @covers \WaitCast\Bookings\Booker
 * @covers \WaitCast\Issuer\Booking
 * @covers \WaitCast\Issuer\Mode
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Rest\IssuerController
 */
final class IssuerBookingTest extends WP_UnitTestCase {

	/**
	 * What `book` was given, one entry per call.
	 *
	 * @var list<array<int, mixed>>
	 */
	public static array $booked = array();

	/**
	 * What `book` answers next: `ok`, `pending`, `refused`, `throws` or `malformed`.
	 */
	public static string $answer = 'ok';

	/**
	 * What `days` answers, set per test.
	 *
	 * @var array<mixed>
	 */
	public static array $days = array();

	private int $location;
	private int $queue;
	private string $tomorrow;

	public function set_up(): void {
		parent::set_up();
		self::$booked = array();
		self::$answer = 'ok';
		self::$days   = array();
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
		foreach ( array( 'shop:7', 'shop:8', 'half:1', '' ) as $position => $calendar ) {
			Services::insert(
				array(
					'location_id'      => $this->location,
					'queue_id'         => $this->queue,
					'name'             => 'Service ' . $position,
					'prefix_general'   => chr( 65 + $position ),
					'position'         => $position,
					'booking_calendar' => $calendar,
				)
			);
		}
		$this->tomorrow = Booking::window( time() )['from'];
	}

	public function tear_down(): void {
		remove_all_actions( Sources::ACTION );
		Sources::reset();
		parent::tear_down();
	}

	/**
	 * A source that books, and one with only half of the booking calls.
	 *
	 * @param Sources $sources The registry.
	 * @param int     $api     The contract's version.
	 */
	public static function register( Sources $sources, int $api ): void {
		if ( Sources::API_VERSION !== $api ) {
			return;
		}
		$sources->add(
			'shop',
			array(
				'label'     => 'Shop',
				'calendars' => static fn(): array => array(
					'7' => 'Visits',
					'8' => 'Members only',
					'9' => 'Elsewhere',
				),
				'resolve'   => static fn(): mixed => null,
				'attended'  => static function (): void {},
				'terms'     => array( self::class, 'terms' ),
				'days'      => static fn( string $calendar, string $from, string $to ): array => self::$days,
				'slots'     => array( self::class, 'slots' ),
				'book'      => array( self::class, 'book' ),
			)
		);
		$sources->add(
			'half',
			array(
				'label'     => 'Half',
				'calendars' => static fn(): array => array( '1' => 'Half' ),
				'resolve'   => static fn(): mixed => null,
				'attended'  => static function (): void {},
				'terms'     => array( self::class, 'terms' ),
				'days'      => static fn(): array => array(),
			)
		);
	}

	/**
	 * Calendar 7 books with approval; 8 needs an account.
	 *
	 * @param string $calendar The calendar.
	 * @return array<string, mixed>|null
	 */
	public static function terms( string $calendar ): ?array {
		return '7' === $calendar
			? array(
				'consent'  => '<p>I agree to the <b>terms</b>.</p>',
				'approval' => true,
			)
			: null;
	}

	/**
	 * Two good slots out of order and the ones the reader drops.
	 *
	 * @return list<mixed>
	 */
	public static function slots(): array {
		return array(
			array(
				'id'    => '10:00',
				'start' => '10:00',
				'end'   => '10:30',
				'free'  => 2,
			),
			array(
				'id'    => '09:00-s1',
				'start' => '09:00',
				'end'   => '09:30',
				'free'  => 1,
				'label' => 'Room <b>A</b>',
			),
			array(
				'id'    => 'full',
				'start' => '11:00',
				'end'   => '11:30',
				'free'  => 0,
			),
			array(
				'id'    => 'bad id!',
				'start' => '12:00',
				'end'   => '12:30',
				'free'  => 1,
			),
			array(
				'id'    => 'backwards',
				'start' => '13:00',
				'end'   => '12:00',
				'free'  => 1,
			),
			'not a slot',
		);
	}

	/**
	 * Record the call and answer as the test asked.
	 *
	 * @param string               $calendar The calendar.
	 * @param string               $day      The day.
	 * @param string               $slot     The slot.
	 * @param array<string, mixed> $person   The person.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function book( string $calendar, string $day, string $slot, array $person ): array|WP_Error {
		self::$booked[] = array( $calendar, $day, $slot, $person );
		switch ( self::$answer ) {
			case 'refused':
				return new WP_Error( 'limit', 'You already have a booking this week.' );
			case 'throws':
				throw new RuntimeException( 'database gone' );
			case 'malformed':
				return array(
					'ref'    => '1',
					'status' => 'maybe',
					'code'   => 'x',
				);
			default:
				return array(
					'ref'    => 99,
					'status' => 'pending' === self::$answer ? 'pending' : 'confirmed',
					'code'   => 'https://example.org/valid/#token=abc',
				);
		}
	}

	/**
	 * A paired issuer's token, in a mode.
	 *
	 * @param string $mode The issuer's mode.
	 */
	private function token( string $mode = Mode::BOTH ): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		if ( Mode::TICKETS !== $mode ) {
			self::assertTrue( Mode::save( $this->deviceId( $claim['token'] ), $mode ) );
		}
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
	 * A booking's parameters, valid unless overridden.
	 *
	 * @param array<string, mixed> $over Values to change.
	 * @return array<string, mixed>
	 */
	private function person( array $over = array() ): array {
		return $over + array(
			'calendar' => 'shop:7',
			'day'      => $this->tomorrow,
			'slot'     => '09:00-s1',
			'name'     => 'Maria Silva',
			'email'    => 'maria@example.org',
			'document' => '123.456.789-09',
			'consent'  => true,
		);
	}

	/**
	 * The error code and field of a response.
	 *
	 * @param WP_REST_Response $response The response.
	 * @return array{0: string, 1: string}
	 */
	private static function error( WP_REST_Response $response ): array {
		$data = $response->get_data();
		return array( (string) ( $data['code'] ?? '' ), (string) ( $data['data']['field'] ?? '' ) );
	}

	public function test_a_source_books_only_with_all_four_calls(): void {
		self::assertNotNull( Sources::get( 'shop' )['booking'] ?? null );
		$half = Sources::get( 'half' );
		self::assertIsArray( $half );
		self::assertNull( $half['booking'] );
		self::assertNull( Booker::split( 'half:1' ) );
		self::assertNull( Booker::split( 'shop:bad ref!' ) );
		self::assertNull( Booker::split( 'nobody:1' ) );
		self::assertNotNull( Booker::split( 'shop:7' ) );
	}

	public function test_an_issuer_offers_tickets_until_its_mode_says_otherwise(): void {
		$token = $this->token( Mode::TICKETS );
		$id    = $this->deviceId( $token );
		self::assertSame( Mode::TICKETS, Mode::of( (array) Devices::find( $id ) ) );
		self::assertSame( Mode::TICKETS, $this->call( 'GET', '/issuer', $token )->get_data()['mode'] );
		self::assertSame( 403, $this->call( 'GET', '/issuer/book', $token )->get_status() );
		self::assertSame( array( 'waitcast_mode', '' ), self::error( $this->call( 'POST', '/issuer/book', $token, $this->person() ) ) );
		self::assertSame( array(), self::$booked );

		self::assertTrue( Mode::save( $id, Mode::BOOKINGS ) );
		self::assertSame( Mode::BOOKINGS, $this->call( 'GET', '/issuer', $token )->get_data()['mode'] );
		$ticket = $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => (int) Services::where( array( 'location_id' => $this->location ) )[0]['id'],
				'type'    => TicketService::TYPE_GENERAL,
				'name'    => 'Maria Silva',
			)
		);
		self::assertSame( 403, $ticket->get_status() );
		self::assertSame( 403, $this->call( 'POST', '/issuer/booking', $token, array( 'code' => 'x' ) )->get_status() );
		self::assertSame( 200, $this->call( 'GET', '/issuer/book', $token )->get_status() );
	}

	public function test_saving_a_mode_keeps_the_other_settings_and_refuses_what_is_not_an_issuer(): void {
		$id = $this->deviceId( $this->token( Mode::TICKETS ) );
		Devices::update( $id, array( 'settings' => '{"other":1}' ) );
		self::assertTrue( Mode::save( $id, Mode::BOTH ) );
		self::assertSame( array( 'other' => 1, 'mode' => Mode::BOTH ), json_decode( (string) Devices::find( $id )['settings'], true ) );
		self::assertInstanceOf( WP_Error::class, Mode::save( $id, 'everything' ) );
		self::assertInstanceOf( WP_Error::class, Mode::save( 0, Mode::BOTH ) );
		$panel = Pairing::create( Devices::KIND_PANEL, $this->location, 'Wall', 1, time() );
		self::assertIsArray( $panel );
		$claim = Pairing::claim( $panel['code'], '203.0.113.10', time() );
		self::assertIsArray( $claim );
		self::assertInstanceOf( WP_Error::class, Mode::save( $this->deviceId( $claim['token'] ), Mode::BOTH ) );
		Devices::update( $id, array( 'settings' => 'not json' ) );
		self::assertSame( Mode::TICKETS, Mode::of( (array) Devices::find( $id ) ) );
	}

	public function test_the_booking_modes_are_offered_only_while_a_source_books(): void {
		$id = $this->deviceId( $this->token( Mode::TICKETS ) );
		self::assertTrue( Sources::books() );
		self::assertSame( Mode::labels(), Mode::offered( Mode::TICKETS ) );

		remove_action( Sources::ACTION, array( self::class, 'register' ), 10 );
		Sources::reset();
		add_action(
			Sources::ACTION,
			static function ( Sources $sources ): void {
				$sources->add(
					'half',
					array(
						'label'     => 'Half',
						'calendars' => static fn(): array => array( '1' => 'Half' ),
						'resolve'   => static fn(): mixed => null,
						'attended'  => static function (): void {},
						'terms'     => array( self::class, 'terms' ),
					)
				);
			}
		);
		self::assertFalse( Sources::books(), 'a source that only resolves codes does not book' );
		self::assertSame( array( Mode::TICKETS ), array_keys( Mode::offered( Mode::TICKETS ) ) );
		self::assertSame( array( Mode::TICKETS, Mode::BOTH ), array_keys( Mode::offered( Mode::BOTH ) ), 'the mode an issuer holds stays listed' );
		self::assertInstanceOf( WP_Error::class, Mode::save( $id, Mode::BOOKINGS ) );
		self::assertTrue( Mode::save( $id, Mode::TICKETS ) );
	}

	public function test_the_calendars_are_the_linked_ones_the_source_books(): void {
		$data = $this->call( 'GET', '/issuer/book', $this->token() )->get_data();
		self::assertSame(
			array(
				array(
					'calendar' => 'shop:7',
					'service'  => $this->serviceId( 'Service 0' ),
					'name'     => 'Service 0',
					'consent'  => 'I agree to the terms.',
					'approval' => true,
				),
			),
			$data,
			'one choice per service, named by the service, never by the source\'s calendar (#444)'
		);
	}

	public function test_two_services_on_one_calendar_are_both_offered_in_the_services_order(): void {
		$extra = (int) Services::insert(
			array(
				'location_id'      => $this->location,
				'queue_id'         => $this->queue,
				'name'             => 'Hiring',
				'prefix_general'   => 'H',
				'position'         => 9,
				'booking_calendar' => 'shop:7',
			)
		);
		$inactive = (int) Services::insert(
			array(
				'location_id'      => $this->location,
				'queue_id'         => $this->queue,
				'name'             => 'Retired',
				'prefix_general'   => 'R',
				'position'         => 10,
				'booking_calendar' => 'shop:7',
				'active'           => 0,
			)
		);
		$data = $this->call( 'GET', '/issuer/book', $this->token() )->get_data();
		self::assertSame( array( 'Service 0', 'Hiring' ), array_column( $data, 'name' ), 'an inactive service is not offered' );
		self::assertSame( array( $this->serviceId( 'Service 0' ), $extra ), array_column( $data, 'service' ) );
		self::assertSame( array( 'shop:7', 'shop:7' ), array_column( $data, 'calendar' ) );
		self::assertNotContains( $inactive, array_column( $data, 'service' ) );
	}

	/**
	 * A fixture service's id by its name.
	 *
	 * @param string $name The service's name.
	 */
	private function serviceId( string $name ): int {
		foreach ( Services::where( array( 'location_id' => $this->location ) ) as $row ) {
			if ( $name === $row['name'] ) {
				return (int) $row['id'];
			}
		}
		self::fail( 'no service named ' . $name );
	}

	public function test_days_start_tomorrow_and_drop_what_is_malformed(): void {
		$window     = Booking::window( time() );
		$today      = (string) wp_date( 'Y-m-d' );
		self::$days = array(
			$today          => 3,
			$window['from'] => 2,
			$window['to']   => 1,
			'2026-02-30'    => 4,
			'9999-01-01'    => 5,
			'x'             => 1,
		);
		$day_after                  = gmdate( 'Y-m-d', (int) strtotime( $window['from'] . ' +1 day' ) );
		self::$days[ $day_after ]   = 0;
		$data                       = $this->call( 'GET', '/issuer/book/days', $this->token(), array( 'calendar' => 'shop:7' ) )->get_data();
		self::assertSame(
			array(
				array(
					'day'  => $window['from'],
					'free' => 2,
				),
				array(
					'day'  => $window['to'],
					'free' => 1,
				),
			),
			$data
		);
		self::assertSame( 400, $this->call( 'GET', '/issuer/book/days', $this->token(), array( 'calendar' => 'shop:8' ) )->get_status() );
		self::assertSame( 400, $this->call( 'GET', '/issuer/book/days', $this->token(), array( 'calendar' => 'shop:9' ) )->get_status() );
	}

	public function test_slots_are_checked_sorted_and_refused_for_today(): void {
		$token = $this->token();
		$data  = $this->call(
			'GET',
			'/issuer/book/slots',
			$token,
			array(
				'calendar' => 'shop:7',
				'day'      => $this->tomorrow,
			)
		)->get_data();
		self::assertSame( array( '09:00-s1', '10:00' ), array_column( $data, 'id' ) );
		self::assertSame( 'Room A', $data[0]['label'] );
		$today = $this->call(
			'GET',
			'/issuer/book/slots',
			$token,
			array(
				'calendar' => 'shop:7',
				'day'      => (string) wp_date( 'Y-m-d' ),
			)
		);
		self::assertSame( array( 'waitcast_day_unavailable', '' ), self::error( $today ) );
	}

	public function test_a_booking_is_refused_before_the_source_when_a_field_is_wrong(): void {
		$token = $this->token();
		$cases = array(
			'name'     => array( 'name' => 'Maria' ),
			'email'    => array( 'email' => 'maria@' ),
			'document' => array( 'document' => '12345' ),
			'consent'  => array( 'consent' => false ),
		);
		foreach ( $cases as $field => $over ) {
			$response = $this->call( 'POST', '/issuer/book', $token, $this->person( $over ) );
			self::assertSame( array( 'waitcast_book_invalid', $field ), self::error( $response ), $field );
			self::assertStringNotContainsString( '12345', (string) wp_json_encode( $response->get_data() ) );
		}
		self::assertSame( array(), self::$booked );
	}

	public function test_a_booking_reaches_the_source_with_the_document_in_digits_and_never_comes_back(): void {
		self::$answer = 'pending';
		$response     = $this->call( 'POST', '/issuer/book', $this->token(), $this->person() );
		self::assertSame( 201, $response->get_status() );
		self::assertSame(
			array(
				'status'   => 'pending',
				'code'     => 'https://example.org/valid/#token=abc',
				'day'      => $this->tomorrow,
				'start'    => '09:00',
				'end'      => '09:30',
				'label'    => 'Room A',
				'calendar' => 'Visits',
			),
			$response->get_data()
		);
		self::assertSame(
			array(
				'7',
				$this->tomorrow,
				'09:00-s1',
				array(
					'name'     => 'Maria Silva',
					'email'    => 'maria@example.org',
					'document' => '12345678909',
					'consent'  => true,
				),
			),
			self::$booked[0]
		);
		self::assertStringNotContainsString( '12345678909', (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_a_slot_that_is_not_free_is_refused_as_gone(): void {
		$response = $this->call( 'POST', '/issuer/book', $this->token(), $this->person( array( 'slot' => 'full' ) ) );
		self::assertSame( 409, $response->get_status() );
		self::assertSame( array(), self::$booked );
	}

	public function test_the_source_s_refusal_is_shown_and_its_failure_is_not(): void {
		$token        = $this->token();
		self::$answer = 'refused';
		$refused      = $this->call( 'POST', '/issuer/book', $token, $this->person() );
		self::assertSame( 'You already have a booking this week.', $refused->get_data()['message'] );
		self::assertSame( 400, $refused->get_status() );
		foreach ( array( 'throws', 'malformed' ) as $answer ) {
			self::$answer = $answer;
			$failed       = $this->call( 'POST', '/issuer/book', $token, $this->person() );
			self::assertSame( array( 'waitcast_book_failed', '' ), self::error( $failed ), $answer );
			self::assertSame( 503, $failed->get_status() );
		}
	}

	public function test_an_issuer_books_at_most_its_hourly_limit(): void {
		Settings::update( array( 'book_rate' => 2 ) );
		$token = $this->token();
		self::assertSame( 400, $this->call( 'POST', '/issuer/book', $token, $this->person( array( 'consent' => false ) ) )->get_status() );
		self::assertSame( 201, $this->call( 'POST', '/issuer/book', $token, $this->person() )->get_status() );
		self::assertSame( 429, $this->call( 'POST', '/issuer/book', $token, $this->person() )->get_status() );
		self::assertCount( 1, self::$booked );
		self::assertSame( Settings::BOOK_RATE_MAX, Settings::sanitize( array( 'book_rate' => 999 ) )['book_rate'] );
		self::assertSame( Settings::BOOK_RATE_DEFAULT, Settings::sanitize( array() )['book_rate'] );
	}
}
