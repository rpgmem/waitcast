<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\ConsoleController;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WaitCast\Tests\Support\RefusalStatus;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The console's routes: who may call them, that every action stays at the
 * operator's own desk, and what each answers.
 *
 * @covers \WaitCast\Rest\ConsoleController
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 */
final class ConsoleRestTest extends WP_UnitTestCase {

	private int $location;
	private int $service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under `/console`.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/console' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The error code of an answer.
	 */
	private function errorCode( WP_REST_Response $response ): string {
		return RefusalStatus::responseCode( $response );
	}

	/**
	 * A ticket waiting in the service.
	 */
	private function waiting( string $name = 'Maria Silva Oliveira' ): void {
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER ) );
	}

	public function test_a_visitor_and_a_user_without_the_role_are_refused_everywhere(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$routes = array( array( 'GET', '' ), array( 'POST', '/desk' ), array( 'POST', '/pause' ), array( 'POST', '/resume' ), array( 'POST', '/release' ), array( 'POST', '/call' ), array( 'POST', '/recall' ), array( 'POST', '/finish' ), array( 'POST', '/absent' ), array( 'POST', '/forward' ), array( 'POST', '/reclassify' ), array( 'POST', '/tickets' ), array( 'POST', '/return' ) );
		foreach ( array( 0, $editor ) as $user ) {
			wp_set_current_user( $user );
			foreach ( $routes as $route ) {
				self::assertContains( $this->call( $route[0], $route[1], array( 'desk' => 1, 'ticket' => 1, 'service' => 1, 'type' => 'general', 'reason' => 'break' ) )->get_status(), array( 401, 403 ), "{$route[0]} /console{$route[1]} for user {$user}" );
			}
		}
	}

	public function test_an_operator_chooses_a_desk_calls_recalls_and_finishes(): void {
		global $wpdb;
		wp_set_current_user( $this->operator );
		$this->waiting();

		$state = $this->call( 'GET', '' );
		self::assertSame( 200, $state->get_status() );
		self::assertSame( 'no-store', $state->get_headers()['Cache-Control'] ?? '' );
		self::assertNull( $state->get_data()['desk'] );
		self::assertSame( PriorityTiers::shown(), $state->get_data()['tiers'], 'The levels come with the state before a desk too (#504).' );

		self::assertSame( 'waitcast_no_desk', $this->errorCode( $this->call( 'POST', '/call' ) ) );
		self::assertSame( 409, $this->call( 'POST', '/call' )->get_status() );

		$chosen = $this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( 200, $chosen->get_status() );
		self::assertSame( $this->desk, $chosen->get_data()['desk']['id'] );
		self::assertSame( array( 'total' => 1, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), $chosen->get_data()['waiting'] );

		$called = $this->call( 'POST', '/call' )->get_data();
		$ticket = (int) $called['serving']['id'];
		self::assertSame( 'Maria Silva Oliveira', $called['serving']['name'] );
		self::assertSame( 0, $called['waiting']['total'] );

		self::assertSame( 'waitcast_recall_soon', $this->errorCode( $this->call( 'POST', '/recall', array( 'ticket' => $ticket ) ) ) );
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'called_at' => time() - 60 ), array( 'id' => $ticket ) );
		$recalled = $this->call( 'POST', '/recall', array( 'ticket' => $ticket ) );
		self::assertSame( 200, $recalled->get_status() );
		self::assertNotNull( $recalled->get_data()['serving']['recalled_at'] );

		$finished = $this->call( 'POST', '/finish', array( 'ticket' => $ticket ) );
		self::assertSame( 200, $finished->get_status() );
		self::assertNull( $finished->get_data()['serving'] );
		self::assertSame( TicketService::STATUS_FINISHED, Tickets::find( $ticket )['status'] ?? null );

		self::assertSame( 200, $this->call( 'POST', '/call' )->get_status(), 'Nothing waiting is not an error.' );
	}

	public function test_absent_and_forward_act_on_the_ticket_being_served(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->waiting( 'Bia Lima' );
		$other = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => (int) Services::find( $this->service )['queue_id'], 'name' => 'Records', 'prefix_general' => 'R' ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );

		$first = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( 200, $this->call( 'POST', '/absent', array( 'ticket' => $first ) )->get_status() );
		self::assertSame( TicketService::STATUS_ABSENT, Tickets::find( $first )['status'] ?? null );
		self::assertSame( 'waitcast_not_served', $this->errorCode( $this->call( 'POST', '/finish', array( 'ticket' => $first ) ) ), 'A ticket already closed is not served.' );

		$second    = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( 'waitcast_unavailable', $this->errorCode( $this->call( 'POST', '/forward', array( 'ticket' => $second, 'service' => 999999 ) ) ) );
		$forwarded = $this->call( 'POST', '/forward', array( 'ticket' => $second, 'service' => $other ) );
		self::assertSame( 200, $forwarded->get_status() );
		self::assertSame( $other, Tickets::find( $second )['service_id'] ?? null );
	}

	public function test_a_forward_keeps_the_reason_chosen_as_it_was_named_and_refuses_one_not_listed(): void {
		Settings::update(
			array(
				'forward_reasons' => array(
					array(
						'id'    => 'doc',
						'label' => 'Missing document',
					),
				),
			)
		);
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->waiting( 'Bia Lima' );
		$other = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => (int) Services::find( $this->service )['queue_id'], 'name' => 'Records', 'prefix_general' => 'R' ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( array( array( 'id' => 'doc', 'label' => 'Missing document' ) ), $this->call( 'GET', '' )->get_data()['forward_reasons'], 'The console offers the list.' );

		$first = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( 'waitcast_forward_reason', $this->errorCode( $this->call( 'POST', '/forward', array( 'ticket' => $first, 'service' => $other, 'reason' => 'gone' ) ) ), 'A reason the list does not hold is refused.' );
		self::assertSame( 400, $this->call( 'POST', '/forward', array( 'ticket' => $first, 'service' => $other, 'reason' => 'Has Spaces' ) )->get_status(), 'An id of another shape never reaches the service.' );
		self::assertSame( $this->service, Tickets::find( $first )['service_id'] ?? null, 'Nothing moved.' );
		self::assertSame( 200, $this->call( 'POST', '/forward', array( 'ticket' => $first, 'service' => $other, 'reason' => 'doc' ) )->get_status() );
		$row = Tickets::find( $first );
		self::assertSame( array( 'doc', 'Missing document' ), array( $row['forward_reason'] ?? null, $row['forward_reason_label'] ?? null ) );

		Settings::update(
			array(
				'forward_reasons' => array(
					array(
						'id'    => 'doc',
						'label' => 'Missing ID',
					),
				),
			)
		);
		self::assertSame( 'Missing document', Tickets::find( $first )['forward_reason_label'] ?? null, 'Renaming the reason leaves the forward as it was named.' );
		self::assertSame( 'Missing document', State::ticket( Tickets::find( $first ) ?? array() )['forward_reason'], 'The next desk reads the reason as it was given.' );

		// The forwarded ticket is the next one called: forwarded again,
		// without a reason, it drops the one it had.
		$again = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( $first, $again );
		self::assertSame( 200, $this->call( 'POST', '/forward', array( 'ticket' => $again, 'service' => $this->service ) )->get_status(), 'A reason stays optional.' );
		$second = $again;
		$row = Tickets::find( $second );
		self::assertSame( array( '', '' ), array( $row['forward_reason'] ?? null, $row['forward_reason_label'] ?? null ) );
	}

	public function test_an_operator_cannot_act_on_another_desks_ticket(): void {
		$colleague = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$desk2     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->waiting();
		Shift::choose( $colleague, $desk2, time() );
		$ticket = TicketService::callNext( $desk2, $colleague );
		self::assertIsArray( $ticket );

		wp_set_current_user( $this->operator );
		self::assertSame( 'waitcast_desk_taken', $this->errorCode( $this->call( 'POST', '/desk', array( 'desk' => $desk2 ) ) ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		foreach ( array( '/finish', '/absent', '/recall' ) as $route ) {
			self::assertSame( 'waitcast_not_served', $this->errorCode( $this->call( 'POST', $route, array( 'ticket' => $ticket['id'] ) ) ), $route );
		}
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( $ticket['id'] )['status'] ?? null );
	}

	public function test_a_desk_of_a_closed_location_is_refused_with_its_reopening(): void {
		// One weekday three days ahead: today is neither open nor within an hour of it.
		OpeningHours::insert(
			array(
				'location_id' => $this->location,
				'weekday'     => ( (int) wp_date( 'w' ) + 3 ) % 7,
				'opens'       => '08:00',
				'last_issue'  => '16:30',
				'closes'      => '17:00',
			)
		);
		wp_set_current_user( $this->operator );
		$response = $this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( 409, $response->get_status() );
		self::assertSame( 'waitcast_desk_closed', $this->errorCode( $response ) );
		$next = OpeningHours::nextOpening( $this->location, time() );
		self::assertNotNull( $next );
		self::assertStringContainsString( OpeningHours::inWords( $next, time() ), (string) ( $response->get_data()['message'] ?? '' ) );

		$state = $this->call( 'GET', '' )->get_data();
		self::assertTrue( $state['desks'][0]['closed'] ?? false );
		self::assertNull( $state['desk'] );
	}

	public function test_pause_resume_and_release(): void {
		wp_set_current_user( $this->operator );
		$break = array( 'reason' => 'break' );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( $this->call( 'POST', '/pause', $break ) ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( 400, $this->call( 'POST', '/pause' )->get_status(), 'A pause names its reason.' );
		self::assertSame( 'waitcast_pause_reason', $this->errorCode( $this->call( 'POST', '/pause', array( 'reason' => 'nap' ) ) ) );
		$paused = $this->call( 'POST', '/pause', $break )->get_data();
		self::assertFalse( $paused['desk']['open'], 'The desk is left free for another operator to take.' );
		self::assertSame( 'Break', $paused['pause']['label'] );
		self::assertSame( 'waitcast_paused', $this->errorCode( $this->call( 'POST', '/pause', $break ) ) );
		$this->waiting();
		self::assertSame( 'waitcast_desk_closed', $this->errorCode( $this->call( 'POST', '/call' ) ), 'A paused operator calls nothing.' );
		$resumed = $this->call( 'POST', '/resume' )->get_data();
		self::assertTrue( $resumed['desk']['open'] );
		self::assertNull( $resumed['pause'] );
		$released = $this->call( 'POST', '/release' );
		self::assertSame( 200, $released->get_status() );
		self::assertNull( $released->get_data()['desk'] );
	}

	public function test_the_console_issues_a_ticket_of_its_own_location_under_a_full_name(): void {
		wp_set_current_user( $this->operator );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( $this->call( 'POST', '/tickets', array( 'service' => $this->service, 'type' => 'priority', 'name' => 'Rui Lima' ) ) ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );

		foreach ( array( '', 'Rui', 'Rui 3', '  ' ) as $name ) {
			$refused = $this->call( 'POST', '/tickets', array( 'service' => $this->service, 'type' => 'priority', 'name' => $name ) );
			self::assertSame( 400, $refused->get_status(), "Name '{$name}'" );
			self::assertSame( 'waitcast_name_invalid', $this->errorCode( $refused ) );
		}
		self::assertSame( 0, $this->call( 'GET', '' )->get_data()['waiting']['total'], 'A refused name issues nothing.' );

		$issued = $this->call( 'POST', '/tickets', array( 'service' => $this->service, 'type' => 'priority', 'name' => "Rui D'Ávila" ) );
		self::assertSame( 201, $issued->get_status() );
		self::assertSame( 'PA001', $issued->get_data()['issued']['code'] );

		$unknown = $this->call( 'POST', '/tickets', array( 'service' => $this->service, 'type' => 'priority', 'name' => 'Ana Lima', 'tier' => 't9' ) );
		self::assertSame( 400, $unknown->get_status(), 'A level that does not exist is refused (#503).' );
		self::assertSame( 'waitcast_tier_unknown', $this->errorCode( $unknown ) );
		$elder = $this->call( 'POST', '/tickets', array( 'service' => $this->service, 'type' => 'priority', 'name' => 'Ana Lima', 'tier' => 't1' ) );
		self::assertSame( 'SA002', $elder->get_data()['issued']['code'], 'The console files the ticket under the level named.' );
		self::assertSame( 2, $elder->get_data()['waiting']['priority'] );
		self::assertSame( 1, $issued->get_data()['waiting']['priority'] );

		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue     = (int) Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Main' ) );
		$foreign   = (int) Services::insert( array( 'location_id' => $elsewhere, 'queue_id' => $queue, 'name' => 'Other' ) );
		$refused   = $this->call( 'POST', '/tickets', array( 'service' => $foreign, 'type' => 'general', 'name' => 'Rui Lima' ) );
		self::assertSame( 409, $refused->get_status() );
		self::assertSame( 'waitcast_unavailable', $this->errorCode( $refused ) );

		$named = array( 'service' => $this->service, 'type' => 'general', 'name' => 'Ana Souza' );
		self::assertSame( 201, $this->call( 'POST', '/tickets', $named )->get_status() );
		self::assertSame( 201, $this->call( 'POST', '/tickets', $named )->get_status(), 'The console does not check the name: the staff see the person (#405).' );
	}

	public function test_the_rule_says_how_the_call_order_orders_priority(): void {
		self::assertSame( array( 'order' => CallOrder::PRIORITY_ALWAYS, 'ratio' => 0 ), State::rule( $this->location ), 'The default orders priority first.' );

		$order             = CallOrder::general();
		$order['priority'] = CallOrder::PRIORITY_RATIO;
		$order['ratio']    = 3;
		CallOrder::saveGeneral( $order );
		self::assertSame( array( 'order' => CallOrder::PRIORITY_RATIO, 'ratio' => 3 ), State::rule( $this->location ), 'The rule is the call order\'s, one per location (#365).' );
		self::assertSame( array( 'order' => CallOrder::PRIORITY_RATIO, 'ratio' => 3 ), State::rule( 999999 ), 'A location gone reads as the general order.' );
	}

	public function test_each_priority_ticket_names_its_own_level(): void {
		wp_set_current_user( $this->operator );
		$top = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Maria Silva Oliveira', TicketService::SOURCE_CONSOLE, array( 'tier' => 't1' ) );
		self::assertIsArray( $top );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_CONSOLE ) );
		$chosen = $this->call( 'POST', '/desk', array( 'desk' => $this->desk ) )->get_data();
		self::assertSame( $top['ticket']['code'], $chosen['next']['code'] );
		$general = array_values( array_filter( $chosen['queue'], static fn( array $ticket ): bool => ! $ticket['priority'] ) );
		self::assertCount( 1, $general );
		self::assertSame( array( '', '', '' ), array( $general[0]['level'], $general[0]['level_color'], $general[0]['level_mark'] ), 'A general ticket names no level.' );
		self::assertSame( array( 'Priority 80+', 'red', '80+' ), array( $chosen['next']['level'], $chosen['next']['level_color'], $chosen['next']['level_mark'] ) );
		self::assertSame( array( 't1' => 1, 't2' => 0 ), $chosen['waiting']['tiers'] );
	}

	public function test_the_state_shows_the_next_ticket_the_queue_the_last_one_and_the_day(): void {
		global $wpdb;
		wp_set_current_user( $this->operator );
		$general = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER );
		$this->waiting( 'João Pedro dos Santos' );
		$priority = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, '', TicketService::SOURCE_CONSOLE );
		self::assertIsArray( $general );
		self::assertIsArray( $priority );
		$first_general = $general['ticket']['code'];

		$chosen = $this->call( 'POST', '/desk', array( 'desk' => $this->desk ) )->get_data();
		self::assertSame( $priority['ticket']['code'], $chosen['next']['code'], 'The desk serves priority first by default.' );
		self::assertTrue( $chosen['next']['priority'] );
		self::assertCount( 3, $chosen['queue'] );
		self::assertSame( array( 'total' => 3, 'priority' => 1, 'tiers' => array( 't1' => 0, 't2' => 1 ) ), $chosen['waiting'], 'A priority ticket that names no level waits with the last one (#504).' );
		self::assertSame( PriorityTiers::shown(), $chosen['tiers'] );
		self::assertSame( 'Priority service', $chosen['next']['level'] );
		self::assertSame( 'gold', $chosen['next']['level_color'] );
		self::assertSame( '', $chosen['next']['level_mark'], 'A level of several groups wears the icon (#512).' );
		self::assertNull( $chosen['last'] );
		self::assertSame( array( 'finished' => 0, 'absent' => 0, 'wait_mean' => null, 'service_mean' => null ), $chosen['figures'] );
		self::assertSame( 1, $chosen['open_desks'] );
		self::assertSame( array( 'order' => CallOrder::PRIORITY_ALWAYS, 'ratio' => 0 ), $chosen['rule'] );
		self::assertSame( array( array( 'id' => $this->service, 'name' => 'Enrolment', 'queue' => (int) Services::find( $this->service )['queue_id'] ) ), $chosen['services'] );
		foreach ( $chosen['queue'] as $ticket ) {
			self::assertStringNotContainsString( 'Silva', $ticket['name'], 'The queue carries abbreviated names only.' );
		}

		$first = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		$wpdb->update(
			Schema::table( Schema::TICKETS ),
			array(
				'issued_at' => time() - 600,
				'called_at' => time() - 300,
			),
			array( 'id' => $first )
		);
		$after = $this->call( 'POST', '/finish', array( 'ticket' => $first ) )->get_data();
		self::assertSame( $priority['ticket']['code'], $after['last']['code'] );
		self::assertFalse( $after['last']['absent'] );
		self::assertSame( 1, $after['figures']['finished'] );
		self::assertGreaterThanOrEqual( 300, $after['figures']['wait_mean'] );
		self::assertNotNull( $after['figures']['service_mean'] );
		self::assertCount( 2, $after['queue'] );
		self::assertSame( $first_general, $after['next']['code'] );

		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$second = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		$absent = $this->call( 'POST', '/absent', array( 'ticket' => $second ) )->get_data();
		self::assertSame( $first_general, $absent['last']['code'] );
		self::assertTrue( $absent['last']['absent'] );
		self::assertSame( 1, $absent['figures']['absent'] );
	}

	public function test_the_hooks_are_registered(): void {
		ConsoleController::register();
		self::assertSame( 10, has_action( 'rest_api_init', array( ConsoleController::class, 'routes' ) ) );
	}

	public function test_an_absent_priority_ticket_wears_its_one_mark(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		wp_set_current_user( $this->operator );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Rui Costa', TicketService::SOURCE_CONSOLE, array( 'tier' => 't1' ) ) );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$ticket = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( 200, $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) )->get_status() );
		$item = $this->call( 'GET', '' )->get_data()['absent']['list'][0];
		self::assertSame( array( 'Priority 80+', 'red', '80+' ), array( $item['level'], $item['level_color'], $item['level_mark'] ), 'The Absent tab draws the same one mark as the queue (#512).' );
	}

	public function test_the_absent_list_shows_only_when_the_location_lists_them(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => false ) ) );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$ticket = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		self::assertSame( 'waitcast_absent_off', $this->errorCode( $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) ) ), 'Off, a console drawn before cannot mark absent.' );
		self::assertSame(
			array(
				'mode'   => State::ABSENT_OFF,
				'list'   => array(),
				'page'   => array(
					'page'  => 1,
					'total' => 0,
					'size'  => State::PAGE_SIZE,
				),
				'absent' => 0,
			),
			$this->call( 'GET', '' )->get_data()['absent'],
			'Off lists nothing, and the console draws no Absent button.'
		);

		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		self::assertSame( 200, $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) )->get_status() );
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['enabled'] = false;
			}
		}
		CallOrder::saveGeneral( $order );
		$state = $this->call( 'GET', '' )->get_data();
		self::assertSame( State::ABSENT_SEE, $state['absent']['mode'], 'Marking on without a Returned block lists the tickets only.' );
		self::assertCount( 1, $state['absent']['list'] );
		$item = $state['absent']['list'][0];
		self::assertSame( 'A001', $item['code'] );
		self::assertSame( 'Ana S.', $item['name'], 'Abbreviated, as every ticket but the one served.' );
		self::assertSame( 'absent', $item['state'] );
		self::assertFalse( $item['can_return'], 'Without the Returned block the list is read only.' );

		self::assertTrue( Locations::update( $this->location, array( 'absent_full_names' => true ) ) );
		$this->waiting( 'Bruno Lima' );
		$state = $this->call( 'GET', '' )->get_data();
		self::assertSame( 'Ana Souza', $state['absent']['list'][0]['name'], 'The location shows absent names whole, so the operator can call them out loud (#510).' );
		self::assertSame( 'Bruno L.', $state['queue'][0]['name'], 'Only the Absent list: the queue keeps abbreviating.' );

		$refused = $this->call( 'POST', '/return', array( 'ticket' => $ticket ) );
		self::assertSame( 403, $refused->get_status() );
		self::assertSame( 'waitcast_return_off', $this->errorCode( $refused ), 'The server refuses what the button hides.' );
	}

	public function test_an_operator_returns_an_absent_ticket_and_is_asked_before_its_final_absence(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$serving = $this->call( 'POST', '/call' )->get_data()['serving'];
		self::assertSame( 1, $serving['returns_left'] );
		self::assertFalse( $serving['final_absence'] );
		$ticket = (int) $serving['id'];

		$state = $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) )->get_data();
		self::assertTrue( $state['absent']['list'][0]['can_return'] );
		self::assertSame( 1, $state['absent']['list'][0]['returns_left'] );

		$back = $this->call( 'POST', '/return', array( 'ticket' => $ticket ) );
		self::assertSame( 200, $back->get_status() );
		$item = $back->get_data()['absent']['list'][0];
		self::assertSame( 'returned', $item['state'] );
		self::assertFalse( $item['can_return'] );
		self::assertSame( 1, $back->get_data()['waiting']['total'], 'It waits again.' );
		self::assertSame( 'waitcast_not_absent', $this->errorCode( $this->call( 'POST', '/return', array( 'ticket' => $ticket ) ) ) );

		$serving = $this->call( 'POST', '/call' )->get_data()['serving'];
		self::assertSame( $ticket, $serving['id'] );
		self::assertSame( 0, $serving['returns_left'] );
		self::assertTrue( $serving['final_absence'], 'The console asks before this absence.' );

		$state = $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) )->get_data();
		self::assertFalse( $state['absent']['list'][0]['can_return'] );
		self::assertSame( 'This ticket has no return left.', $state['absent']['list'][0]['reason'] );
	}

	public function test_a_return_stays_at_the_operator_s_own_desk(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$ticket = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		$this->call( 'POST', '/absent', array( 'ticket' => $ticket ) );

		$other = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		wp_set_current_user( $other );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( $this->call( 'POST', '/return', array( 'ticket' => $ticket ) ) ), 'An operator without a desk returns nothing.' );

		$records = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => (int) Services::find( $this->service )['queue_id'], 'name' => 'Records', 'prefix_general' => 'R' ) );
		$narrow  = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
			)
		);
		$modes = array();
		foreach ( Services::where( array( 'location_id' => $this->location ) ) as $row ) {
			$modes[ (int) $row['id'] ] = $records === (int) $row['id'] ? Desks::MODE_ALL : Desks::MODE_NONE;
		}
		self::assertTrue( Desks::setModes( $narrow, $modes ) );
		$this->call( 'POST', '/desk', array( 'desk' => $narrow ) );
		$refused = $this->call( 'POST', '/return', array( 'ticket' => $ticket ) );
		self::assertSame( 403, $refused->get_status() );
		self::assertSame( 'waitcast_return_desk', $this->errorCode( $refused ) );
		self::assertSame( array(), $this->call( 'GET', '' )->get_data()['absent']['list'], 'A desk lists only what it could serve.' );
	}

	public function test_return_follows_the_window_and_the_returned_block(): void {
		global $wpdb;
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['window'] = 5;
			}
		}
		CallOrder::saveGeneral( $order );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$ticket = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		$item   = $this->call( 'POST', '/absent', array( 'ticket' => $ticket ) )->get_data()['absent']['list'][0];
		self::assertTrue( $item['can_return'] );
		$absent = (int) Tickets::find( $ticket )['absent_at'];
		self::assertSame( $absent + 5 * MINUTE_IN_SECONDS, $item['return_until'], 'The console disables Return at this moment without asking again.' );

		// The window passes.
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'absent_at' => time() - 6 * MINUTE_IN_SECONDS ), array( 'id' => $ticket ) );
		$item = $this->call( 'GET', '' )->get_data()['absent']['list'][0];
		self::assertFalse( $item['can_return'] );
		self::assertSame( 'The time to return this ticket is over.', $item['reason'] );
		self::assertLessThan( time(), $item['return_until'] );

		// No window: no deadline.
		CallOrder::saveGeneral( CallOrder::defaults() );
		self::assertNull( $this->call( 'GET', '' )->get_data()['absent']['list'][0]['return_until'] );

		// No Returned block: the list is read only, with no deadline either.
		$order = CallOrder::defaults();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['enabled'] = false;
			}
		}
		CallOrder::saveGeneral( $order );
		$absent = $this->call( 'GET', '' )->get_data()['absent'];
		self::assertSame( State::ABSENT_SEE, $absent['mode'], 'The console hides Return in this mode.' );
		self::assertFalse( $absent['list'][0]['can_return'] );
		self::assertNull( $absent['list'][0]['return_until'] );
	}

	public function test_the_queue_is_the_order_the_desk_will_call_in(): void {
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->waiting( 'Bruno Lima' );
		$late = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $late );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );

		$state = $this->call( 'GET', '' )->get_data();
		self::assertSame( $late['ticket']['code'], $state['queue'][0]['code'], 'Priority always first (#508): the list leads with the ticket Call takes.' );
		self::assertSame( $state['next']['code'], $state['queue'][0]['code'], 'The list and the next ticket agree.' );
		self::assertSame( array( 'A001', 'A002' ), array_slice( array_column( $state['queue'], 'code' ), 1 ) );
		self::assertSame( array( $late['ticket']['code'] ), array_column( Tickets::inOrder( array( PHP_INT_MAX, (int) $late['ticket']['id'] ) ), 'code' ), 'An id that is gone is left out.' );

		for ( $i = 0; $i < State::PAGE_SIZE; $i++ ) {
			$this->waiting( 'Carla Dias ' . chr( 65 + $i ) );
		}
		self::assertCount( State::PAGE_SIZE, $this->call( 'GET', '' )->get_data()['queue'], 'Only the first tickets are listed.' );
	}

	public function test_a_returned_ticket_says_where_it_went_back_in_the_queue(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		wp_set_current_user( $this->operator );
		$this->waiting( 'Ana Souza' );
		$this->waiting( 'Bruno Lima' );
		$this->waiting( 'Carla Dias' );
		$this->call( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$ticket = (int) $this->call( 'POST', '/call' )->get_data()['serving']['id'];
		$this->call( 'POST', '/absent', array( 'ticket' => $ticket ) );
		$queue = $this->call( 'POST', '/return', array( 'ticket' => $ticket ) )->get_data()['queue'];

		$back = array();
		foreach ( $queue as $item ) {
			$back[ $item['code'] ] = $item['back'];
		}
		self::assertSame(
			array(
				'A002' => null,
				'A001' => 2,
				'A003' => null,
			),
			$back,
			'Returned 2nd by default: one ticket waiting at the return goes before it.'
		);

		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['enabled'] = false;
			}
		}
		CallOrder::saveGeneral( $order );
		foreach ( $this->call( 'GET', '' )->get_data()['queue'] as $item ) {
			self::assertNull( $item['back'], 'Without a Returned block it is an ordinary ticket again.' );
		}
	}

	public function test_the_state_carries_the_desk_s_location_signal_only_with_a_desk(): void {
		wp_set_current_user( $this->operator );
		self::assertNull( $this->call( 'GET', '' )->get_data()['signal'], 'Without a desk the screen polls as before (#518).' );

		$chosen = $this->call( 'POST', '/desk', array( 'desk' => $this->desk ) )->get_data();
		self::assertSame(
			array(
				'url'       => Signal::url( (int) Desks::find( $this->desk )['location_id'] ),
				'heartbeat' => Signal::CONSOLE_HEARTBEAT,
			),
			$chosen['signal']
		);
		self::assertSame( 30, Signal::CONSOLE_HEARTBEAT, 'Thirty seconds, a decision (#518).' );
	}
}
