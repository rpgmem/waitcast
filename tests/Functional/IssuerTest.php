<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Issuer;
use WaitCast\Model\Closures;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;
use WaitCast\Database\Schema;
use WaitCast\Rest\DevicesController;
use WaitCast\Security\RateWindow;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The issuer routes: who may call them, what they show and what they issue.
 *
 * @covers \WaitCast\Rest\IssuerController
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Settings
 */
final class IssuerTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $service;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment', 'position' => 2 ) );
		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Records', 'prefix_general' => 'B', 'position' => 1 ) );
		Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Retired', 'prefix_general' => 'C', 'active' => false ) );
	}

	/**
	 * A paired device's token.
	 *
	 * @param string   $kind     The kind.
	 * @param int|null $location Location id.
	 */
	private function token( string $kind = Devices::KIND_ISSUER, ?int $location = null ): string {
		$pairing = Pairing::create( $kind, $location ?? $this->location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return $claim['token'];
	}

	/**
	 * Dispatch a request as a device.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under the namespace.
	 * @param string               $token  The device's token, '' for none.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $route, string $token, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( '' !== $token ) {
			$request->set_header( DeviceAuth::HEADER, $token );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Issue through the route.
	 *
	 * @param string   $token   The device's token.
	 * @param string   $name    The name.
	 * @param int|null $service Service id.
	 * @param string   $type    Type.
	 */
	private function issue( string $token, string $name, ?int $service = null, string $type = TicketService::TYPE_GENERAL ): WP_REST_Response {
		return $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $service ?? $this->service,
				'type'    => $type,
				'name'    => $name,
			)
		);
	}

	public function test_only_a_paired_issuer_reaches_the_routes(): void {
		self::assertSame( 401, $this->call( 'GET', '/issuer', '' )->get_status() );
		self::assertSame( 401, $this->call( 'GET', '/issuer', 'fake-not-a-token' )->get_status() );

		$panel = $this->token( Devices::KIND_PANEL );
		$state = $this->call( 'GET', '/issuer', $panel );
		self::assertSame( 403, $state->get_status() );
		self::assertSame( 'waitcast_not_issuer', $state->get_data()['code'] );
		self::assertSame( 403, $this->issue( $panel, 'Maria Silva' )->get_status() );

		$token  = $this->token();
		$device = Devices::where( array( 'kind' => Devices::KIND_ISSUER ) )[0];
		Pairing::revoke( (int) $device['id'], 1, time() );
		self::assertSame( 401, $this->call( 'GET', '/issuer', $token )->get_status() );
		self::assertSame( 401, $this->issue( $token, 'Maria Silva' )->get_status() );
	}

	public function test_the_state_lists_the_active_services_in_order_with_their_waits(): void {
		$response = $this->call( 'GET', '/issuer', $this->token() );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		$data = $response->get_data();
		self::assertSame( array( 'id' => $this->location, 'name' => 'Reception' ), $data['location'] );
		self::assertTrue( $data['issuing'] );
		self::assertNull( $data['next_opening'] );
		self::assertSame( array( 'Records', 'Enrolment' ), array_column( $data['services'], 'name' ) );
		self::assertSame(
			array(
				'general'  => array( 'ahead' => 0, 'minutes' => 0 ),
				'priority' => array( 'ahead' => 0, 'minutes' => 0 ),
				'tiers'    => array(
					't1' => array( 'ahead' => 0, 'minutes' => 0 ),
					't2' => array( 'ahead' => 0, 'minutes' => 0 ),
				),
			),
			$data['services'][1]['waits']
		);
		self::assertSame( PriorityTiers::shown(), $data['tiers'], 'One card per level, in calling order (#503).' );
		self::assertArrayNotHasKey( 'letter', $data['tiers'][0], 'The letter is the code\'s, not the card\'s.' );
	}

	public function test_a_level_is_chosen_on_the_issuer_and_named_on_the_ticket(): void {
		$token = $this->token();
		$this->issue( $token, 'Ana Souza', null, TicketService::TYPE_PRIORITY );
		$this->issue( $token, 'Rui Lima', null, TicketService::TYPE_PRIORITY );

		$state = $this->call( 'GET', '/issuer', $token )->get_data()['services'][1]['waits'];
		self::assertSame( array( 0, 2 ), array( $state['tiers']['t1']['ahead'], $state['tiers']['t2']['ahead'] ), 'An 80+ ticket waits behind no lower level.' );
		self::assertSame( $state['tiers']['t2'], $state['priority'], 'A ticket that names no level joins the last one.' );

		$elder = $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_PRIORITY,
				'name'    => 'José Santos',
				'tier'    => 't1',
			)
		);
		self::assertSame( 201, $elder->get_status() );
		$data = $elder->get_data();
		self::assertSame( array( 'SA003', 0, 'Priority 80+', 'red' ), array( $data['code'], $data['ahead'], $data['level'], $data['level_color'] ) );

		$plain = $this->issue( $token, 'Maria Silva' )->get_data();
		self::assertSame( array( '', '' ), array( $plain['level'], $plain['level_color'] ), 'A general ticket has no level.' );

		$unknown = $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_PRIORITY,
				'name'    => 'Luís Costa',
				'tier'    => 't9',
			)
		);
		self::assertSame( 400, $unknown->get_status() );
		self::assertSame( 'waitcast_tier_unknown', $unknown->get_data()['code'] );
		global $wpdb;
		self::assertSame( '4', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', \WaitCast\Database\Schema::table( \WaitCast\Database\Schema::TICKETS ) ) ), 'A refused level issues nothing.' );
	}

	public function test_a_ticket_is_issued_with_its_place_in_line(): void {
		$token = $this->token();
		$first = $this->issue( $token, 'Maria Silva' );
		self::assertSame( 201, $first->get_status() );
		self::assertSame( 'no-store', $first->get_headers()['Cache-Control'] );
		$data = $first->get_data();
		self::assertMatchesRegularExpression( '~^' . preg_quote( home_url( '/waitcast/follow/#' ), '~' ) . '[A-Za-z0-9_-]{43}$~', $data['follow'], 'The ticket comes with the address that follows it.' );
		unset( $data['follow'] );
		self::assertSame( array( 'code' => 'A001', 'sector' => '', 'place' => '', 'type' => 'general', 'service' => 'Enrolment', 'color' => '', 'ink' => '', 'ahead' => 0, 'minutes' => 0, 'level' => '', 'level_color' => '' ), $data, 'A service with no card colour: the ticket keeps the accent.' );

		$second = $this->issue( $token, "Ana D'Ávila-Souza", null, TicketService::TYPE_PRIORITY );
		self::assertSame( 'PA002', $second->get_data()['code'] );
		self::assertSame( array( 'Priority service', 'gold' ), array( $second->get_data()['level'], $second->get_data()['level_color'] ), 'With no level named, the last (#503).' );
		self::assertSame( 0, $second->get_data()['ahead'], 'A priority ticket is not behind a general one.' );

		$third = $this->issue( $token, 'José Santos' );
		self::assertSame( 2, $third->get_data()['ahead'] );
		self::assertNull( $third->get_data()['minutes'], 'No day with service yet: no estimate.' );

		$ticket = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Console Ticket', TicketService::SOURCE_CONSOLE );
		self::assertIsArray( $ticket );
		$device = Devices::where( array( 'kind' => Devices::KIND_ISSUER ) )[0];
		global $wpdb;
		$refs = $wpdb->get_col( $wpdb->prepare( 'SELECT source_ref FROM %i WHERE source = %s', \WaitCast\Database\Schema::table( \WaitCast\Database\Schema::TICKETS ), TicketService::SOURCE_ISSUER ) );
		self::assertSame( array_fill( 0, 3, 'device:' . $device['id'] ), $refs );
	}

	public function test_an_issued_ticket_wears_its_service_s_card_colour(): void {
		$token = $this->token();
		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#1d4ed8' ) ) );
		$blue = $this->issue( $token, 'Maria Silva' )->get_data();
		self::assertSame( array( '#1d4ed8', '#ffffff' ), array( $blue['color'], $blue['ink'] ), 'The colour, with the text colour that reads on it (#428).' );

		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#facc15' ) ) );
		$yellow = $this->issue( $token, 'Ana Souza', null, TicketService::TYPE_PRIORITY )->get_data();
		self::assertSame( array( '#facc15', '#000000', 'priority' ), array( $yellow['color'], $yellow['ink'], $yellow['type'] ), 'A priority ticket keeps its service\'s colour.' );
	}

	public function test_a_name_must_be_a_full_name(): void {
		foreach ( array( 'Maria', '  Maria   ', 'Maria 2', 'Maria S.', 'Maria_Silva', "' Silva" ) as $name ) {
			self::assertFalse( Issuer::fullName( $name ), $name );
		}
		foreach ( array( 'Maria Silva', '  maria   da  silva ', "Joana D'Arc", 'Ana Souza-Lima', 'Ção Ñuñez' ) as $name ) {
			self::assertTrue( Issuer::fullName( $name ), $name );
		}

		$response = $this->issue( $this->token(), 'Maria' );
		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'waitcast_name_invalid', $response->get_data()['code'] );
	}

	public function test_a_service_of_another_location_or_a_bad_request_is_refused(): void {
		$token  = $this->token();
		$annex  = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue  = (int) Queues::insert( array( 'location_id' => $annex, 'name' => 'Annex' ) );
		$theirs = (int) Services::insert( array( 'location_id' => $annex, 'queue_id' => $queue, 'name' => 'Theirs' ) );

		$response = $this->issue( $token, 'Maria Silva', $theirs );
		self::assertSame( 400, $response->get_status() );
		self::assertSame( 'waitcast_unavailable', $response->get_data()['code'] );
		self::assertSame( 400, $this->issue( $token, 'Maria Silva', 999999 )->get_status() );
		self::assertSame( 400, $this->issue( $token, 'Maria Silva', null, 'vip' )->get_status() );

		$this->issue( $token, 'Maria Silva' );
		$duplicate = $this->issue( $token, 'maria silva' );
		self::assertSame( 400, $duplicate->get_status() );
		self::assertSame( 'waitcast_duplicate', $duplicate->get_data()['code'] );
		self::assertSame( 'A ticket under this name was just issued. If it is yours, ask the staff.', $duplicate->get_data()['message'], 'The issuer shows the reason, never the other ticket\'s code.' );
	}

	public function test_each_issuer_is_held_to_the_rate_per_minute(): void {
		Settings::update( array( 'issue_rate' => 2 ) );
		$token = $this->token();
		$other = $this->token();

		self::assertSame( 201, $this->issue( $token, 'Maria Silva' )->get_status() );
		self::assertSame( 400, $this->issue( $token, 'Bad' )->get_status(), 'A refused attempt still counts.' );
		$limited = $this->issue( $token, 'José Santos' );
		self::assertSame( 429, $limited->get_status() );
		self::assertSame( 'waitcast_rate_limited', $limited->get_data()['code'] );
		self::assertSame( 201, $this->issue( $other, 'José Santos' )->get_status(), 'The limit is per device.' );

		$device = Devices::where( array( 'kind' => Devices::KIND_ISSUER ), 'id' )[0];
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a test moving the window's start a minute back.
		$wpdb->update( $wpdb->prefix . Schema::RATE_WINDOWS, array( 'started_at' => time() - MINUTE_IN_SECONDS, 'hits' => 99 ), array( 'scope' => RateWindow::ISSUE, 'subject' => (string) $device['id'] ) );
		self::assertSame( 201, $this->issue( $token, 'Ana Souza' )->get_status(), 'A new minute starts a new count.' );
	}

	public function test_the_rate_is_clamped_to_one_and_sixty(): void {
		self::assertSame( Settings::ISSUE_RATE_DEFAULT, Settings::issueRate() );
		Settings::update( array( 'issue_rate' => 0 ) );
		self::assertSame( 1, Settings::issueRate() );
		Settings::update( array( 'issue_rate' => 500 ) );
		self::assertSame( 60, Settings::issueRate() );
		Settings::update( array( 'issue_rate' => 'many' ) );
		self::assertSame( Settings::ISSUE_RATE_DEFAULT, Settings::issueRate() );
	}

	public function test_a_closed_location_shows_its_next_opening_and_issues_nothing(): void {
		$now     = time();
		$today   = (string) wp_date( 'Y-m-d', $now );
		$weekday = (int) wp_date( 'w', $now );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $weekday, 'opens' => '00:00', 'closes' => '23:59', 'last_issue' => '23:59' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => ( $weekday + 2 ) % 7, 'opens' => '08:30', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => $today ) );
		$token = $this->token();

		$data = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertFalse( $data['issuing'] );
		$expected = ( new \DateTimeImmutable( $today . ' 08:30:00', wp_timezone() ) )->modify( '+2 days' )->getTimestamp();
		self::assertSame( $expected, $data['next_opening'] );

		$closed = $this->issue( $token, 'Maria Silva' );
		self::assertSame( 400, $closed->get_status() );
		self::assertSame( 'waitcast_closed', $closed->get_data()['code'] );
	}

	public function test_the_next_opening_is_today_while_it_is_ahead(): void {
		$monday = (int) strtotime( '2026-12-07 07:00:00 UTC' );
		self::assertNull( OpeningHours::nextOpening( $this->location, $monday ), 'No hours: never closes, never opens.' );

		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		self::assertSame( (int) strtotime( '2026-12-07 08:00:00 UTC' ), OpeningHours::nextOpening( $this->location, $monday ) );
		self::assertSame( (int) strtotime( '2026-12-14 08:00:00 UTC' ), OpeningHours::nextOpening( $this->location, $monday + 2 * HOUR_IN_SECONDS ), 'Once open, the next opening is next week.' );

		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-14' ) );
		Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-21' ) );
		self::assertNull( OpeningHours::nextOpening( $this->location, $monday + 2 * HOUR_IN_SECONDS ), 'Nothing opens within two weeks.' );
	}

	public function test_a_device_of_a_switched_off_location_shows_nothing(): void {
		$token = $this->token();
		Locations::update( $this->location, array( 'active' => false ) );
		$data = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertSame( array( 'location' => null, 'issuing' => false, 'next_opening' => null, 'services' => array(), 'bookings' => false, 'purpose' => 'queue', 'access' => null, 'mode' => 'tickets', 'display' => array( 'ahead' => true, 'estimate' => true ), 'camera' => 'environment', 'camera_switch' => false, 'closed_title' => '', 'signal' => null, 'changes_at' => null, 'sectors' => null, 'terms' => null, 'printing' => array( 'print' => false, 'connection' => 'usb', 'width' => 80, 'codepage' => 'cp860', 'qr' => 'image', 'qr_size' => 'large', 'columns' => 0, 'codepage_number' => null, 'profile' => 'generic', 'header' => array(), 'notes' => array( 'follow' => 'Follow your ticket with the QR code above.', 'panel' => 'Wait for your call on the panel.' ), 'setup_until' => null, 'test' => null, 'sample' => null, 'follow_length' => mb_strlen( \WaitCast\Follow\FollowPage::url( str_repeat( 'x', 43 ) ) ) ) ), $data );
	}

	public function test_the_state_names_the_signal_and_when_issuing_turns(): void {
		$this->siteClockAtNoon();
		$token = $this->token();
		$data  = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertSame( Signal::ISSUER_HEARTBEAT, $data['signal']['heartbeat'] );
		self::assertSame( 300, Signal::ISSUER_HEARTBEAT, 'Five minutes: the longest a change no write marks waits (#520).' );
		self::assertSame( Signal::url( $this->location ), $data['signal']['url'] );
		self::assertNull( $data['changes_at'], 'No hours: issuing never turns.' );

		$now     = time();
		$today   = (string) wp_date( 'Y-m-d', $now );
		$weekday = (int) wp_date( 'w', $now );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $weekday, 'opens' => '00:00', 'closes' => '23:59:59', 'last_issue' => '23:59:58' ) );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => ( $weekday + 2 ) % 7, 'opens' => '08:30', 'closes' => '17:00', 'last_issue' => '16:00' ) );
		$data = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertTrue( $data['issuing'] );
		self::assertSame( ( new \DateTimeImmutable( $today . ' 23:59:58', wp_timezone() ) )->getTimestamp(), $data['changes_at'], 'Open: when it stops issuing today.' );

		Closures::insert( array( 'location_id' => $this->location, 'day' => $today ) );
		$data = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertFalse( $data['issuing'] );
		self::assertSame( $data['next_opening'], $data['changes_at'], 'Closed: when it opens.' );
		self::assertNotNull( $data['changes_at'] );
	}

	public function test_issuing_until_is_todays_last_issue_while_it_issues(): void {
		$monday = (int) strtotime( '2026-12-07 07:00:00 UTC' );
		self::assertNull( OpeningHours::issuingUntil( $this->location, $monday ), 'No hours: it never stops.' );
		OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		self::assertNull( OpeningHours::issuingUntil( $this->location, $monday ), 'Before opening it does not issue.' );
		self::assertSame( (int) strtotime( '2026-12-07 16:30:00 UTC' ), OpeningHours::issuingUntil( $this->location, $monday + 2 * HOUR_IN_SECONDS ) );
		self::assertNull( OpeningHours::issuingUntil( $this->location, (int) strtotime( '2026-12-07 16:30:00 UTC' ) ), 'At the last issue it has stopped.' );
	}
}
