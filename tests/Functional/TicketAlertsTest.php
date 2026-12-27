<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Follow\FollowPage;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\Reinforcement;
use WaitCast\Push\TicketAlerts;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WaitCast\Tests\Support\AssetQueues;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The follow page's push alerts (#746): kept with the ticket, sent once
 * each through Site PWA's anonymous channel, never with a name, and gone
 * with the ticket.
 *
 * @covers \WaitCast\Push\TicketAlerts
 * @covers \WaitCast\Push\Reinforcement
 * @covers \WaitCast\Rest\FollowController
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Follow\FollowPage
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Queue\TicketService
 */
final class TicketAlertsTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $service;
	private int $desk;

	/**
	 * What `site_pwa_push_to` was asked to send.
	 *
	 * @var list<array{subscription: mixed, message: array<string, mixed>}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'is_open' => true ) );
		$this->sent     = array();
		add_action(
			TicketAlerts::SEND,
			function ( $subscription, $message ): void {
				$this->sent[] = array(
					'subscription' => $subscription,
					'message'      => $message,
				);
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		remove_all_actions( TicketAlerts::SEND );
		remove_all_actions( TicketAlerts::GONE );
		remove_all_actions( 'site_pwa_push_subscriber' );
		remove_all_actions( 'site_pwa_push' );
		parent::tear_down();
	}

	/**
	 * A subscription in the shape the page sends; every key starts `fake-`.
	 *
	 * @param string $device Tells two devices apart.
	 * @return array{endpoint: string, p256dh: string, auth: string}
	 */
	private function subscription( string $device = '1' ): array {
		return array(
			'endpoint' => 'https://fcm.googleapis.com/fcm/send/fake-endpoint-' . $device,
			'p256dh'   => 'fake-' . str_repeat( 'A', 82 ),
			'auth'     => 'fake-' . str_repeat( 'a', 17 ),
		);
	}

	/**
	 * Issue a walk-in ticket.
	 *
	 * @param string $name   The name.
	 * @param int    $offset Seconds after NOW.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issued( string $name, int $offset = 0 ): array {
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result;
	}

	/**
	 * Call the next ticket at the desk and finish it.
	 *
	 * @param int $offset Seconds after NOW.
	 */
	private function callAndFinish( int $offset ): void {
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW + $offset );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::finish( (int) $ticket['id'], $this->desk, self::NOW + $offset + 1 ) );
	}

	/**
	 * Ask the alert route.
	 *
	 * @param string                    $method `POST` or `DELETE`.
	 * @param string                    $token  The ticket's token.
	 * @param array<string, mixed>|null $body   The subscription.
	 */
	private function alert( string $method, string $token, ?array $body = null ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/follow/alert' );
		$request->set_header( FollowController::HEADER, $token );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The stored row of a ticket's subscription.
	 *
	 * @param int $ticket Ticket id.
	 * @return array<string, mixed>|null
	 */
	private function row( int $ticket ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %d', Schema::table( Schema::ALERTS ), $ticket ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public function test_the_near_alert_goes_once_when_the_location_s_count_is_reached_without_a_name(): void {
		$fourth = null;
		for ( $i = 0; $i < 4; $i++ ) {
			$fourth = $this->issued( 'Person ' . $i, $i )['ticket'];
		}
		$mine = $this->issued( 'Maria Silva', 10 )['ticket'];
		self::assertTrue( TicketAlerts::subscribe( $fourth, $this->subscription( 'f' ), self::NOW ) );
		self::assertSame( 1, (int) $this->row( $fourth['id'] )['near_sent'], 'exactly three ahead at subscribing: already near' );
		self::assertTrue( TicketAlerts::subscribe( $mine, $this->subscription(), self::NOW ) );
		self::assertSame( 0, (int) $this->row( $mine['id'] )['near_sent'], 'four ahead is above the default three' );

		$this->callAndFinish( 100 );
		self::assertCount( 1, $this->sent, 'three ahead: the default count' );
		$message = $this->sent[0]['message'];
		self::assertSame( $this->subscription(), $this->sent[0]['subscription'] );
		self::assertSame( 'Ticket ' . $mine['code'] . ': your turn is near', $message['title'] );
		self::assertSame( '3 tickets are ahead of yours. Stay close to the panel.', $message['body'] );
		self::assertSame( 'waitcast-ticket-' . $mine['id'], $message['tag'] );
		self::assertSame( Reinforcement::NEAR_TTL, $message['ttl'] );
		self::assertArrayNotHasKey( 'urgent', $message );
		self::assertStringNotContainsString( 'Maria', implode( ' ', $message ), 'no name on a locked screen' );

		$this->callAndFinish( 200 );
		self::assertCount( 1, $this->sent, 'the near alert goes once' );
	}

	public function test_the_call_goes_once_urgent_with_the_desk_and_no_name(): void {
		$mine = $this->issued( 'Maria Silva' )['ticket'];
		self::assertTrue( TicketAlerts::subscribe( $mine, $this->subscription(), self::NOW ) );
		self::assertSame( 1, (int) $this->row( $mine['id'] )['near_sent'], 'already within the count: the page says so' );

		$called = TicketService::callNext( $this->desk, 1, self::NOW + 60 );
		self::assertIsArray( $called );
		self::assertCount( 1, $this->sent );
		$message = $this->sent[0]['message'];
		self::assertSame( 'Ticket ' . $mine['code'] . ' was called', $message['title'] );
		self::assertSame( 'Go to Desk 2.', $message['body'] );
		self::assertTrue( $message['urgent'] );
		self::assertSame( Reinforcement::CALLED_TTL, $message['ttl'] );
		self::assertStringNotContainsString( 'Maria', implode( ' ', array_map( 'strval', $message ) ) );

		TicketAlerts::called( Tickets::find( $mine['id'] ) );
		self::assertCount( 1, $this->sent, 'the call goes once per ticket' );

		self::assertIsArray( TicketService::finish( $mine['id'], $this->desk, self::NOW + 90 ) );
		self::assertNull( $this->row( $mine['id'] ), 'a finished ticket keeps no subscription' );
	}

	public function test_a_location_sets_its_own_count(): void {
		self::assertTrue( Locations::update( $this->location, array( 'follow_alert_ahead' => 1 ) ) );
		self::assertSame( 1, TicketAlerts::ahead( $this->location ) );
		$this->issued( 'Person A' );
		$this->issued( 'Person B', 1 );
		$mine = $this->issued( 'Maria Silva', 2 )['ticket'];
		self::assertTrue( TicketAlerts::subscribe( $mine, $this->subscription(), self::NOW ) );
		self::assertSame( 0, (int) $this->row( $mine['id'] )['near_sent'], 'two ahead is above one' );

		$this->callAndFinish( 100 );
		self::assertCount( 1, $this->sent );
		self::assertSame( '1 ticket is ahead of yours. Stay close to the panel.', $this->sent[0]['message']['body'] );

		self::assertInstanceOf( WP_Error::class, Locations::update( $this->location, array( 'follow_alert_ahead' => TicketAlerts::AHEAD_MAX + 1 ) ) );
		self::assertInstanceOf( WP_Error::class, Locations::update( $this->location, array( 'follow_alert_ahead' => 0 ) ) );
		self::assertSame( TicketAlerts::AHEAD_DEFAULT, TicketAlerts::ahead( (int) Locations::insert( array( 'name' => 'Annex' ) ) ) );
	}

	public function test_a_subscription_is_refused_when_closed_unsent_or_malformed(): void {
		$mine = $this->issued( 'Maria Silva' )['ticket'];
		foreach (
			array(
				'http endpoint' => array( 'endpoint' => 'http://push.example/fake-1' ) + $this->subscription(),
				'short key'     => array( 'p256dh' => 'fake-short' ) + $this->subscription(),
				'short auth'    => array( 'auth' => 'fake-a' ) + $this->subscription(),
				'long endpoint' => array( 'endpoint' => 'https://fcm.googleapis.com/' . str_repeat( 'f', 500 ) ) + $this->subscription(),
				'not an array'  => 'fake-subscription',
			) as $case => $subscription
		) {
			$refused = TicketAlerts::subscribe( $mine, $subscription, self::NOW );
			self::assertInstanceOf( WP_Error::class, $refused, $case );
			self::assertSame( 400, $refused->get_error_data()['status'], $case );
		}

		remove_all_actions( TicketAlerts::SEND );
		$refused = TicketAlerts::subscribe( $mine, $this->subscription(), self::NOW );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 503, $refused->get_error_data()['status'], 'without Site PWA nothing could be sent' );

		$mine['status'] = TicketService::STATUS_CALLED;
		$refused        = TicketAlerts::subscribe( $mine, $this->subscription(), self::NOW );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 409, $refused->get_error_data()['status'], 'only a waiting ticket subscribes' );
		self::assertNull( $this->row( $mine['id'] ) );
	}

	public function test_a_gone_endpoint_and_the_daily_job_delete_the_subscription(): void {
		$waiting = $this->issued( 'Waiting' )['ticket'];
		$absent  = $this->issued( 'Absent', 1 )['ticket'];
		$gone    = $this->issued( 'Gone', 2 )['ticket'];
		self::assertTrue( TicketAlerts::subscribe( $waiting, $this->subscription( 'w' ), self::NOW ) );
		self::assertTrue( TicketAlerts::subscribe( $absent, $this->subscription( 'a' ), self::NOW ) );
		self::assertTrue( TicketAlerts::subscribe( $gone, $this->subscription( 'g' ), self::NOW ) );

		TicketAlerts::register();
		do_action( TicketAlerts::GONE, $this->subscription( 'g' )['endpoint'] );
		TicketAlerts::gone( 42 );
		self::assertNull( $this->row( $gone['id'] ), 'the push service dropped it' );
		self::assertNotNull( $this->row( $waiting['id'] ) );

		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'status' => TicketService::STATUS_ABSENT ), array( 'id' => $absent['id'] ) );
		$wpdb->insert(
			Schema::table( Schema::ALERTS ),
			array(
				'ticket_id'     => 999999,
				'endpoint'      => 'https://fcm.googleapis.com/fcm/send/fake-orphan',
				'endpoint_hash' => hash( 'sha256', 'fake-orphan' ),
				'p256dh'        => 'fake-key',
				'auth'          => 'fake-auth',
				'created_at'    => self::NOW,
			)
		);
		self::assertSame( 2, TicketAlerts::sweep(), 'an absent ticket and one gone from the table' );
		self::assertNotNull( $this->row( $waiting['id'] ), 'a waiting ticket keeps it' );
		self::assertNull( $this->row( $absent['id'] ) );
		self::assertNull( $this->row( 999999 ) );
		self::assertArrayHasKey( 'alerts_deleted', DailyJob::run( self::NOW ) );
	}

	public function test_the_route_turns_the_alert_on_and_off_and_the_state_says_so(): void {
		// Today, since a token is followed on its own day only.
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		$token  = $issued['token'];
		$id     = $issued['ticket']['id'];
		$before = View::etag( Tickets::find( $id ) );

		$on = $this->alert( 'POST', $token, $this->subscription() );
		self::assertSame( 201, $on->get_status() );
		self::assertSame( array( 'alert' => true ), $on->get_data() );
		self::assertNotNull( $this->row( $id ) );
		$state = View::of( Tickets::find( $id ), time() );
		self::assertTrue( $state['alert'] );
		self::assertSame( TicketAlerts::AHEAD_DEFAULT, $state['alert_ahead'] );
		self::assertNotSame( $before, View::etag( Tickets::find( $id ) ), 'another tab sees the change' );

		self::assertSame( 400, $this->alert( 'POST', $token, array( 'endpoint' => 'nope' ) )->get_status() );
		self::assertSame( 404, $this->alert( 'POST', str_repeat( 'x', 43 ), $this->subscription() )->get_status(), 'an unknown token' );

		$off = $this->alert( 'DELETE', $token );
		self::assertSame( 200, $off->get_status() );
		self::assertNull( $this->row( $id ) );
		self::assertFalse( View::of( Tickets::find( $id ), time() )['alert'] );
		self::assertSame( 404, $this->alert( 'DELETE', str_repeat( 'x', 43 ) )->get_status() );
	}

	public function test_the_page_offers_the_alert_only_while_site_pwa_enqueues_its_subscriber(): void {
		AssetQueues::reset();
		$html = FollowPage::document();
		self::assertStringContainsString( '"push":""', $html, 'no Site PWA, no offer' );
		self::assertStringContainsString( 'data-wc-follow="alert"', $html );
		// Older WordPress escapes the slashes in the localized JSON.
		self::assertMatchesRegularExpression( '#waitcast\\\\?/v1\\\\?/follow\\\\?/alert#', $html );

		AssetQueues::reset();
		add_action(
			'site_pwa_push_subscriber',
			static function (): void {
				wp_enqueue_script( TicketAlerts::SCRIPT, 'https://example.org/push-to.js', array(), '1', true );
			}
		);
		self::assertStringContainsString( '"push":"1"', FollowPage::document() );
	}
}
