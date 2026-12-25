<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\Reinforcement;
use WaitCast\Queue\TicketNotices;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The app's notices for a ticket tied to an account (#68): the call, and the
 * turn near, once.
 *
 * @covers \WaitCast\Push\Reinforcement
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\TicketNotices
 */
final class PushReinforcementTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $service;
	private int $desk;

	/**
	 * What `site_pwa_push` was asked to send.
	 *
	 * @var list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'is_open' => true ) );
		$this->sent     = array();
		add_action(
			'site_pwa_push',
			function ( $users, $message, $kind ): void {
				$this->sent[] = array(
					'users'   => $users,
					'message' => $message,
					'kind'    => $kind,
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_push' );
		remove_all_filters( 'site_pwa_push_types' );
		parent::tear_down();
	}

	/**
	 * Issue a ticket, tied to an account or not.
	 *
	 * @param string $name   The name.
	 * @param int    $user   The account, 0 for a walk-in.
	 * @param int    $offset Seconds after NOW.
	 * @return array<string, mixed>
	 */
	private function issued( string $name, int $user = 0, int $offset = 0 ): array {
		$extra  = $user > 0 ? array( 'user_id' => $user ) : array();
		$source = $user > 0 ? TicketService::SOURCE_BOOKING : TicketService::SOURCE_ISSUER;
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, $source, $extra, self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * Call the next ticket at the desk and finish it.
	 *
	 * @param int $offset Seconds after NOW.
	 * @return array<string, mixed>
	 */
	private function callAndFinish( int $offset ): array {
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW + $offset );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::finish( (int) $ticket['id'], $this->desk, self::NOW + $offset + 1 ) );
		return $ticket;
	}

	/**
	 * The notices of one kind.
	 *
	 * @param string $kind The kind.
	 * @return list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private function of( string $kind ): array {
		return array_values( array_filter( $this->sent, static fn( array $sent ): bool => $kind === $sent['kind'] ) );
	}

	public function test_it_declares_both_kinds_on_the_app_filter(): void {
		Reinforcement::register();
		$types = apply_filters( 'site_pwa_push_types', array( 'other' => array( 'label' => 'Other' ) ) );
		self::assertArrayHasKey( 'other', $types, 'the kinds already declared stay' );
		self::assertSame( 'Your turn is near', $types[ Reinforcement::KIND_NEAR ]['label'] );
		self::assertSame( 'Your ticket was called', $types[ Reinforcement::KIND_CALLED ]['label'] );
		self::assertTrue( $types[ Reinforcement::KIND_CALLED ]['default'] );
		self::assertIsArray( Reinforcement::types( 'not an array' ), 'a broken filter value starts over' );
	}

	public function test_a_call_tells_the_account_where_to_go_without_a_name(): void {
		$user   = self::factory()->user->create();
		$ticket = $this->issued( 'Maria Silva', $user );
		$this->callAndFinish( 100 );

		$called = $this->of( Reinforcement::KIND_CALLED );
		self::assertCount( 1, $called );
		self::assertSame( $user, $called[0]['users'] );
		self::assertSame( 'Ticket ' . $ticket['code'] . ' was called', $called[0]['message']['title'] );
		self::assertSame( 'Go to Desk 2.', $called[0]['message']['body'] );
		self::assertSame( 'waitcast-ticket-' . $ticket['id'], $called[0]['message']['tag'] );
		self::assertTrue( $called[0]['message']['urgent'] ?? false, 'the call skips Site PWA\'s cron queue' );
		self::assertSame( Reinforcement::CALLED_TTL, $called[0]['message']['ttl'] ?? null, 'a call held too long is dropped (#344)' );
		self::assertStringNotContainsString( 'Maria', implode( ' ', $called[0]['message'] ), 'no name on a locked screen' );
	}

	public function test_a_desk_gone_since_sends_to_the_service_desk(): void {
		$ticket            = $this->issued( 'Maria Silva', self::factory()->user->create() );
		$ticket['desk_id'] = 999999;
		Reinforcement::called( $ticket );
		self::assertSame( 'Go to the service desk.', $this->of( Reinforcement::KIND_CALLED )[0]['message']['body'] );
	}

	public function test_a_walk_in_ticket_gets_nothing(): void {
		$this->issued( 'Ana Souza' );
		$this->issued( 'Bia Lima', 0, 1 );
		$this->callAndFinish( 100 );
		self::assertSame( array(), $this->sent );
	}

	public function test_the_turn_near_is_told_once_when_two_or_fewer_are_ahead(): void {
		$user = self::factory()->user->create();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->issued( 'Walk In ' . chr( 65 + $i ), 0, $i );
		}
		$booked = $this->issued( 'Maria Silva', $user, 10 );

		// 4 ahead → call → 3 ahead: not yet.
		$this->callAndFinish( 100 );
		self::assertSame( array(), $this->of( Reinforcement::KIND_NEAR ) );

		// 2 ahead: told.
		$this->callAndFinish( 200 );
		$near = $this->of( Reinforcement::KIND_NEAR );
		self::assertCount( 1, $near );
		self::assertSame( $user, $near[0]['users'] );
		self::assertSame( 'Ticket ' . $booked['code'] . ': your turn is near', $near[0]['message']['title'] );
		self::assertSame( '2 tickets are ahead of yours. Stay close to the panel.', $near[0]['message']['body'] );
		self::assertSame( 'waitcast-ticket-' . $booked['id'], $near[0]['message']['tag'], 'the call replaces it on the device' );
		self::assertArrayNotHasKey( 'urgent', $near[0]['message'], 'the turn near waits on the queue' );
		self::assertSame( Reinforcement::NEAR_TTL, $near[0]['message']['ttl'] ?? null, 'a near notice held too long is dropped (#344)' );
		$row = Tickets::find( (int) $booked['id'] );
		self::assertIsArray( $row );
		self::assertTrue( $row['near_sent'] );

		// 1 and 0 ahead: never again.
		$this->callAndFinish( 300 );
		$this->callAndFinish( 400 );
		self::assertCount( 1, $this->of( Reinforcement::KIND_NEAR ) );

		// Its own call.
		$this->callAndFinish( 500 );
		self::assertCount( 1, $this->of( Reinforcement::KIND_CALLED ) );
	}

	public function test_the_next_ticket_is_told_it_is_next(): void {
		$this->issued( 'Ana Souza' );
		$this->issued( 'Bia Lima', 0, 1 );
		$this->issued( 'Maria Silva', self::factory()->user->create(), 2 );
		$this->callAndFinish( 100 );
		self::assertSame( '1 ticket is ahead of yours. Stay close to the panel.', $this->of( Reinforcement::KIND_NEAR )[0]['message']['body'] );

		$this->sent = array();
		$this->issued( 'Carla Dias', self::factory()->user->create(), 3 );
		Reinforcement::near( (int) Services::find( $this->service )['queue_id'], (string) wp_date( 'Y-m-d', self::NOW ) );
		$near = $this->of( Reinforcement::KIND_NEAR );
		self::assertCount( 1, $near, 'Carla, two ahead, is told; Maria was told already' );
		self::assertStringContainsString( '2 tickets are ahead', (string) $near[0]['message']['body'] );
	}

	public function test_mark_near_flips_once(): void {
		$ticket = $this->issued( 'Maria Silva', self::factory()->user->create() );
		self::assertTrue( TicketNotices::markNear( (int) $ticket['id'] ) );
		self::assertFalse( TicketNotices::markNear( (int) $ticket['id'] ), 'a second desk gets false' );
		self::assertSame( array(), TicketNotices::awaitingNear( (int) $ticket['queue_id'], (string) $ticket['day'] ) );
	}

	public function test_the_column_exists_and_the_revision_moved(): void {
		global $wpdb;
		self::assertGreaterThanOrEqual( 8, Schema::REVISION );
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( Schema::TICKETS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the test schema.
		self::assertContains( 'near_sent', $columns );
	}
}
