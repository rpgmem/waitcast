<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\SettingsPage;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Voice;
use WaitCast\Panel\Wake;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * The new-ticket alert on an operator's console (#547): it follows a
 * panel's alert, only with the setting on, for a desk that serves the
 * ticket's queue, and never for the operator who moved the ticket.
 *
 * @covers \WaitCast\Panel\Wake
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Settings
 */
final class ConsoleWakeTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;
	private int $issued = 0;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Wake::OPTION );
		delete_option( Emergency::OPTION );
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$this->pair();
	}

	private function pair(): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Issue a ticket from the issuer.
	 *
	 * @return array<string, mixed>
	 */
	private function issue( int $service = 0 ): array {
		$issued = TicketService::issue( $service > 0 ? $service : $this->service, TicketService::TYPE_GENERAL, 'Maria Silva ' . chr( 65 + $this->issued++ ), TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	/**
	 * Serve and finish every waiting ticket, then let them age past idle.
	 */
	private function idle(): void {
		global $wpdb;
		while ( is_array( $called = TicketService::callNext( $this->desk, $this->operator ) ) ) {
			TicketService::finish( (int) $called['id'], $this->desk );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_at = %d', Schema::table( Schema::TICKETS ), ( time() - 30 * MINUTE_IN_SECONDS ) * 1000 ) );
	}

	private function on(): void {
		update_option( Settings::OPTION, array_merge( Settings::all(), array( 'console_wake' => true ) ) );
	}

	public function test_the_console_shows_a_panel_alert_only_with_the_setting_on(): void {
		self::assertFalse( Settings::consoleWake(), 'Off by default.' );
		$this->issue();
		$this->idle();
		$ticket = $this->issue();

		self::assertNull( State::forUser( $this->operator, time() )['wake'], 'Off: nothing, even with the panel alerted.' );

		$this->on();
		// The raise time is the stored one: the clock may cross a second after it.
		$raised = array_values( (array) get_option( Wake::OPTION ) );
		self::assertCount( 1, $raised );
		$at   = (int) $raised[0]['at'];
		$wake = State::forUser( $this->operator, time() )['wake'];
		self::assertSame( $ticket['id'] . '-' . $at, $wake['id'] ?? null );
		self::assertSame( Voice::wakeDefault(), $wake['text'] ?? null );
		self::assertNull( Wake::forConsole( $this->location, array( $this->queue ), $this->operator, $at + Wake::FRESH ), 'Over after FRESH, like the panel\'s.' );
		self::assertNotNull( Wake::forConsole( $this->location, array( $this->queue ), $this->operator, $at + Wake::FRESH - 1 ) );
	}

	public function test_only_a_desk_of_that_location_serving_the_queue_is_told(): void {
		$this->on();
		$this->issue();
		$this->idle();
		$this->issue();

		self::assertNotNull( Wake::forConsole( $this->location, array( $this->queue ), $this->operator, time() ) );
		self::assertNull( Wake::forConsole( $this->location, array( $this->queue + 1 ), $this->operator, time() ), 'A desk that does not serve the queue.' );
		self::assertNull( Wake::forConsole( $this->location + 1, array( $this->queue ), $this->operator, time() ), 'Another location.' );

		$free = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertNull( State::forUser( $free, time() )['wake'], 'An operator without a desk.' );
	}

	public function test_the_operator_who_forwarded_the_ticket_is_not_told(): void {
		$this->on();
		$records = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Records' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $records, 'name' => 'Records' ) );
		// A panel that shows only the queue the ticket goes to.
		self::assertIsArray( Config::save( $this->pair(), array( 'queues' => array( $records ) ) ) );
		// A ticket earlier today, so the queue's next one is not the day's first.
		$this->issue( $service );
		$this->idle();
		$this->issue();
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		delete_option( Wake::OPTION );

		wp_set_current_user( $this->operator );
		self::assertIsArray( TicketService::forward( (int) $called['id'], $this->desk, $service ) );
		self::assertNull( Wake::forConsole( $this->location, array( $records ), $this->operator, time() ), 'The forwarder moved it.' );
		$other = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertNotNull( Wake::forConsole( $this->location, array( $records ), $other, time() ), 'Another operator is told.' );
	}

	public function test_an_alert_saved_before_the_console_read_it_is_left_alone(): void {
		$this->on();
		update_option(
			Wake::OPTION,
			array(
				7 => array(
					'id' => 'abc',
					'at' => time(),
				),
			)
		);
		self::assertNull( Wake::forConsole( $this->location, array( $this->queue ), $this->operator, time() ) );
		self::assertNotNull( Wake::current( 7, time() ), 'The panel still reads it.' );
	}

	public function test_the_newest_alert_wins(): void {
		$this->on();
		$now = time();
		update_option(
			Wake::OPTION,
			array(
				1 => array( 'id' => 'a', 'at' => $now - 5, 'location' => $this->location, 'queue' => $this->queue, 'ticket' => 1, 'by' => 0 ),
				2 => array( 'id' => 'b', 'at' => $now - 1, 'location' => $this->location, 'queue' => $this->queue, 'ticket' => 2, 'by' => 0 ),
				3 => array( 'id' => 'c', 'at' => $now - 3, 'location' => $this->location, 'queue' => $this->queue, 'ticket' => 3, 'by' => 0 ),
			)
		);
		self::assertSame( '2-' . ( $now - 1 ), Wake::forConsole( $this->location, array( $this->queue ), $this->operator, $now )['id'] ?? null );
	}

	public function test_the_setting_saves_as_a_boolean(): void {
		self::assertTrue( SettingsPage::sanitize( array( 'console_wake' => '1' ) )['console_wake'] );
		self::assertFalse( SettingsPage::sanitize( array( 'console_wake' => '0' ) )['console_wake'] );
		$this->on();
		self::assertTrue( SettingsPage::sanitize( array( 'survey' => '1' ) )['console_wake'], 'The Settings screen\'s save, which leaves it out, keeps it.' );
	}
}
