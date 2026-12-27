<?php
/**
 * The new-ticket alert at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Config;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Wake;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * What the new-ticket alert (#892) relies on: every panel it reaches is
 * alerted past one that is skipped, the idle minutes count to the
 * millisecond, a raise prunes the alerts that are over, and a console reads
 * only an entry in shape, with the defaults an entry saved before #547 has.
 *
 * @covers \WaitCast\Panel\Wake
 */
final class WakeRulesTest extends WP_UnitTestCase {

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
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Enrolment',
			)
		);
		$this->desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
			)
		);
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
	}

	public function tear_down(): void {
		delete_option( Wake::OPTION );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	private function pair( string $kind = Devices::KIND_PANEL ): int {
		$pairing = Pairing::create( $kind, $this->location, 'Screen', 1, time() );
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
	private function issue(): array {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva ' . chr( 65 + $this->issued++ ), TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	/**
	 * Serve every waiting ticket, then mark every ticket last moved at a moment.
	 *
	 * @param int $changed_at Milliseconds.
	 */
	private function quiet( int $changed_at ): void {
		global $wpdb;
		while ( is_array( $called = TicketService::callNext( $this->desk, $this->operator ) ) ) {
			TicketService::finish( (int) $called['id'], $this->desk );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_at = %d', Schema::table( Schema::TICKETS ), $changed_at ) );
	}

	public function test_every_panel_reached_is_alerted_past_one_skipped(): void {
		$this->pair( Devices::KIND_ISSUER );
		$revoked = $this->pair();
		self::assertTrue( Pairing::revoke( $revoked, 1, time() ) );
		$slow = $this->pair();
		self::assertIsArray( Config::save( $slow, array( 'wake_idle' => 60 ) ) );
		$first  = $this->pair();
		$second = $this->pair();

		$this->issue();
		$this->quiet( ( time() - 20 * MINUTE_IN_SECONDS ) * 1000 );
		$ticket = $this->issue();
		delete_option( Wake::OPTION );
		self::assertSame( array( $first, $second ), Wake::arrived( $ticket, false, time() ) );
	}

	public function test_the_idle_minutes_count_to_the_millisecond(): void {
		$panel = $this->pair();
		$now   = time();
		$this->issue();
		$this->quiet( ( $now - Config::WAKE_IDLE_MIN * MINUTE_IN_SECONDS ) * 1000 + 100 );
		$ticket = $this->issue();
		delete_option( Wake::OPTION );
		self::assertSame( array(), Wake::arrived( $ticket, false, $now ), 'A tenth of a second short is not idle.' );
		self::assertSame( array( $panel ), Wake::arrived( $ticket, false, $now + 1 ) );
	}

	public function test_a_raise_prunes_the_alerts_that_are_over_and_is_not_autoloaded(): void {
		global $wpdb;
		$panel = $this->pair();
		$this->issue();
		$this->quiet( ( time() - 20 * MINUTE_IN_SECONDS ) * 1000 );
		$ticket = $this->issue();
		$now    = time();
		update_option(
			Wake::OPTION,
			array(
				901 => array(
					'id' => 'fake-over',
					'at' => $now - Wake::FRESH,
				),
				902 => array(
					'id' => 'fake-fresh',
					'at' => $now - Wake::FRESH + 1,
				),
			)
		);
		self::assertSame( array( $panel ), Wake::arrived( $ticket, false, $now ) );
		$kept = (array) get_option( Wake::OPTION );
		$expected = array( 902, $panel );
		sort( $expected );
		ksort( $kept );
		self::assertSame( $expected, array_keys( $kept ) );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Wake::OPTION ) );
		self::assertContains( $autoload, array( 'no', 'off' ) );
	}

	/**
	 * Store raised alerts as they are and read the console's.
	 *
	 * @param array<int|string, mixed> $raised The option.
	 * @param int                      $user   The operator.
	 * @return array<string, string>|null
	 */
	private function console( array $raised, int $location, int $user = 1 ): ?array {
		update_option( Wake::OPTION, $raised );
		return Wake::forConsole( $location, array( 1, 2 ), $user, 1000 );
	}

	public function test_a_console_reads_an_entry_in_shape_with_the_defaults_of_an_old_one(): void {
		update_option( Settings::OPTION, array_merge( Settings::all(), array( 'console_wake' => true ) ) );
		$entry = array(
			'id'       => 'fake-a',
			'at'       => 990,
			'location' => 7,
			'queue'    => 2,
			'ticket'   => 5,
			'by'       => 0,
		);

		self::assertSame(
			'5-990',
			$this->console(
				array(
					3 => array( 'location' => 8 ) + $entry,
					4 => $entry,
				),
				7
			)['id'] ?? null,
			'An entry of another location is passed over, not the end of the search.'
		);
		self::assertNull( $this->console( array( 'fake-key' => $entry ), 7 ), 'A key that is not a panel is out of shape.' );
		self::assertNull( $this->console( array( 4 => array_diff_key( $entry, array( 'id' => 0 ) ) ), 7 ), 'So is an entry without its id.' );

		self::assertNull( $this->console( array( 4 => array_diff_key( $entry, array( 'location' => 0 ) ) ), 1 ), 'Saved before #547, no console reads it.' );
		self::assertNull( $this->console( array( 4 => array_diff_key( $entry, array( 'queue' => 0 ) ) ), 7 ), 'Nor one without its queue.' );
		self::assertSame( '0-990', $this->console( array( 4 => array_diff_key( $entry, array( 'ticket' => 0 ) ) ), 7 )['id'] ?? null );
		self::assertSame( '5-990', $this->console( array( 4 => array_diff_key( $entry, array( 'by' => 0 ) ) ), 7, 1 )['id'] ?? null, 'Without who moved it, an issuer moved it.' );
	}
}
