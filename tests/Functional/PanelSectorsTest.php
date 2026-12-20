<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Database\Migrator;
use WaitCast\Database\Schema;
use WaitCast\Database\ShowServiceMigration;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\PanelController;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a panel says of a sector (#589): where the called ticket's queue is
 * on a panel of several queues, the sector's name for the voice, and the
 * service only where the panel asks for it.
 *
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Database\ShowServiceMigration
 * @covers \WaitCast\Database\Migrator
 * @covers \WaitCast\Rest\PanelController
 */
final class PanelSectorsTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $hr;
	private int $finance;
	private int $leave;
	private int $payment;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert(
			array(
				'name'      => 'Head office',
				'code_mode' => Locations::CODE_SECTOR,
			)
		);
		$this->hr      = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Recursos Humanos',
				'place'       => '2nd floor, room 204',
			)
		);
		$this->finance = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Financeiro',
				'place'       => 'Annex',
			)
		);
		$this->leave   = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->hr,
				'name'        => 'Leave',
				'card_color'  => '#1d4ed8',
			)
		);
		$this->payment = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payment' ) );
	}

	/**
	 * Issue a ticket now.
	 *
	 * @return array<string, mixed>
	 */
	private function issue( int $service ): array {
		$issued = TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_CONSOLE, array(), time() );
		self::assertIsArray( $issued, $issued instanceof WP_Error ? $issued->get_error_message() : '' );
		return $issued['ticket'];
	}

	/**
	 * A paired panel of the location.
	 *
	 * @param list<int>            $queues The queues it shows; none for every one.
	 * @param array<string, mixed> $config More configuration.
	 * @return array<string, mixed>
	 */
	private function panel( array $queues, array $config = array() ): array {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$id = (int) $claim['device']['id'];
		self::assertIsArray( Config::save( $id, array( 'queues' => $queues ) + $config ) );
		$device = Devices::find( $id );
		self::assertIsArray( $device );
		return $device;
	}

	/**
	 * An open desk of the location, held by a new operator.
	 *
	 * @param list<int> $queues The queues it serves.
	 * @return array{desk: int, user: int}
	 */
	private function desk( array $queues ): array {
		$desk = Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk ' . implode( '-', $queues ) ) );
		self::assertIsInt( $desk );
		self::assertTrue( Desks::setQueues( $desk, $queues ) );
		$user = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $user, $desk, time() ) );
		return array(
			'desk' => $desk,
			'user' => $user,
		);
	}

	public function test_a_panel_of_several_queues_says_where_the_queue_is_and_names_the_sector(): void {
		$hr = $this->desk( array( $this->hr ) );
		$this->issue( $this->leave );
		self::assertIsArray( TicketService::callNext( $hr['desk'], $hr['user'], time() ) );
		$day = LocationDay::day( $this->location, time() );

		$reception = Board::view( $this->panel( array() ), $day );
		self::assertSame( '2nd floor, room 204', $reception['current']['place'] ?? null, 'Where the ticket\'s queue is.' );
		self::assertSame( 'Recursos Humanos', $reception['current']['sector'] ?? null, 'The voice names the sector.' );
		self::assertSame( '001', $reception['current']['voiced'] ?? null, 'And never spells its code.' );
		self::assertSame( array( '2nd floor, room 204' ), array_column( $reception['calls'], 'place' ) );
		self::assertSame( array( 'Recursos Humanos' ), array_column( $reception['calls'], 'sector' ) );

		$own = Board::view( $this->panel( array( $this->hr ) ), $day );
		self::assertSame( '', $own['current']['place'] ?? null, 'A panel of one queue never shows where it is.' );
		self::assertSame( '', $own['current']['sector'] ?? null, 'Nor names its own sector.' );

		$finance = $this->desk( array( $this->finance ) );
		$this->issue( $this->payment );
		self::assertIsArray( TicketService::callNext( $finance['desk'], $finance['user'], time() + 1 ) );
		$second = Board::view( $this->panel( array() ), $day );
		self::assertSame( 'FIN 001', $second['current']['code'] ?? null );
		self::assertSame( 'Financeiro', $second['current']['sector'] ?? null, 'Each call names its own sector.' );
		self::assertSame( 'Annex', $second['current']['place'] ?? null );

		$quiet = Board::view( $this->panel( array(), array( 'show_place' => false ) ), $day );
		self::assertSame( '', $quiet['current']['place'] ?? null, 'Turned off, where it is leaves.' );
		self::assertSame( 'Financeiro', $quiet['current']['sector'] ?? null, 'The voice still names the sector.' );
	}

	public function test_a_forwarded_ticket_names_the_sector_it_came_from_on_a_panel_of_one_queue(): void {
		$this->siteClockAtNoon();
		$hr      = $this->desk( array( $this->hr ) );
		$finance = $this->desk( array( $this->finance ) );
		$ticket  = $this->issue( $this->leave );
		self::assertIsArray( TicketService::callNext( $hr['desk'], $hr['user'], time() - 60 ) );
		self::assertIsArray( TicketService::forward( $ticket['id'], $hr['desk'], $this->payment ) );
		self::assertIsArray( TicketService::callNext( $finance['desk'], $finance['user'], time() ) );
		$day = LocationDay::day( $this->location, time() );

		$view = Board::view( $this->panel( array( $this->finance ) ), $day );
		self::assertSame( 'RH 001', $view['current']['code'] ?? null );
		self::assertSame( 'Recursos Humanos', $view['current']['sector'] ?? null, 'Its code names Human Resources, so the voice does.' );
		self::assertSame( '', $view['current']['place'] ?? null, 'A panel of one queue still shows no place.' );
	}

	public function test_a_location_numbered_by_service_names_no_sector(): void {
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SERVICE ) ) );
		$hr = $this->desk( array( $this->hr ) );
		$this->issue( $this->leave );
		self::assertIsArray( TicketService::callNext( $hr['desk'], $hr['user'], time() ) );

		$view = Board::view( $this->panel( array() ), LocationDay::day( $this->location, time() ) );
		self::assertSame( '', $view['current']['sector'] ?? null, 'A ticket numbered by service carries no sector.' );
		self::assertSame( '2nd floor, room 204', $view['current']['place'] ?? null, 'Where it is does not depend on the numbering.' );
	}

	public function test_the_service_shows_only_where_the_panel_turns_it_on_and_its_colour_stays(): void {
		$hr = $this->desk( array( $this->hr ) );
		$this->issue( $this->leave );
		$this->issue( $this->leave );
		self::assertIsArray( TicketService::callNext( $hr['desk'], $hr['user'], time() ) );
		$day = LocationDay::day( $this->location, time() );

		$plain = Board::view( $this->panel( array() ), $day );
		self::assertSame( '', $plain['current']['service'] ?? null, 'A new panel leaves the service out.' );
		self::assertSame( '#1d4ed8', $plain['current']['color'] ?? null, 'The call keeps its service\'s colour.' );
		self::assertSame( 'General', $plain['current']['kind'] ?? null, 'The kind always shows.' );
		self::assertSame( array( '' ), array_column( $plain['next'], 'service' ) );

		$named = Board::view( $this->panel( array(), array( 'show_service' => true ) ), $day );
		self::assertSame( 'Leave', $named['current']['service'] ?? null );
		self::assertSame( array( 'Leave' ), array_column( $named['next'], 'service' ) );
	}

	public function test_moving_or_renaming_a_queue_changes_the_panel_s_etag(): void {
		$device = $this->panel( array() );
		$day    = LocationDay::day( $this->location, time() );
		$before = PanelController::etag( $device, $day );
		self::assertTrue( Queues::update( $this->hr, array( 'place' => 'Ground floor' ) ) );
		$moved = PanelController::etag( $device, $day );
		self::assertNotSame( $before, $moved, 'A queue moved reaches the panel at its next poll.' );
		self::assertTrue( Queues::update( $this->hr, array( 'name' => 'Pessoal' ) ) );
		self::assertNotSame( $moved, PanelController::etag( $device, $day ), 'And a queue renamed.' );
	}

	public function test_the_migration_keeps_the_service_on_the_panels_that_existed(): void {
		$old     = $this->panel( array() );
		$chosen  = $this->panel( array() );
		$blank   = $this->panel( array() );
		$issuer  = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Totem', 1, time() );
		self::assertIsArray( $issuer );
		$claimed = Pairing::claim( $issuer['code'], '', time() );
		self::assertIsArray( $claimed );
		// Saved before the switch existed: no key at all.
		$stored = json_decode( (string) $old['settings'], true );
		self::assertIsArray( $stored );
		unset( $stored['show_service'] );
		self::assertTrue( Devices::update( (int) $old['id'], array( 'settings' => (string) wp_json_encode( $stored ) ) ) );
		self::assertTrue( Devices::update( (int) $blank['id'], array( 'settings' => null ) ) );

		self::assertSame( 0, ShowServiceMigration::run( 0 ), 'A fresh install skips it.' );
		self::assertSame( 0, ShowServiceMigration::run( ShowServiceMigration::REVISION ), 'An install already past it skips it.' );
		self::assertFalse( Config::of( (array) Devices::find( (int) $old['id'] ) )['show_service'] );

		self::assertSame( 2, ShowServiceMigration::run( ShowServiceMigration::REVISION - 1 ) );
		self::assertTrue( Config::of( (array) Devices::find( (int) $old['id'] ) )['show_service'], 'A panel that existed keeps the service.' );
		self::assertTrue( Config::of( (array) Devices::find( (int) $blank['id'] ) )['show_service'], 'Also one never configured.' );
		self::assertFalse( Config::of( (array) Devices::find( (int) $chosen['id'] ) )['show_service'], 'A panel that already chose keeps its choice.' );
		self::assertSame( 'Annex', Queues::find( $this->finance )['place'] ?? null );
		self::assertNull( Devices::find( (int) $claimed['device']['id'] )['settings'] ?? null, 'An issuer is never touched.' );
		self::assertSame( 0, ShowServiceMigration::run( ShowServiceMigration::REVISION - 1 ), 'Run again, it changes nothing.' );
	}

	public function test_an_update_from_before_the_revision_runs_the_step(): void {
		$old    = $this->panel( array() );
		$stored = json_decode( (string) $old['settings'], true );
		self::assertIsArray( $stored );
		unset( $stored['show_service'] );
		self::assertTrue( Devices::update( (int) $old['id'], array( 'settings' => (string) wp_json_encode( $stored ) ) ) );
		update_option( Migrator::REVISION_OPTION, ShowServiceMigration::REVISION - 1 );

		Migrator::install();
		self::assertTrue( Config::of( (array) Devices::find( (int) $old['id'] ) )['show_service'] );
		self::assertSame( Schema::REVISION, (int) get_option( Migrator::REVISION_OPTION ) );
	}
}
