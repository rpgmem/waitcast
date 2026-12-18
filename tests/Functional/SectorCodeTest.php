<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Migrator;
use WaitCast\Database\Schema;
use WaitCast\Database\SectorCodeMigration;
use WaitCast\Database\TableRepository;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Sequences;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Queue\Codes;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Sector codes (#569): a queue's code opens its tickets' codes, each queue
 * counts on its own, and the sector shows only where sectors meet.
 *
 * @covers \WaitCast\Queue\Codes
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\Sequences
 * @covers \WaitCast\Model\Locations
 * @covers \WaitCast\Database\SectorCodeMigration
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\LocationsPage
 */
final class SectorCodeTest extends WP_UnitTestCase {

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
		$this->hr       = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Recursos Humanos' ) );
		$this->finance  = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Financeiro' ) );
		$this->leave    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'Leave' ) );
		$this->payment  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payment' ) );
		$this->resetPage();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetPage();
		parent::tear_down();
	}

	/**
	 * No test sees another's refused form.
	 */
	private function resetPage(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			( new \ReflectionProperty( LocationsPage::class, $name ) )->setValue( null, array() );
		}
	}

	/**
	 * Issue a ticket now.
	 *
	 * @param int    $service The service.
	 * @param string $type    The type.
	 * @param string $tier    A priority ticket's level.
	 * @return array{ticket: array<string, mixed>, token: string}
	 */
	private function issue( int $service, string $type = TicketService::TYPE_GENERAL, string $tier = '' ): array {
		$issued = TicketService::issue( $service, $type, 'Ana Souza', TicketService::SOURCE_CONSOLE, array( 'tier' => $tier ), time() );
		self::assertIsArray( $issued, $issued instanceof WP_Error ? $issued->get_error_message() : '' );
		return $issued;
	}

	/**
	 * A paired panel of the location.
	 *
	 * @param list<int> $queues The queues it shows; none for every one.
	 * @return array<string, mixed>
	 */
	private function panel( array $queues ): array {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$id = (int) $claim['device']['id'];
		self::assertIsArray( Config::save( $id, array( 'queues' => $queues ) ) );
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

	public function test_a_queue_takes_a_code_suggested_from_its_name(): void {
		self::assertSame( 'RH', Queues::find( $this->hr )['code'] ?? null, 'The initials of a name of several words.' );
		self::assertSame( 'FIN', Queues::find( $this->finance )['code'] ?? null, 'The first three letters of one word.' );
		self::assertSame( 'FINA', Queues::suggest( 'Financeiro', $this->location ), 'A taken code grows a letter.' );
		self::assertSame( 'FIN', Queues::suggest( 'Financeiro', $this->location, $this->finance ), 'Its own code is not taken.' );
		self::assertSame( 'SA', Queues::suggest( 'Sala de Atendimento', $this->location ), 'A joining word is skipped.' );
		self::assertSame( 'ACA', Queues::suggest( 'Ação', $this->location ), 'Accents are dropped.' );
		self::assertSame( 'XQ', Queues::suggest( 'X', $this->location ), 'One letter is padded to two.' );
		self::assertSame( 'QQ', Queues::suggest( '123', $this->location ), 'A name with no letter still gets a code.' );
		Queues::insert( array( 'location_id' => $this->location, 'name' => 'Fin', 'code' => 'FINA' ) );
		$next = Queues::suggest( 'Financeiro', $this->location );
		self::assertMatchesRegularExpression( '/^[A-Z]{2,4}$/', $next );
		self::assertNotContains( $next, array( 'FIN', 'FINA' ), 'With both taken, another free code.' );
	}

	public function test_a_code_is_unique_in_its_location_and_two_to_four_letters(): void {
		$taken = Queues::insert( array( 'location_id' => $this->location, 'name' => 'Other', 'code' => 'RH' ) );
		self::assertInstanceOf( WP_Error::class, $taken );
		self::assertSame( Queues::CODE_TAKEN, $taken->get_error_code() );
		self::assertSame( 'code', $taken->get_error_data()['column'] ?? null );

		$elsewhere = (int) Locations::insert( array( 'name' => 'Annex' ) );
		self::assertIsInt( Queues::insert( array( 'location_id' => $elsewhere, 'name' => 'Other', 'code' => 'RH' ) ), 'Another location may use it.' );
		foreach ( array( 'R', 'RHRHR', 'R1', 'rh' ) as $bad ) {
			self::assertInstanceOf( WP_Error::class, Queues::update( $this->hr, array( 'code' => $bad ) ), $bad );
		}
	}

	public function test_the_migration_gives_every_queue_without_a_code_one_and_changes_nothing_twice(): void {
		global $wpdb;
		$wpdb->update( Schema::table( Schema::QUEUES ), array( 'code' => '' ), array( 'location_id' => $this->location ) );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::QUEUES );

		self::assertSame( 2, SectorCodeMigration::run() );
		self::assertSame( 'RH', Queues::find( $this->hr )['code'] ?? null );
		self::assertSame( 'FIN', Queues::find( $this->finance )['code'] ?? null );
		self::assertSame( 0, SectorCodeMigration::run(), 'A queue with a code is left alone.' );

		$wpdb->update( Schema::table( Schema::QUEUES ), array( 'code' => '' ), array( 'id' => $this->hr ) );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::QUEUES );
		update_option( Migrator::REVISION_OPTION, Schema::REVISION - 1 );
		Migrator::install();
		self::assertSame( 'RH', Queues::find( $this->hr )['code'] ?? null, 'The migrator runs the step.' );
	}

	public function test_a_location_made_before_the_choice_stays_per_service(): void {
		$old = (int) Locations::insert( array( 'name' => 'Old' ) );
		self::assertSame( Locations::CODE_SERVICE, Locations::find( $old )['code_mode'] ?? null );
		self::assertFalse( Locations::bySector( Locations::find( $old ) ) );
		self::assertTrue( Locations::bySector( Locations::find( $this->location ) ) );
		self::assertFalse( Locations::bySector( null ) );

		$queue   = (int) Queues::insert( array( 'location_id' => $old, 'name' => 'Main' ) );
		$service = (int) Services::insert( array( 'location_id' => $old, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$ticket  = $this->issue( $service )['ticket'];
		self::assertSame( 'A001', $ticket['code'] );
		self::assertSame( '', $ticket['sector'] );
		self::assertSame( 'A001', Codes::shown( $ticket, true ), 'A ticket with no sector always shows its code.' );
		self::assertSame( 'A001', Codes::full( $ticket ) );
		self::assertSame( 'A001', Codes::short( $ticket ) );
		self::assertFalse( Codes::forwarded( $ticket ) );
	}

	public function test_each_sector_numbers_its_tickets_from_one(): void {
		$first  = $this->issue( $this->leave )['ticket'];
		$second = $this->issue( $this->payment )['ticket'];
		$third  = $this->issue( $this->leave )['ticket'];
		self::assertSame( array( 'RH001', 'FIN001', 'RH002' ), array( $first['code'], $second['code'], $third['code'] ) );
		self::assertSame( array( 'RH', 'FIN', 'RH' ), array( $first['sector'], $second['sector'], $third['sector'] ) );
		self::assertSame( array( 1, 1, 2 ), array( $first['number'], $second['number'], $third['number'] ) );

		$level    = PriorityTiers::last();
		$priority = $this->issue( $this->leave, TicketService::TYPE_PRIORITY, $level['id'] )['ticket'];
		self::assertSame( 'RH' . $level['letter'] . '003', $priority['code'], 'Single numbering: one count per sector, the level\'s letter after the sector.' );

		Locations::update( $this->location, array( 'numbering' => Locations::NUMBERING_SEPARATE ) );
		$apart = $this->issue( $this->leave, TicketService::TYPE_PRIORITY, $level['id'] )['ticket'];
		self::assertSame( 'RH' . $level['letter'] . '001', $apart['code'], 'Separate numbering: priority tickets count apart, within the sector.' );
		self::assertSame( 'RH004', $this->issue( $this->leave )['ticket']['code'] );
	}

	public function test_the_counter_follows_the_ticket_s_sector(): void {
		$location = Locations::find( $this->location ) ?? array();
		self::assertSame( 'sRH', Sequences::kind( $location, TicketService::TYPE_GENERAL, 'RH' ) );
		self::assertSame( 'sRH', Sequences::kind( $location, TicketService::TYPE_PRIORITY, 'RH' ), 'Single numbering shares the sector\'s count.' );
		self::assertSame( '', Sequences::kind( $location, TicketService::TYPE_PRIORITY ), 'No sector: the location\'s count.' );
		$location['numbering'] = Locations::NUMBERING_SEPARATE;
		self::assertSame( 'sRHp', Sequences::kind( $location, TicketService::TYPE_PRIORITY, 'RH' ) );
		self::assertSame( 'sRH', Sequences::kind( $location, TicketService::TYPE_GENERAL, 'RH' ) );
		self::assertSame( Sequences::KIND_PRIORITY, Sequences::kind( $location, TicketService::TYPE_PRIORITY ) );
	}

	public function test_codes_show_the_sector_only_where_sectors_meet(): void {
		$ticket = $this->issue( $this->leave )['ticket'];
		self::assertSame( '001', Codes::short( $ticket ) );
		self::assertSame( 'RH 001', Codes::full( $ticket ) );
		self::assertSame( '001', Codes::shown( $ticket, false ) );
		self::assertSame( 'RH 001', Codes::shown( $ticket, true ) );
		self::assertFalse( Codes::forwarded( $ticket ) );

		$moved = array( 'queue_id' => $this->finance ) + $ticket;
		self::assertTrue( Codes::forwarded( $moved ) );
		self::assertSame( 'RH 001', Codes::shown( $moved, false ), 'Forwarded to another sector, it shows where it came from.' );
		self::assertTrue( Codes::forwarded( array( 'queue_id' => 999999 ) + $ticket ), 'A queue gone is not its sector.' );
		self::assertSame( 'XY1', Codes::short( array( 'code' => 'XY1', 'sector' => 'RH' ) ), 'A code that does not open with its sector stays whole.' );
	}

	public function test_a_panel_shows_the_sector_only_with_several_queues_and_never_speaks_it(): void {
		$hr     = $this->desk( array( $this->hr ) );
		$ticket = $this->issue( $this->leave )['ticket'];
		$this->issue( $this->leave );
		$called = TicketService::callNext( $hr['desk'], $hr['user'], time() );
		self::assertIsArray( $called );
		self::assertSame( $ticket['id'], $called['id'] );
		$day = LocationDay::day( $this->location, time() );

		$own = Board::view( $this->panel( array( $this->hr ) ), $day );
		self::assertSame( '001', $own['current']['code'] ?? null );
		self::assertSame( '001', $own['current']['voiced'] ?? null );
		self::assertSame( array( '002' ), array_column( $own['next'], 'code' ) );
		self::assertSame( array( '001' ), array_column( $own['calls'], 'code' ) );

		$reception = Board::view( $this->panel( array() ), $day );
		self::assertSame( 'RH 001', $reception['current']['code'] ?? null, 'A panel of every queue shows the sector.' );
		self::assertSame( '001', $reception['current']['voiced'] ?? null, 'The voice never says the sector code.' );
		self::assertSame( array( 'RH 002' ), array_column( $reception['next'], 'code' ) );
		self::assertSame( array( 'RH 001' ), array_column( $reception['calls'], 'code' ) );

		$forwarded = TicketService::forward( $ticket['id'], $hr['desk'], $this->payment );
		self::assertIsArray( $forwarded );
		$finance = Board::view( $this->panel( array( $this->finance ) ), $day );
		self::assertSame( array( 'RH 001' ), array_column( $finance['next'], 'code' ), 'Forwarded to Finance, its panel shows where it came from.' );
	}

	public function test_a_desk_of_several_queues_sees_the_sector(): void {
		$both   = $this->desk( array( $this->hr, $this->finance ) );
		$ticket = $this->issue( $this->leave );
		$this->issue( $this->payment );
		$state = State::forUser( $both['user'], time() );
		self::assertSame( array( 'RH 001', 'FIN 001' ), array_column( $state['queue'], 'code' ) );
		self::assertSame( 'RH 001', $state['next']['code'] ?? null );
		self::assertIsArray( TicketService::callNext( $both['desk'], $both['user'], time() ) );
		self::assertSame( 'RH 001', State::forUser( $both['user'], time() )['serving']['code'] ?? null );

		$one   = $this->desk( array( $this->finance ) );
		$state = State::forUser( $one['user'], time() );
		self::assertSame( array( '001' ), array_column( $state['queue'], 'code' ), 'A desk of one sector sees the short code.' );

		$found = View::ticket( $ticket['token'], time() );
		self::assertIsArray( $found );
		self::assertSame( 'RH 001', View::of( $found, time() )['code'] ?? null, 'Where several queues serve, the person reads the sector too (#591).' );
	}

	public function test_the_queues_tab_saves_the_mode_and_the_codes_under_the_lock(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post = fn( string $action, array $fields ): ?string => LocationsPage::process( $fields + array( 'waitcast_action' => $action, 'location' => (string) $this->location ) );

		self::assertIsString( $post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SERVICE ) ) );
		self::assertSame( Locations::CODE_SERVICE, Locations::find( $this->location )['code_mode'] ?? null );
		self::assertIsString( $post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => 'nonsense' ) ) );
		self::assertSame( Locations::CODE_SERVICE, Locations::find( $this->location )['code_mode'] ?? null, 'Anything else is per service.' );
		self::assertIsString( $post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SECTOR ) ) );
		self::assertSame( Locations::CODE_SECTOR, Locations::find( $this->location )['code_mode'] ?? null );
		self::assertIsString( $post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SEPARATE ) ) );
		self::assertSame( Locations::CODE_SECTOR, Locations::find( $this->location )['code_mode'] ?? null, 'A form without the field keeps the mode.' );

		self::assertIsString( $post( 'save_queues', array( 'queues' => array( $this->hr => array( 'name' => 'Recursos Humanos', 'code' => 'rhu' ) ) ) ) );
		self::assertSame( 'RHU', Queues::find( $this->hr )['code'] ?? null, 'Saved in capitals.' );
		self::assertNull( $post( 'save_queues', array( 'queues' => array( $this->hr => array( 'name' => 'Recursos Humanos', 'code' => 'R1' ) ) ) ) );
		self::assertSame( 'RHU', Queues::find( $this->hr )['code'] ?? null );
		self::assertSame(
			'Give the queue a code of 2 to 4 letters.',
			( new \ReflectionProperty( LocationsPage::class, 'errors' ) )->getValue()[ 'queue.' . $this->hr . '.code' ] ?? null
		);
		$this->resetPage();
		self::assertNull( $post( 'save_queues', array( 'queues' => array( $this->hr => array( 'name' => 'Recursos Humanos', 'code' => 'FIN' ) ) ) ) );
		self::assertSame( 'RHU', Queues::find( $this->hr )['code'] ?? null, 'Another queue\'s code is refused.' );

		$desk = Desks::insert( array( 'location_id' => $this->location, 'label' => 'Open', 'is_open' => true ) );
		self::assertIsInt( $desk );
		$this->resetPage();
		self::assertIsString( $post( 'save_queues', array( 'queues' => array( $this->hr => array( 'name' => 'People', 'code' => 'PE' ) ) ) ) );
		self::assertSame( 'People', Queues::find( $this->hr )['name'] ?? null, 'The name still saves.' );
		self::assertSame( 'RHU', Queues::find( $this->hr )['code'] ?? null, 'The code stays while a desk is open.' );
		self::assertNull( $post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SERVICE ) ) );
		self::assertSame( Locations::CODE_SECTOR, Locations::find( $this->location )['code_mode'] ?? null, 'The mode is locked too.' );

		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_QUEUES,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/name="queues\[' . $this->hr . '\]\[code\]"[^>]*value="RHU"[^>]*disabled/', $html );
		self::assertStringContainsString( 'It cannot change while a desk is open or a ticket is pending here.', $html );
		self::assertStringContainsString( 'name="code_mode" value="sector"  checked', str_replace( "checked='checked'", 'checked', $html ) );
	}

	public function test_per_sector_a_service_shows_no_letter_and_has_no_limit_of_26(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$post   = fn( array $fields ): ?string => LocationsPage::process( $fields + array( 'waitcast_action' => 'save_queues', 'location' => (string) $this->location ) );
		$render = function (): string {
			$_GET = array(
				'page'     => Menu::SLUG,
				'section'  => Menu::LOCATIONS,
				'location' => (string) $this->location,
				'tab'      => LocationsPage::TAB_QUEUES,
			);
			ob_start();
			LocationsPage::render();
			return (string) ob_get_clean();
		};

		$html = $render();
		self::assertStringNotContainsString( '[prefix_general]', $html, 'Per sector the letter opens no code, so it is not asked.' );
		self::assertStringNotContainsString( 'Its letter, one from A to Z', $html );
		self::assertStringNotContainsString( '>Letter</th>', $html, 'Nor a Letter column.' );
		self::assertStringContainsString( 'so a service needs no letter', $html );

		$letter = Services::find( $this->leave )['prefix_general'] ?? null;
		$saved  = $post(
			array(
				'services' => array(
					$this->leave => array(
						'name'     => 'Leave of absence',
						'queue_id' => (string) $this->hr,
						'active'   => '1',
					),
				),
			)
		);
		self::assertIsString( $saved );
		self::assertSame( 'Leave of absence', Services::find( $this->leave )['name'] ?? null );
		self::assertSame( $letter, Services::find( $this->leave )['prefix_general'] ?? null, 'A form without the letter keeps the stored one.' );

		for ( $i = 3; $i <= 27; $i++ ) {
			self::assertIsInt( Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'Service ' . $i ) ), 'Per sector, letters may repeat past 26.' );
		}
		self::assertNull( $post( array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SERVICE ) ) );
		self::assertSame( Locations::CODE_SECTOR, Locations::find( $this->location )['code_mode'] ?? null );
		self::assertSame(
			'Per service gives each service one letter, A to Z, and this location has 27 services. Keep Per sector, or remove services first.',
			( new \ReflectionProperty( LocationsPage::class, 'errors' ) )->getValue()['numbering'] ?? null
		);

		$last = Services::where( array( 'name' => 'Service 27' ) )[0]['id'] ?? 0;
		self::assertTrue( Services::delete( (int) $last ) );
		$this->resetPage();
		self::assertIsString( $post( array( 'numbering' => Locations::NUMBERING_SINGLE, 'code_mode' => Locations::CODE_SERVICE ) ) );
		self::assertSame( Locations::CODE_SERVICE, Locations::find( $this->location )['code_mode'] ?? null, 'With 26 services, Per service fits.' );
		self::assertSame( array(), Services::letterClashes( $this->location ), 'The 26 took a letter each.' );
		$refused = Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->hr, 'name' => 'One too many' ) );
		self::assertInstanceOf( WP_Error::class, $refused, 'Per service, the letter is unique again.' );
		self::assertSame( Services::LETTER_TAKEN, $refused->get_error_code() );

		$html = $render();
		self::assertStringContainsString( '[prefix_general]', $html );
		self::assertStringContainsString( 'Its letter, one from A to Z', $html );
		self::assertStringContainsString( '>Letter</th>', $html );
	}

	public function test_a_location_added_on_the_screen_numbers_by_sector(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$redirect = LocationsPage::process( array( 'waitcast_action' => 'add_location', 'name' => 'New' ) );
		self::assertIsString( $redirect );
		$added = Locations::where( array( 'name' => 'New' ) )[0] ?? null;
		self::assertIsArray( $added );
		self::assertSame( Locations::CODE_SECTOR, $added['code_mode'] );
		$queue = Queues::where( array( 'location_id' => (int) $added['id'] ) )[0] ?? null;
		self::assertSame( 'MQ', $queue['code'] ?? null, 'Its main queue has a code from the start.' );
	}
}
