<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Voice;
use WaitCast\Panel\Wake;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\PanelController;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The new-ticket alert after a panel's queues were idle (#545): when it is
 * raised, when it is not, and what the board carries.
 *
 * @covers \WaitCast\Panel\Wake
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Queue\Tickets
 */
final class PanelWakeTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;
	private int $panel;
	private int $issued = 0;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Wake::OPTION );
		delete_option( Emergency::OPTION );
		delete_option( Settings::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$this->panel = $this->pair();
	}

	private function pair(): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Issue a ticket.
	 *
	 * @return array<string, mixed>
	 */
	private function issue( string $source = TicketService::SOURCE_ISSUER, int $service = 0 ): array {
		$issued = TicketService::issue( $service > 0 ? $service : $this->service, TicketService::TYPE_GENERAL, 'Maria Silva ' . chr( 65 + $this->issued++ ), $source );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	/**
	 * Every ticket last moved some minutes ago.
	 */
	private function age( int $minutes ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_at = %d', Schema::table( Schema::TICKETS ), ( time() - $minutes * MINUTE_IN_SECONDS ) * 1000 ) );
	}

	/**
	 * Serve and finish every waiting ticket, then let them age.
	 */
	private function serveAll( int $minutes ): void {
		while ( is_array( $called = TicketService::callNext( $this->desk, $this->operator ) ) ) {
			TicketService::finish( (int) $called['id'], $this->desk );
		}
		$this->age( $minutes );
	}

	private function raised(): bool {
		return null !== Wake::current( $this->panel, time() );
	}

	public function test_a_ticket_after_the_idle_minutes_raises_the_alert_on_the_board(): void {
		$this->issue();
		self::assertFalse( $this->raised(), 'The day\'s first ticket does not alert by default.' );
		$this->serveAll( 10 );

		$this->issue();
		self::assertTrue( $this->raised() );
		$view = Board::view( (array) Devices::find( $this->panel ), (string) wp_date( 'Y-m-d' ) );
		self::assertSame( Voice::wakeDefault(), $view['wake']['text'] ?? null );
		self::assertSame( 'New ticket in the queue. Please wait to be called.', Voice::wakeDefault() );

		update_option( Settings::OPTION, array_merge( Settings::all(), array( 'wake_text' => '  <b>Look</b> up  ' ) ) );
		self::assertSame( 'Look up', Wake::current( $this->panel, time() )['text'] ?? null, 'The set text, plain.' );

		// Read from the raise, not from time(): a second can pass between the two.
		$raised = array_values( (array) get_option( Wake::OPTION ) );
		self::assertCount( 1, $raised );
		$at = (int) $raised[0]['at'];
		self::assertNull( Wake::current( $this->panel, $at + Wake::FRESH ), 'An alert older than FRESH is over.' );
		self::assertNotNull( Wake::current( $this->panel, $at + Wake::FRESH - 1 ) );
	}

	public function test_the_queues_are_not_idle_while_something_waits_moves_or_is_served(): void {
		$this->issue();
		$this->serveAll( 9 );
		$this->issue();
		self::assertFalse( $this->raised(), 'Nine minutes is not idle for ten.' );

		delete_option( Wake::OPTION );
		$this->age( 30 );
		$this->issue();
		self::assertFalse( $this->raised(), 'Another ticket waits: a second ticket close by alerts nothing.' );

		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		$this->age( 30 );
		$this->issue();
		self::assertFalse( $this->raised(), 'A ticket being served: not idle.' );
	}

	public function test_the_idle_minutes_and_the_first_ticket_follow_the_panel(): void {
		self::assertIsArray( Config::save( $this->panel, array( 'wake_first' => true ) ) );
		$this->issue();
		self::assertTrue( $this->raised(), 'Asked for, the day\'s first ticket alerts.' );

		delete_option( Wake::OPTION );
		self::assertIsArray( Config::save( $this->panel, array( 'wake_idle' => 30 ) ) );
		$this->serveAll( 29 );
		$this->issue();
		self::assertFalse( $this->raised() );
		$this->serveAll( 30 );
		$this->issue();
		self::assertTrue( $this->raised() );

		delete_option( Wake::OPTION );
		self::assertIsArray( Config::save( $this->panel, array( 'wake' => false ) ) );
		$this->serveAll( 60 );
		$this->issue();
		self::assertFalse( $this->raised(), 'Turned off, nothing alerts.' );
	}

	public function test_a_console_ticket_a_carried_one_closed_hours_and_an_emergency_alert_nothing(): void {
		$this->issue();
		$this->serveAll( 20 );
		$this->issue( TicketService::SOURCE_CONSOLE );
		self::assertFalse( $this->raised(), 'An operator\'s own ticket alerts nothing.' );

		$this->serveAll( 20 );
		$ticket                 = $this->issue();
		$ticket['carried_from'] = '2026-01-01';
		delete_option( Wake::OPTION );
		self::assertSame( array(), Wake::arrived( $ticket, false, time() ), 'A carried ticket never alerts.' );

		$ticket['carried_from'] = null;
		self::assertSame( array( $this->panel ), Wake::arrived( $ticket, false, time() ) );

		delete_option( Wake::OPTION );
		Closures::insert( array( 'location_id' => $this->location, 'day' => (string) wp_date( 'Y-m-d' ) ) );
		self::assertSame( array(), Wake::arrived( $ticket, false, time() ), 'Not outside the issuing hours.' );
		Closures::delete( (int) Closures::where( array( 'location_id' => $this->location ) )[0]['id'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertIsArray( Emergency::send( $this->location, Emergency::DEFAULT_LEVEL, 'Leave', '', 10, time() ) );
		self::assertSame( array(), Wake::arrived( $ticket, false, time() ), 'Not during an emergency.' );
	}

	public function test_a_forward_alerts_an_idle_queue_shown_apart_only(): void {
		$queue   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Records' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Records' ) );
		$records = $this->pair();
		self::assertIsArray( Config::save( $records, array( 'queues' => array( $queue ) ) ) );
		self::assertIsArray( Config::save( $this->panel, array( 'queues' => array( $this->queue ) ) ) );
		$both = $this->pair();
		self::assertIsArray( Config::save( $both, array( 'queues' => array( $this->queue, $queue ) ) ) );

		$this->issue( TicketService::SOURCE_ISSUER, $service );
		$this->serveAll( 15 );
		$this->issue( TicketService::SOURCE_CONSOLE );
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		delete_option( Wake::OPTION );

		self::assertIsArray( TicketService::forward( (int) $called['id'], $this->desk, $service ) );
		self::assertNotNull( Wake::current( $records, time() ), 'The target panel\'s idle queue is alerted.' );
		self::assertFalse( $this->raised(), 'Not on the panel the ticket was served under.' );

		self::assertNull( Wake::current( $both, time() ), 'A panel showing the queue it left was serving it.' );
		self::assertSame( 'console', Tickets::find( (int) $called['id'] )['source'] ?? null, 'Forwarded, an operator\'s own ticket alerts too.' );
	}

	public function test_a_content_only_or_revoked_panel_is_never_alerted_and_the_alert_moves_the_etag(): void {
		$content = $this->pair();
		self::assertIsArray( Config::save( $content, array( 'layout' => Config::LAYOUT_CONTENT_ONLY ) ) );
		$revoked = $this->pair();
		self::assertTrue( Pairing::revoke( $revoked, 1, time() ) );
		$this->issue();
		$this->serveAll( 20 );
		$day    = (string) wp_date( 'Y-m-d' );
		$ticket = $this->issue();
		delete_option( Wake::OPTION );
		$before = PanelController::etag( (array) Devices::find( $this->panel ), $day );

		self::assertSame( array( $this->panel ), Wake::arrived( $ticket, false, time() ) );
		self::assertNotSame( $before, PanelController::etag( (array) Devices::find( $this->panel ), $day ), 'A raised alert is news to the panel.' );
	}

	public function test_the_idle_minutes_save_in_steps_within_their_range(): void {
		self::assertSame( 10, Config::defaults()['wake_idle'] );
		self::assertTrue( Config::defaults()['wake'] );
		self::assertFalse( Config::defaults()['wake_first'] );
		foreach ( array( 5, 125, 12, 'x' ) as $refused ) {
			$error = Config::save( $this->panel, array( 'wake_idle' => $refused ) );
			self::assertWPError( $error, 'Refused: ' . $refused );
			self::assertSame( 'wake_idle', $error->get_error_data()['key'] ?? null );
		}
		self::assertSame( 120, Config::save( $this->panel, array( 'wake_idle' => '120' ) )['wake_idle'] ?? null );
		self::assertSame( 35, Config::wakeIdle( 37 ) );
		self::assertSame( 10, Config::wakeIdle( 0 ) );
		self::assertSame( 120, Config::wakeIdle( 999 ) );
		Devices::update( $this->panel, array( 'settings' => (string) wp_json_encode( array( 'wake_idle' => 43 ) ) ) );
		self::assertSame( 40, Config::of( (array) Devices::find( $this->panel ) )['wake_idle'], 'A stored value out of step reads leniently.' );
	}
}
