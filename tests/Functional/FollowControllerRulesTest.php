<?php
/**
 * The follow routes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\TicketAlerts;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WaitCast\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the follow routes (#874) rely on: a token or a tag read without
 * the spaces around it, answers no cache keeps, and the rating's schema.
 *
 * @covers \WaitCast\Rest\FollowController
 */
final class FollowControllerRulesTest extends WP_UnitTestCase {

	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$location      = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue         = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Main',
			)
		);
		$this->service = (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		$this->desk    = (int) Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk 2',
			)
		);
	}

	public function tear_down(): void {
		remove_all_actions( TicketAlerts::SEND );
		parent::tear_down();
	}

	/**
	 * A ticket's token, padded with spaces as a header may arrive.
	 */
	private function token(): string {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return '  ' . $issued['token'] . ' ';
	}

	/**
	 * Ask a follow route.
	 *
	 * @param array<string, mixed>  $body    A JSON body.
	 * @param array<string, string> $headers More headers.
	 */
	private static function call( string $method, string $route, string $token, array $body = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		$request->set_header( FollowController::HEADER, $token );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_rating_s_arguments(): void {
		$args = rest_get_server()->get_routes()[ '/' . DevicesController::NAMESPACE . '/follow/rating' ][0]['args'];
		self::assertSame(
			array(
				'score'   => array( 'integer', true ),
				'comment' => array( 'string', false ),
			),
			array_map( static fn( array $arg ): array => array( $arg['type'] ?? null, $arg['required'] ?? false ), $args )
		);
	}

	public function test_the_state_reads_the_token_and_the_tag_without_spaces(): void {
		$token = $this->token();
		$first = self::call( 'GET', '/follow', $token );
		self::assertSame( 200, $first->get_status() );
		$again = self::call( 'GET', '/follow', $token, array(), array( 'If-None-Match' => ' ' . $first->get_headers()['ETag'] . ' ' ) );
		self::assertSame( 304, $again->get_status() );
	}

	public function test_the_alert_turns_on_and_off_without_a_cache(): void {
		add_action( TicketAlerts::SEND, '__return_null', 10, 2 );
		$token = $this->token();
		$on    = self::call(
			'POST',
			'/follow/alert',
			$token,
			array(
				'endpoint' => 'https://fcm.googleapis.com/fcm/send/fake-endpoint-1',
				'p256dh'   => 'fake-' . str_repeat( 'A', 82 ),
				'auth'     => 'fake-' . str_repeat( 'a', 17 ),
			)
		);
		self::assertSame( 201, $on->get_status() );
		self::assertSame( 'no-store', $on->get_headers()['Cache-Control'] ?? '' );
		$off = self::call( 'DELETE', '/follow/alert', $token );
		self::assertSame( 200, $off->get_status() );
		self::assertSame( array( 'alert' => false ), $off->get_data() );
		self::assertSame( 'no-store', $off->get_headers()['Cache-Control'] ?? '' );
	}

	public function test_a_rating_is_sent_without_a_cache(): void {
		Settings::update( array( 'survey' => true ) );
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $operator, $this->desk, time() ) );
		$token  = $this->token();
		$called = TicketService::callNext( $this->desk, $operator );
		self::assertIsArray( $called );
		self::assertIsArray( TicketService::finish( (int) $called['id'], $this->desk ) );

		$sent = self::call( 'POST', '/follow/rating', $token, array( 'score' => 4 ) );
		self::assertSame( 201, $sent->get_status() );
		self::assertSame( 'no-store', $sent->get_headers()['Cache-Control'] ?? '' );
	}
}
