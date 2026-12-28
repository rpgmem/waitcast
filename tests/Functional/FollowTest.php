<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Color;
use WaitCast\Fit;
use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\DevicePage;
use WaitCast\Follow\FollowPage;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * Following a ticket (#38): the route the token opens, what it tells and
 * never tells, and the page that asks it.
 *
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Follow\FollowPage
 * @covers \WaitCast\Rest\FollowController
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Settings
 */
final class FollowTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_device' );
		remove_all_filters( 'site_pwa_device_api' );
		parent::tear_down();
	}

	/**
	 * Issue a ticket.
	 *
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issue( string $name = 'Maria Silva Oliveira' ): array {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return $issued;
	}

	/**
	 * Ask the follow route.
	 */
	private function follow( ?string $token, string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/follow' );
		if ( null !== $token ) {
			$request->set_header( FollowController::HEADER, $token );
		}
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_waiting_ticket_tells_its_place_and_no_name(): void {
		$first  = $this->issue( 'Ana Souza' );
		$second = $this->issue();

		$response = $this->follow( $second['token'] );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$data = $response->get_data();
		self::assertSame( $second['ticket']['code'], $data['code'] );
		self::assertSame( 'Enrolment', $data['service'] );
		self::assertSame( 'Reception', $data['location'] );
		self::assertSame( View::STATE_WAITING, $data['status'] );
		self::assertSame( 1, $data['ahead'], 'The first ticket is ahead of it.' );
		self::assertNull( $data['minutes'], 'No day has finished tickets to estimate from.' );
		self::assertSame( '', $data['counter'] );
		self::assertSame( '', $data['key'] );
		self::assertSame( array(), $data['calling'] );
		self::assertSame( '', $data['reclassified'], 'A ticket never reclassified carries no note (#514).' );

		$json = (string) wp_json_encode( $data );
		self::assertStringNotContainsString( 'Maria', $json );
		self::assertStringNotContainsString( 'Ana', $json );
		self::assertStringNotContainsString( $first['ticket']['code'], $json, 'Another ticket appears only once it is called.' );
	}

	public function test_a_call_names_the_desk_and_each_call_gives_a_new_key(): void {
		$mine = $this->issue();
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, time() ) );

		$data = $this->follow( $mine['token'] )->get_data();
		self::assertSame( View::STATE_CALLED, $data['status'] );
		self::assertSame( 'Desk 2', $data['counter'] );
		self::assertNull( $data['ahead'] );
		self::assertNotSame( '', $data['key'] );
		self::assertSame(
			array(
				array(
					'queue'   => 'Main',
					'code'    => $mine['ticket']['code'],
					'counter' => 'Desk 2',
				),
			),
			$data['calling']
		);

		self::assertIsArray( TicketService::recall( (int) $mine['ticket']['id'], $this->desk, time() + 60 ) );
		$again = $this->follow( $mine['token'] )->get_data();
		self::assertNotSame( $data['key'], $again['key'], 'A call again alerts the page again.' );
	}

	public function test_finished_and_absent_tickets_say_so(): void {
		$done = $this->issue();
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, time() ) );
		self::assertIsArray( TicketService::finish( (int) $done['ticket']['id'], $this->desk, time() ) );
		self::assertSame( View::STATE_DONE, $this->follow( $done['token'] )->get_data()['status'] );

		$gone = $this->issue( 'Ana Souza' );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, time() ) );
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		self::assertIsArray( TicketService::absent( (int) $gone['ticket']['id'], $this->desk, time() ) );
		$data = $this->follow( $gone['token'] )->get_data();
		self::assertSame( View::STATE_CLOSED, $data['status'] );
		self::assertSame( '', $data['key'] );

		self::assertSame( View::STATE_CLOSED, View::state( TicketService::STATUS_UNATTENDED ) );
	}

	public function test_an_unknown_a_malformed_and_an_old_token_look_alike(): void {
		$mine = $this->issue();
		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'day' => '2020-01-01' ), array( 'id' => $mine['ticket']['id'] ) );

		$answers = array();
		foreach ( array( $mine['token'], str_repeat( 'a', 43 ), 'short', '', null ) as $token ) {
			$response = $this->follow( $token );
			self::assertSame( 404, $response->get_status() );
			$answers[] = $response->get_data();
		}
		self::assertCount( 1, array_unique( array_map( 'wp_json_encode', $answers ) ), 'The answer never says which case it was.' );
		self::assertSame( 'waitcast_ticket_gone', $answers[0]['code'] );
	}

	public function test_the_route_answers_304_until_the_location_s_tickets_change(): void {
		$mine  = $this->issue();
		$first = $this->follow( $mine['token'] );
		$etag  = $first->get_headers()['ETag'];
		self::assertMatchesRegularExpression( '/^"[a-f0-9]{32}"$/', $etag );

		$same = $this->follow( $mine['token'], $etag );
		self::assertSame( 304, $same->get_status() );
		self::assertNull( $same->get_data() );

		// Another location's ticket changes nothing here.
		$annex   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue   = (int) Queues::insert( array( 'location_id' => $annex, 'name' => 'Main' ) );
		$service = (int) Services::insert( array( 'location_id' => $annex, 'queue_id' => $queue, 'name' => 'Other' ) );
		self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Jo Lima', TicketService::SOURCE_ISSUER ) );
		self::assertSame( 304, $this->follow( $mine['token'], $etag )->get_status() );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_at = 1', Schema::table( Schema::TICKETS ) ) );
		$etag = $this->follow( $mine['token'] )->get_headers()['ETag'];
		$this->issue( 'Ana Souza' );
		self::assertSame( 200, $this->follow( $mine['token'], $etag )->get_status(), 'A new ticket of the location moves it.' );
	}

	public function test_a_token_is_found_on_its_day_only(): void {
		$mine = $this->issue();
		$hash = hash( 'sha256', $mine['token'] );
		self::assertSame( $mine['ticket']['id'], Tickets::findByToken( $hash, (string) wp_date( 'Y-m-d' ) )['id'] ?? null );
		self::assertNull( Tickets::findByToken( $hash, '2020-01-01' ) );
		self::assertNull( View::ticket( 'not a token', time() ) );
	}

	public function test_the_issuer_and_the_console_answers_carry_the_follow_address(): void {
		$url = FollowPage::url( 'abc_DEF-123' );
		self::assertSame( home_url( '/waitcast/follow/' ) . '#abc_DEF-123', $url );

		wp_set_current_user( $this->operator );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/tickets' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params(
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_GENERAL,
				'name'    => 'Rui Lima',
			)
		);
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$follow = $response->get_data()['issued']['follow'];
		self::assertStringStartsWith( home_url( '/waitcast/follow/#' ), $follow );

		$token = substr( $follow, strpos( $follow, '#' ) + 1 );
		self::assertSame( 200, $this->follow( $token )->get_status(), 'The address the console hands out follows its ticket.' );
	}

	public function test_the_address_reaches_the_page_after_the_shared_flush(): void {
		$this->set_permalink_structure( '/%postname%/' );
		delete_option( DevicePage::REWRITE_OPTION );
		FollowPage::rule();
		DevicePage::rules();
		self::assertSame( DevicePage::REWRITE_REVISION, (int) get_option( DevicePage::REWRITE_OPTION ) );

		$this->go_to( home_url( '/waitcast/follow/' ) );
		self::assertTrue( FollowPage::requested() );
		$this->go_to( home_url( '/waitcast/device/' ) );
		self::assertFalse( FollowPage::requested() );

		$this->go_to( home_url( '/' ) );
		ob_start();
		FollowPage::render();
		self::assertSame( '', ob_get_clean(), 'Render does nothing on another request.' );
	}

	public function test_the_hooks_are_registered_ahead_of_the_flush(): void {
		FollowPage::register();
		self::assertSame( 9, has_action( 'init', array( FollowPage::class, 'rule' ) ) );
		self::assertSame( 1, has_action( 'template_redirect', array( FollowPage::class, 'render' ) ) );
		self::assertContains( FollowPage::QUERY_VAR, FollowPage::queryVars( array() ) );
		FollowController::register();
		self::assertSame( 10, has_action( 'rest_api_init', array( FollowController::class, 'routes' ) ) );
	}

	public function test_the_document_holds_no_ticket_and_asks_site_pwa_when_it_speaks(): void {
		AssetQueues::reset();
		$asked              = 0;
		add_action(
			'site_pwa_device',
			static function () use ( &$asked ): void {
				++$asked;
			}
		);
		add_filter( 'site_pwa_device_api', static fn (): int => 1 );
		$this->issue();

		$html = FollowPage::document();
		self::assertSame( 1, $asked );
		self::assertStringContainsString( 'follow.min.js', $html );
		self::assertStringContainsString( 'follow.min.css', $html );
		self::assertStringContainsString( 'var waitcastFollow = ', $html );
		self::assertStringContainsString( '"header":"' . FollowController::HEADER . '"', $html );
		self::assertStringContainsString( 'data-wc-state="called"', $html );
		self::assertStringContainsString( '<template data-wc-follow="call">', $html );
		// A carried ticket's note and day (#349), with their words for the script.
		self::assertStringContainsString( 'data-wc-follow="carried"', $html );
		self::assertStringContainsString( 'data-tomorrow="Service tomorrow"', $html );
		self::assertStringContainsString( 'data-on="Service on %s"', $html );
		self::assertStringContainsString( 'data-wc-follow="carried-pause"', $html, 'It says when the page asks again (#591).' );
		self::assertStringNotContainsString( 'Maria', $html );
		self::assertStringNotContainsString( 'A001', $html, 'The page itself names no ticket.' );
	}

	public function test_the_route_names_the_location_s_signal_and_a_five_minute_heartbeat(): void {
		$mine     = $this->issue();
		$response = $this->follow( $mine['token'] );
		$headers  = $response->get_headers();
		self::assertSame( Signal::url( $this->location ), $headers[ Signal::HEADER ] );
		self::assertSame( '300', $headers[ Signal::HEARTBEAT_HEADER ], 'Five minutes, a decision (#518).' );

		$etag = $headers['ETag'];
		$same = $this->follow( $mine['token'], $etag );
		self::assertSame( 304, $same->get_status() );
		self::assertSame( Signal::url( $this->location ), $same->get_headers()[ Signal::HEADER ], 'A 304 keeps the signal too.' );

		self::assertArrayNotHasKey( Signal::HEADER, $this->follow( str_repeat( 'a', 43 ) )->get_headers(), 'An unknown token learns no address.' );
	}

	public function test_the_service_colour_and_its_ink_reach_the_page_and_move_its_etag(): void {
		$mine = $this->issue();
		$data = $this->follow( $mine['token'] )->get_data();
		self::assertSame( '', $data['color'], 'A service without a colour leaves the head to the accent.' );
		self::assertSame( '', $data['ink'] );
		self::assertSame( '', $data['level'] );
		$etag = $this->follow( $mine['token'] )->get_headers()['ETag'];

		self::assertTrue( Services::update( $this->service, array( 'card_color' => '#1d4ed8' ) ) );
		$response = $this->follow( $mine['token'], $etag );
		self::assertSame( 200, $response->get_status(), 'A new colour moves the ETag.' );
		self::assertSame( '#1d4ed8', $response->get_data()['color'] );
		self::assertSame( Color::ink( '#1d4ed8' ), $response->get_data()['ink'] );
	}

	public function test_a_priority_ticket_carries_its_level_as_the_console_marks_it(): void {
		$elder = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Ana Souza', TicketService::SOURCE_ISSUER, array( 'tier' => 't1' ) );
		$other = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Jo Lima', TicketService::SOURCE_ISSUER, array( 'tier' => 't2' ) );
		self::assertIsArray( $elder );
		self::assertIsArray( $other );
		$t1 = PriorityTiers::resolve( 't1' );
		$t2 = PriorityTiers::resolve( 't2' );

		$data = $this->follow( $elder['token'] )->get_data();
		self::assertSame( $t1['name'], $data['level'] );
		self::assertSame( $t1['color'], $data['level_color'] );
		self::assertSame( PriorityTiers::mark( $t1 ), $data['level_mark'] );

		$data = $this->follow( $other['token'] )->get_data();
		self::assertSame( $t2['name'], $data['level'] );
		self::assertSame( '', $data['level_mark'], 'Any other level wears the priority icon.' );
	}

	public function test_the_follow_accent_is_a_colour_or_the_default(): void {
		self::assertSame( Settings::FOLLOW_ACCENT_DEFAULT, Settings::followAccent() );
		self::assertSame( '#123abc', Settings::sanitize( array( 'follow_accent' => '#123ABC' ) )['follow_accent'] );
		foreach ( array( 'red', '#12345', 'url(x)', '' ) as $refused ) {
			self::assertSame( Settings::FOLLOW_ACCENT_DEFAULT, Settings::sanitize( array( 'follow_accent' => $refused ) )['follow_accent'], $refused );
		}

		update_option( Settings::OPTION, array( 'follow_accent' => '#ffeeaa' ) );
		AssetQueues::reset();
		$html = FollowPage::document();
		self::assertStringContainsString( '"accent":"#ffeeaa"', $html );
		self::assertStringContainsString( '"accent_ink":"' . Color::ink( '#ffeeaa' ) . '"', $html );
	}

	public function test_the_page_fits_the_code_to_its_card(): void {
		AssetQueues::reset();
		$html = FollowPage::document();
		// A code past three digits shrinks to the card rather than wrap (#759).
		self::assertContains( Fit::SCRIPT, wp_scripts()->registered['waitcast-follow']->deps );
		self::assertLessThan( strpos( $html, 'assets/js/follow' ), strpos( $html, 'assets/js/fit' ) );
	}
}
