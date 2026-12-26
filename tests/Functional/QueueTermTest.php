<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\Services;
use WaitCast\Queue\DayClose;
use WP_UnitTestCase;

/**
 * What a location calls its queues (#583): stored on the location, saved
 * from the Queues and services tab whatever the numbering lock, and read by
 * that location's tabs, its panels' settings and the console.
 *
 * @covers \WaitCast\Model\QueueTerm
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Console\State
 */
final class QueueTermTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Human resources',
			)
		);
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Enrolment',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * No test sees another's refused form.
	 */
	private function resetState(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			( new \ReflectionProperty( LocationsPage::class, $name ) )->setValue( null, array() );
		}
	}

	/**
	 * Save the Queues and services tab.
	 *
	 * @param array<string, mixed> $fields The fields.
	 */
	private function save( array $fields ): ?string {
		return LocationsPage::process(
			$fields + array(
				'waitcast_action' => 'save_queues',
				'location'        => (string) $this->location,
			)
		);
	}

	/**
	 * Print a tab of the location.
	 *
	 * @param string               $tab  The tab.
	 * @param array<string, string> $more More query arguments.
	 */
	private function render( string $tab, array $more = array() ): string {
		$_GET = $more + array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => $tab,
		);
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	public function test_every_term_carries_the_same_labels_and_an_unknown_one_reads_as_queue(): void {
		$keys = array_keys( QueueTerm::labels( QueueTerm::QUEUE ) );
		foreach ( QueueTerm::VALUES as $term ) {
			self::assertSame( $keys, array_keys( QueueTerm::labels( $term ) ), $term . ' names every label' );
			self::assertSame( QueueTerm::CONSOLE, array_keys( QueueTerm::console( $term ) ), $term . ' gives the console its labels' );
			self::assertSame( QueueTerm::ISSUER, array_keys( QueueTerm::issuer( $term ) ), $term . ' gives the issuer its labels' );
		}
		self::assertSame( QueueTerm::QUEUE, QueueTerm::of( null ) );
		self::assertSame( QueueTerm::QUEUE, QueueTerm::of( array( 'queue_term' => 'room' ) ) );
		self::assertSame( QueueTerm::AREA, QueueTerm::of( array( 'queue_term' => QueueTerm::AREA ) ) );
		self::assertSame( QueueTerm::QUEUE, QueueTerm::ofLocation( $this->location ), 'A new location calls them queues.' );
		self::assertSame( 'Add a sector', QueueTerm::text( QueueTerm::SECTOR, 'add' ) );
		self::assertSame( 'Add a queue', QueueTerm::text( 'room', 'add' ), 'An unknown term reads as Queue.' );
		self::assertSame( '', QueueTerm::text( QueueTerm::SECTOR, 'nonsense' ) );
	}

	public function test_the_model_refuses_a_term_off_the_list(): void {
		self::assertInstanceOf( \WP_Error::class, Locations::update( $this->location, array( 'queue_term' => 'room' ) ) );
		self::assertTrue( Locations::update( $this->location, array( 'queue_term' => QueueTerm::DEPARTMENT ) ) );
		self::assertSame( QueueTerm::DEPARTMENT, QueueTerm::ofLocation( $this->location ) );
	}

	public function test_the_tab_saves_the_term_even_while_the_numbering_is_locked(): void {
		Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
				'is_open'     => true,
			)
		);
		$this->save(
			array(
				'numbering'  => Locations::NUMBERING_SEPARATE,
				'queue_term' => QueueTerm::SECTOR,
			)
		);
		$row = (array) Locations::find( $this->location );
		self::assertSame( QueueTerm::SECTOR, $row['queue_term'], 'The term only renames, so no lock holds it.' );
		self::assertSame( Locations::NUMBERING_SINGLE, $row['numbering'], 'The numbering stays locked.' );

		$this->save( array() );
		self::assertSame( QueueTerm::SECTOR, QueueTerm::ofLocation( $this->location ), 'A form without the field keeps it.' );
		$this->save( array( 'queue_term' => 'room' ) );
		self::assertSame( QueueTerm::QUEUE, QueueTerm::ofLocation( $this->location ), 'Anything off the list is Queue.' );
	}

	public function test_the_location_s_tabs_and_notice_follow_its_term(): void {
		self::assertStringContainsString( 'Queues and services', $this->render( LocationsPage::TAB_QUEUES ) );
		Locations::update( $this->location, array( 'queue_term' => QueueTerm::SECTOR ) );

		$html = $this->render( LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) );
		foreach ( array( 'Sectors and services saved.', '<span>Sectors and services</span>', '<th scope="col">Sector</th>', 'Sector: Human resources', 'Add a sector', 'New sector', 'Delete sector', 'aria-label="Sector"' ) as $label ) {
			self::assertStringContainsString( $label, $html );
		}
		self::assertStringNotContainsString( 'Add a queue', $html );
		self::assertMatchesRegularExpression( '/<option value="sector"\s+selected/', $html );

		foreach ( Services::where( array( 'queue_id' => $this->queue ) ) as $service ) {
			Services::delete( (int) $service['id'] );
		}
		self::assertTrue( Queues::delete( $this->queue ) );
		self::assertStringContainsString( 'This location has no sector.', $this->render( LocationsPage::TAB_QUEUES ) );
		self::assertStringContainsString( 'Open Sectors and services', $this->render( LocationsPage::TAB_DESKS ) );
	}

	public function test_a_panel_s_settings_follow_its_location_s_term(): void {
		Locations::update( $this->location, array( 'queue_term' => QueueTerm::AREA ) );
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => Menu::DEVICES,
			'panel'   => (string) $claim['device']['id'],
		);
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Areas shown', $html );
		self::assertStringContainsString( 'With none on the right, the panel shows every area of its location.', $html );
		self::assertStringNotContainsString( 'Queues shown', $html );
	}

	public function test_the_console_state_carries_the_desk_location_s_labels(): void {
		$user = get_current_user_id();
		$desk = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		self::assertNull( State::forUser( $user, time() )['terms'], 'No desk, no labels.' );

		Locations::update( $this->location, array( 'queue_term' => QueueTerm::DEPARTMENT ) );
		self::assertIsArray( Shift::choose( $user, $desk, time() ) );
		$terms = State::forUser( $user, time() )['terms'];
		self::assertSame( 'Close the department\'s day', $terms['closeTitle'] );
		self::assertSame( 'Which department', $terms['which'] );
		self::assertSame( 'Issuing and calling stop at once for this department. For ' . DayClose::UNDO_SECONDS . ' seconds you can undo it.', $terms['closeNote'], 'The note holds its seconds.' );
	}
}
