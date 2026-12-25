<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationDayEnd;
use WaitCast\Admin\Menu;
use WaitCast\Admin\LocationStructure;
use WaitCast\Console\OperatorLocations;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * A location's queues, services and desks on its edit page (#46), and the
 * deletions the models refuse so today's tickets and desks stay whole.
 *
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Console\OperatorLocations
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\Services
 * @covers \WaitCast\Admin\LocationDayEnd
 * @covers \WaitCast\Admin\LocationHours
 */
final class LocationStructureTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main queue',
			)
		);
		$this->service  = (int) Services::insert(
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
	 * Post a form of this location.
	 *
	 * @param string               $action The action.
	 * @param array<string, mixed> $fields More fields.
	 */
	private function post( string $action, array $fields = array() ): ?string {
		return LocationsPage::process(
			$fields + array(
				'waitcast_action' => $action,
				'location'        => (string) $this->location,
			)
		);
	}

	/**
	 * Print a tab of the location.
	 *
	 * @param string $tab The tab.
	 */
	private function render( string $tab ): string {
		$_GET = array(
			'page'     => Menu::SLUG,
				'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => $tab,
		);
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * The posted row of the service as stored, with changes.
	 *
	 * @param array<string, string> $changes Field => value.
	 * @return array<string, string>
	 */
	private function serviceRow( array $changes = array() ): array {
		return $changes + array(
			'name'            => 'Enrolment',
			'queue_id'        => (string) $this->queue,
			'prefix_general'  => 'A',
			'position'        => '0',
			'active'          => '1',
		);
	}

	public function test_only_a_manager_of_locations_runs_a_structure_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$this->expectException( \WPDieException::class );
		$this->post( 'save_desks', array( 'new_desks' => array( 1 => array( 'label' => 'Desk 1' ) ) ) );
	}

	public function test_queues_and_services_are_saved_and_a_service_moves_queue(): void {
		$annex = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Annex',
			)
		);
		$redirect = $this->post(
			'save_queues',
			array(
				'queues'   => array(
					$this->queue => array(
						'name'     => 'Front',
						'position' => '1',
					),
				),
				'services' => array(
					$this->service => $this->serviceRow(
						array(
							'queue_id'       => (string) $annex,
							'prefix_general' => 'm',
							'active'         => '',
						)
					),
				),
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ), $redirect );
		$queue = Queues::find( $this->queue );
		self::assertNotNull( $queue );
		self::assertSame( 'Front', $queue['name'] );
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		self::assertSame( $annex, $service['queue_id'] );
		self::assertSame( 'M', $service['prefix_general'], 'A letter is upper-cased before it is checked.' );
		self::assertFalse( (bool) $service['active'] );
	}

	public function test_a_service_s_wait_target_saves_and_a_form_without_it_keeps_it(): void {
		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'wait_target' => '20' ) ) ) ) );
		self::assertSame( 20, Services::find( $this->service )['wait_target'] ?? null );

		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow() ) ) );
		self::assertSame( 20, Services::find( $this->service )['wait_target'] ?? null, 'A form printed before the column keeps the stored target.' );

		self::assertNull( $this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'wait_target' => '999' ) ) ) ) ) );
		self::assertSame( 20, Services::find( $this->service )['wait_target'] ?? null );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( '[wait_target]', $html );
		self::assertStringContainsString( 'value="999"', $html, 'A refused target keeps what was typed.' );
		self::assertStringContainsString( 'now 15 minutes', $html, 'The tab names the global target 0 follows.' );
	}

	public function test_a_service_s_card_colour_saves_from_a_swatch_or_the_colour_field(): void {
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'data-wc-card-color', $html );
		self::assertMatchesRegularExpression( '/name="services\[' . $this->service . '\]\[card_color\]" value=""\s+checked/', $html, 'A new service keeps the panel\'s colour.' );
		foreach ( Services::CARD_COLORS as $slug => $color ) {
			self::assertStringContainsString( 'is-card-' . $slug, $html );
			self::assertStringContainsString( 'value="' . $color . '"', $html );
		}

		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'card_color' => '#15803d' ) ) ) ) );
		self::assertSame( '#15803d', Services::find( $this->service )['card_color'] ?? null );
		self::assertMatchesRegularExpression( '/value="#15803d"\s+checked/', $this->render( LocationsPage::TAB_QUEUES ) );

		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow() ) ) );
		self::assertSame( '#15803d', Services::find( $this->service )['card_color'] ?? null, 'A form printed before the column keeps the stored colour.' );

		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'card_color' => 'custom', 'card_color_custom' => '#AB12CD' ) ) ) ) );
		self::assertSame( '#ab12cd', Services::find( $this->service )['card_color'] ?? null, 'The colour field is lower-cased before it is checked.' );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertMatchesRegularExpression( '/value="custom"\s+checked/', $html, 'A colour off the swatches ticks Another colour.' );
		self::assertStringContainsString( '[card_color_custom]" value="#ab12cd"', $html );

		$this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'card_color' => '' ) ) ) ) );
		self::assertSame( '', Services::find( $this->service )['card_color'] ?? null, 'The panel\'s colour again.' );

		self::assertNull( $this->post( 'save_queues', array( 'services' => array( $this->service => $this->serviceRow( array( 'card_color' => 'custom', 'card_color_custom' => 'blue' ) ) ) ) ) );
		self::assertSame( '', Services::find( $this->service )['card_color'] ?? null );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'Choose a card colour, or the panel colour.', $html );
		self::assertStringContainsString( '[card_color_custom]" value="blue"', $html, 'A refused colour keeps what was typed.' );
	}

	public function test_a_refused_row_keeps_what_was_typed_and_the_valid_rows_save(): void {
		$other = (int) Locations::insert( array( 'name' => 'Elsewhere' ) );
		$alien = (int) Queues::insert(
			array(
				'location_id' => $other,
				'name'        => 'Not here',
			)
		);
		self::assertNull(
			$this->post(
				'save_queues',
				array(
					'queues'   => array(
						$this->queue => array(
							'name'     => 'Front',
							'position' => '0',
						),
						$alien       => array(
							'name'     => 'Taken over',
							'position' => '0',
						),
					),
					'services' => array(
						$this->service => $this->serviceRow( array( 'prefix_general' => 'A1' ) ),
					),
				)
			)
		);
		$alien_row = Queues::find( $alien );
		self::assertNotNull( $alien_row );
		self::assertSame( 'Not here', $alien_row['name'], 'A row of another location is never written.' );
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		self::assertSame( 'A', $service['prefix_general'] );

		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'Use one letter, A to Z.', $html );
		self::assertStringContainsString( 'value="A1"', $html );
		self::assertStringContainsString( 'value="Front"', $html );
		self::assertStringNotContainsString( 'Taken over', $html );
	}

	public function test_queues_and_services_are_added_at_the_end_with_the_save(): void {
		$redirect = $this->post( 'save_queues', array( 'new_queues' => array( 3 => array( 'name' => 'Annex', 'code' => '' ) ) ) );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ), $redirect );
		$annex = Queues::where( array( 'name' => 'Annex' ) );
		self::assertCount( 1, $annex );
		self::assertSame( 1, $annex[0]['position'] );
		self::assertNotSame( '', $annex[0]['code'], 'A queue added with no code takes the suggested one.' );

		self::assertNotNull(
			$this->post(
				'save_queues',
				array(
					'new_services' => array(
						4 => array(
							'name'           => 'Records',
							'queue_id'       => (string) $annex[0]['id'],
							'prefix_general' => 'b',
						),
						5 => array(
							'name'     => 'Archive',
							'queue_id' => (string) $annex[0]['id'],
						),
						6 => array(
							'name'     => '',
							'queue_id' => (string) $annex[0]['id'],
						),
					),
				)
			)
		);
		$records = Services::where( array( 'name' => 'Records' ) );
		self::assertCount( 1, $records );
		self::assertSame( 'B', $records[0]['prefix_general'] );
		self::assertSame( 1, $records[0]['position'] );
		$archive = Services::where( array( 'name' => 'Archive' ) );
		self::assertCount( 1, $archive );
		self::assertNotContains( $archive[0]['prefix_general'], array( '', 'A', 'B' ), 'A service added with no letter takes a free one.' );
		self::assertCount( 3, Services::where( array( 'location_id' => $this->location ) ), 'A row left with no name is dropped.' );

		self::assertNull(
			$this->post(
				'save_queues',
				array(
					'new_queues'   => array( 7 => array( 'name' => 'Kept' ) ),
					'new_services' => array(
						8 => array(
							'name'           => 'Bad',
							'queue_id'       => (string) $this->queue,
							'prefix_general' => '1',
						),
					),
				)
			)
		);
		self::assertCount( 1, Queues::where( array( 'name' => 'Kept' ) ), 'The valid rows of a refused save are created.' );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'Use one letter, A to Z.', $html );
		self::assertStringContainsString( 'value="Bad"', $html, 'A refused row comes back with what was typed.' );
		self::assertStringNotContainsString( 'name="new_queues[7]', $html, 'A row that was created does not come back as one to add.' );
	}

	public function test_no_more_rows_are_added_at_once_than_the_limit(): void {
		$rows = array();
		for ( $key = 1; $key <= LocationStructure::NEW_ROWS_MAX + 5; $key++ ) {
			$rows[ $key ] = array( 'label' => 'Desk ' . $key );
		}
		$this->post( 'save_desks', array( 'new_desks' => array( 0 => array( 'label' => 'Key zero' ) ) + $rows ) );
		self::assertCount( LocationStructure::NEW_ROWS_MAX, Desks::where( array( 'location_id' => $this->location ) ) );
		self::assertSame( array(), Desks::where( array( 'label' => 'Key zero' ) ), 'Only a positive key is a row.' );
	}

	public function test_a_queue_with_services_or_waiting_tickets_is_not_deleted(): void {
		self::assertNull( $this->post( 'save_queues', array( 'delete_queues' => array( (string) $this->queue ) ) ) );
		self::assertStringContainsString( 'Move the services of this queue to another queue before deleting it.', $this->render( LocationsPage::TAB_QUEUES ) );

		$annex = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Annex',
			)
		);
		Services::update( $this->service, array( 'queue_id' => $annex ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER ) );
		Services::update( $this->service, array( 'queue_id' => $this->queue ) );
		$this->resetState();
		self::assertNull( $this->post( 'save_queues', array( 'delete_queues' => array( (string) $annex ) ) ), 'Its ticket still waits there.' );
		self::assertStringContainsString( 'Tickets still wait in this queue today.', $this->render( LocationsPage::TAB_QUEUES ) );
		self::assertNotNull( Queues::find( $annex ) );

		$empty = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Empty',
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ), $this->post( 'save_queues', array( 'delete_queues' => array( (string) $empty ) ) ) );
		self::assertNull( Queues::find( $empty ) );
	}

	public function test_a_service_a_desk_or_a_waiting_ticket_needs_is_not_deleted(): void {
		$records = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'R' ) );
		$desk    = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		self::assertTrue( Desks::setModes( $desk, array( $records => Desks::MODE_NONE ) ) );
		self::assertNull( $this->post( 'save_queues', array( 'delete_services' => array( (string) $this->service ) ) ) );
		self::assertStringContainsString( 'A desk serves only this service.', $this->render( LocationsPage::TAB_QUEUES ) );

		self::assertTrue( Desks::setModes( $desk, array() ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER ) );
		$this->resetState();
		self::assertNull( $this->post( 'save_queues', array( 'delete_services' => array( (string) $this->service ) ) ) );
		self::assertStringContainsString( 'Tickets of this service still wait today.', $this->render( LocationsPage::TAB_QUEUES ) );
		self::assertNotNull( Services::find( $this->service ) );

		$spare = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Spare',
			)
		);
		self::assertTrue( Desks::setModes( $desk, array( $spare => Desks::MODE_PRIORITY ) ) );
		self::assertTrue( Desks::update( $desk, array( 'service_id' => $spare ) ) );
		self::assertNotNull( $this->post( 'save_queues', array( 'delete_services' => array( (string) $spare ) ) ) );
		self::assertNull( Services::find( $spare ) );
		self::assertNull( Desks::find( $desk )['service_id'], 'A desk that took it first takes none first (#581).' );
		self::assertSame( array(), Desks::modes( $desk ), 'Its modes go with it.' );
	}

	public function test_a_row_marked_for_deletion_is_not_saved_and_a_refused_one_stays_marked(): void {
		self::assertNull(
			$this->post(
				'save_queues',
				array(
					'queues'        => array( $this->queue => array( 'name' => 'Renamed', 'code' => (string) ( Queues::find( $this->queue )['code'] ?? '' ) ) ),
					'delete_queues' => array( (string) $this->queue ),
				)
			)
		);
		self::assertSame( 'Main queue', Queues::find( $this->queue )['name'] ?? null, 'A marked row is never updated, even when its deletion is refused.' );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertMatchesRegularExpression( '/name="delete_queues\[\]" value="' . $this->queue . '"[^>]*checked/', $html, 'The refused deletion comes back marked, to undo or fix.' );
		self::assertStringContainsString( 'class="wc-admin-card wc-queue is-removing"', $html );

		$this->resetState();
		$records = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'R' ) );
		self::assertTrue( Desks::setModes( (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Only enrolment' ) ), array( $records => Desks::MODE_NONE ) ) );
		self::assertNull(
			$this->post(
				'save_queues',
				array(
					'services'        => array( $this->service => $this->serviceRow( array( 'name' => 'Renamed' ) ) ),
					'delete_services' => array( (string) $this->service ),
				)
			)
		);
		self::assertSame( 'Enrolment', Services::find( $this->service )['name'] ?? null );

		$this->resetState();
		$held     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Held' ) );
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertTrue( Desks::take( $held, $operator, time(), Shift::dayStart( time() ) ) );
		self::assertNull(
			$this->post(
				'save_desks',
				array(
					'desks'        => array( $held => array( 'label' => 'Renamed' ) ),
					'delete_desks' => array( (string) $held ),
				)
			)
		);
		self::assertSame( 'Held', Desks::find( $held )['label'] ?? null, 'A desk marked for deletion is not saved, even when it stays.' );

		$this->resetState();
		$desk = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->post(
			'save_desks',
			array(
				'desks'        => array( $desk => array( 'label' => 'Renamed' ) ),
				'delete_desks' => array( (string) $desk, 'x' ),
			)
		);
		self::assertNull( Desks::find( $desk ) );
	}

	public function test_another_locations_rows_are_never_deleted_from_here(): void {
		$other = (int) Locations::insert( array( 'name' => 'Elsewhere' ) );
		$queue = (int) Queues::insert(
			array(
				'location_id' => $other,
				'name'        => 'Theirs',
			)
		);
		$desk  = (int) Desks::insert(
			array(
				'location_id' => $other,
				'label'       => 'Theirs',
			)
		);
		$this->post( 'save_queues', array( 'delete_queues' => array( (string) $queue ) ) );
		$this->post( 'save_desks', array( 'delete_desks' => array( (string) $desk ) ) );
		self::assertNotNull( Queues::find( $queue ) );
		self::assertNotNull( Desks::find( $desk ) );
	}

	public function test_desks_are_added_saved_with_their_queues_and_services(): void {
		$records = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'R' ) );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_DESKS, array( 'done' => 'desks' ) ), $this->post( 'save_desks', array( 'new_desks' => array( 2 => array( 'label' => 'Desk 1' ) ) ) ) );
		$desk = Desks::where( array( 'location_id' => $this->location ) )[0];
		self::assertSame( array(), Desks::modes( (int) $desk['id'] ), 'A new desk serves every service in full.' );
		self::assertNull( $desk['service_id'] );

		$redirect = $this->post(
			'save_desks',
			array(
				'desks' => array(
					$desk['id'] => array(
						'label'    => 'Desk 2',
						'first'    => (string) $this->service,
						'position' => '4',
						'queues'   => array( (string) $this->queue, (string) $this->queue, 'x' ),
						'modes'    => array(
							$this->service => Desks::MODE_ALL,
							$records       => Desks::MODE_PRIORITY,
							'x'            => Desks::MODE_NONE,
							'7'            => 'sometimes',
						),
					),
				),
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_DESKS, array( 'done' => 'desks' ) ), $redirect );
		$saved = Desks::find( (int) $desk['id'] );
		self::assertNotNull( $saved );
		self::assertSame( 'Desk 2', $saved['label'] );
		self::assertSame( $this->service, $saved['service_id'], 'First is the service the desk takes first.' );
		self::assertSame( array( $this->queue ), Desks::queues( (int) $desk['id'] ) );
		self::assertSame( array( $records => Desks::MODE_PRIORITY ), Desks::modes( (int) $desk['id'] ), 'Only what is not served in full is stored.' );

		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertMatchesRegularExpression( '/name="desks\[' . $desk['id'] . '\]\[modes\]\[' . $records . '\]" value="priority"[^>]*checked/', $html );
		self::assertMatchesRegularExpression( '/name="desks\[' . $desk['id'] . '\]\[first\]" value="' . $this->service . '"[^>]*checked/', $html );

		$this->post(
			'save_desks',
			array(
				'desks' => array(
					$desk['id'] => array(
						'label' => 'Desk 2',
						'first' => (string) $this->service,
						'modes' => array( $this->service => Desks::MODE_NONE ),
					),
				),
			)
		);
		$saved = Desks::find( (int) $desk['id'] );
		self::assertNotNull( $saved );
		self::assertNull( $saved['service_id'], 'A service the desk does not serve is never first.' );
		self::assertSame( array( $this->service => Desks::MODE_NONE ), Desks::modes( (int) $desk['id'] ) );
		self::assertSame( array(), Desks::queues( (int) $desk['id'] ), 'No queue ticked is every queue.' );

		$this->post(
			'save_desks',
			array(
				'desks' => array(
					$desk['id'] => array(
						'label' => 'Desk 3',
						'first' => '0',
					),
				),
			)
		);
		self::assertSame( array( $this->service => Desks::MODE_NONE ), Desks::modes( (int) $desk['id'] ), 'A form that posts no table leaves the modes alone.' );
	}

	public function test_a_refused_desk_says_why_and_keeps_what_was_typed(): void {
		$desk = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		self::assertNull(
			$this->post(
				'save_desks',
				array(
					'desks' => array(
						$desk => array(
							'label'    => 'Desk 9',
							'first'    => '999999',
							'position' => '0',
						),
					),
				)
			)
		);
		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertStringContainsString( 'Choose one of this location&#039;s services.', $html );
		self::assertStringContainsString( 'value="Desk 9"', $html );

		$this->resetState();
		self::assertNull(
			$this->post(
				'save_desks',
				array(
					'desks' => array(
						$desk => array(
							'label' => 'Desk 1',
							'first' => (string) $this->service,
							'modes' => array( $this->service => Desks::MODE_NONE ),
						),
					),
				)
			)
		);
		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertStringContainsString( 'The desk must serve at least one service.', $html );
		self::assertMatchesRegularExpression( '/name="desks\[' . $desk . '\]\[modes\]\[' . $this->service . '\]" value="none"[^>]*checked/', $html, 'The refused table comes back as posted.' );
		self::assertSame( array(), Desks::modes( $desk ), 'Nothing of the refused table is stored.' );

		$this->resetState();
		self::assertNull( $this->post( 'save_desks', array( 'new_desks' => array( 9 => array( 'label' => str_repeat( 'x', 51 ) ) ) ) ) );
		self::assertStringContainsString( 'value="' . str_repeat( 'x', 51 ) . '"', $this->render( LocationsPage::TAB_DESKS ), 'A refused added desk comes back with what was typed.' );
	}

	public function test_a_desk_held_today_is_not_deleted_and_shows_who_holds_it(): void {
		$desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		$operator = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana "Lima"',
			)
		);
		self::assertTrue( Desks::take( $desk, $operator, time(), Shift::dayStart( time() ) ) );

		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertStringContainsString( 'Held by Ana &quot;Lima&quot;', $html );
		self::assertNull( $this->post( 'save_desks', array( 'delete_desks' => array( (string) $desk ) ) ) );
		self::assertStringContainsString( 'An operator holds this desk today.', $this->render( LocationsPage::TAB_DESKS ) );

		global $wpdb;
		// A shift of yesterday: the desk is free to delete today.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a fixture written past the model on purpose.
		$wpdb->update( \WaitCast\Database\Schema::table( \WaitCast\Database\Schema::DESKS ), array( 'opened_at' => Shift::dayStart( time() ) - 60 ), array( 'id' => $desk ) );
		wp_cache_flush();
		$this->resetState();
		self::assertNotNull( $this->post( 'save_desks', array( 'delete_desks' => array( (string) $desk ) ) ) );
		self::assertNull( Desks::find( $desk ) );
	}

	public function test_a_desk_left_for_a_pause_reads_free_with_who_why_and_since_when(): void {
		$desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		$operator = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana',
			)
		);
		$now      = time();
		self::assertIsArray( Shift::choose( $operator, $desk, $now ) );
		self::assertIsArray( Shift::pause( $operator, $now, 'lunch' ) );
		$rows = LocationStructure::desks( $this->location, array(), $now );
		self::assertSame( '', $rows[0]['held_by'] );
		self::assertSame( array( 'name' => 'Ana', 'label' => 'Lunch', 'since' => $now ), $rows[0]['pause'] );
		self::assertStringContainsString( 'Ana on a pause: Lunch, since ' . wp_date( (string) get_option( 'time_format' ), $now ), $this->render( LocationsPage::TAB_DESKS ) );

		$colleague = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $colleague, $desk, $now ) );
		self::assertNull( LocationStructure::desks( $this->location, array(), $now )[0]['pause'], 'A desk taken again shows its new holder alone.' );
	}

	public function test_the_tabs_print_their_forms_and_escape_names(): void {
		Services::update( $this->service, array( 'name' => 'Enrol <i>now</i>' ) );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'id="waitcast-location-queues"', $html );
		self::assertStringContainsString( 'form="waitcast-location-queues"', $html );
		self::assertStringContainsString( 'name="delete_services[]" value="' . $this->service . '"', $html );
		self::assertStringContainsString( 'name="delete_queues[]" value="' . $this->queue . '"', $html );
		self::assertStringContainsString( 'id="waitcast-new-service-' . $this->queue . '"', $html, 'Each queue offers its own Add a service.' );
		self::assertStringContainsString( 'id="waitcast-new-queue"', $html );
		self::assertSame( 1, substr_count( $html, '<form ' ), 'The tab is one form (#575).' );
		self::assertStringNotContainsString( '<i>now</i>', $html );

		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertStringContainsString( 'id="waitcast-location-desks"', $html );
		self::assertStringContainsString( 'No desk yet.', $html );
		self::assertStringContainsString( 'id="waitcast-new-desk"', $html );
		self::assertSame( 1, substr_count( $html, '<form ' ), 'The tab is one form (#575).' );
		self::assertSame( 'Enrol now', Services::find( $this->service )['name'], 'The model strips tags on write.' );
	}

	public function test_the_operators_of_a_location_are_chosen_on_its_desks_tab(): void {
		$ana    = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana',
			)
		);
		$reader = self::factory()->user->create( array( 'display_name' => 'Not an operator' ) );
		$branch = (int) Locations::insert( array( 'name' => 'Branch' ) );
		update_user_meta( $ana, OperatorLocations::META, array( $branch ) );

		$html = $this->render( LocationsPage::TAB_DESKS );
		self::assertStringContainsString( 'Operators of this location', $html );
		self::assertStringContainsString( '<span class="wc-transfer-name">Ana</span>', $html );
		self::assertStringContainsString( 'At another location', $html, 'Ana works at the branch only (#363).' );
		self::assertStringNotContainsString( 'Not an operator', $html, 'Only accounts that may call tickets are listed.' );

		self::assertStringContainsString( 'done=desks', (string) $this->post( 'save_desks', array( 'operators_posted' => '1', 'operators' => array( (string) $ana, (string) $reader ) ) ) );
		self::assertSame( array( $branch, $this->location ), OperatorLocations::of( $ana ) );
		self::assertSame( '', get_user_meta( $reader, OperatorLocations::META, true ), 'An account that may not call tickets is left alone.' );

		$this->post( 'save_desks', array( 'operators_posted' => '1' ) );
		self::assertSame( array( $branch ), OperatorLocations::of( $ana ), 'Unticked here, kept at the branch.' );

		Locations::delete( $branch );
		self::assertSame( array(), OperatorLocations::of( $ana ), 'A deleted location no longer limits anyone.' );
		$this->post( 'save_desks', array( 'operators_posted' => '1' ) );
		self::assertSame( '', get_user_meta( $ana, OperatorLocations::META, true ) );
	}

	public function test_a_queue_no_longer_asks_how_it_orders_or_where_a_return_enters(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		foreach ( array( 'priority_order', 'priority_ratio', 'return_position', 'return_after' ) as $field ) {
			self::assertStringNotContainsString( '[' . $field . ']', $html, 'The call order holds it since #365.' );
		}
		self::assertIsString( $this->post( 'save_queues', array( 'queues' => array( $this->queue => array( 'name' => 'Main queue', 'priority_ratio' => '99' ) ) ) ), 'A stale field posted is ignored.' );
		self::assertSame( 'Main queue', Queues::find( $this->queue )['name'] ?? null );
	}

	public function test_the_numbering_saves_only_while_nothing_is_open_or_pending(): void {
		$desk = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1', 'is_open' => true ) );
		self::assertNull( $this->post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SEPARATE ) ) );
		self::assertSame( Locations::NUMBERING_SINGLE, Locations::find( $this->location )['numbering'] ?? null, 'Refused while a desk is open.' );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'The numbering cannot change while a desk is open or a ticket is pending here.', $html );
		self::assertStringContainsString( '1 desks open and 0 tickets pending', $html );
		self::assertStringContainsString( 'data-wc-numbering-lock', $html );

		Desks::update( $desk, array( 'is_open' => false ) );
		self::assertSame(
			LocationsPage::url( $this->location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ),
			$this->post( 'save_queues', array( 'numbering' => Locations::NUMBERING_SEPARATE ) )
		);
		self::assertSame( Locations::NUMBERING_SEPARATE, Locations::find( $this->location )['numbering'] ?? null );
		self::assertNotNull( $this->post( 'save_queues', array( 'numbering' => 'nonsense' ) ) );
		self::assertSame( Locations::NUMBERING_SINGLE, Locations::find( $this->location )['numbering'] ?? null, 'Anything else is single.' );
		self::assertStringNotContainsString( 'data-wc-numbering-lock', $this->render( LocationsPage::TAB_QUEUES ) );
	}

	public function test_the_queues_tab_has_one_letter_per_service_and_flags_a_shared_one(): void {
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringNotContainsString( 'prefix_priority', $html );
		self::assertStringContainsString( 'placeholder="auto"', $html, 'An added service may leave its letter for a free one.' );
		self::assertStringNotContainsString( 'Services share a letter', $html );

		global $wpdb;
		$other = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records' ) );
		$wpdb->update( Schema::table( Schema::SERVICES ), array( 'prefix_general' => 'A' ), array( 'id' => $other ) );
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::SERVICES );
		self::assertSame( array( array( 'location_id' => $this->location, 'letter' => 'A', 'names' => array( 'Enrolment', 'Records' ) ) ), Services::letterClashes( $this->location ) );
		self::assertStringContainsString( 'Services share a letter', $this->render( LocationsPage::TAB_QUEUES ) );
	}

	public function test_a_queue_card_saves_its_hours_and_end_of_day(): void {
		$week = array(
			1 => array(
				'open'       => '1',
				'opens'      => '08:00',
				'last_issue' => '09:00',
				'closes'     => '09:30',
			),
		);
		$url  = $this->post(
			'save_queues',
			array(
				'queues'      => array(
					$this->queue => array(
						'name'                  => 'Main queue',
						'day_posted'            => '1',
						'own_hours'             => '1',
						'leftover'              => Locations::LEFTOVER_CARRY,
						'accept_forwarded_late' => '1',
					),
				),
				'queue_hours' => array( $this->queue => $week ),
			)
		);
		self::assertNotNull( $url );
		$queue = Queues::find( $this->queue );
		self::assertTrue( $queue['own_hours'] ?? null );
		self::assertSame( Locations::LEFTOVER_CARRY, $queue['leftover'] ?? null );
		self::assertTrue( $queue['accept_forwarded_late'] ?? null );
		$rows = OpeningHours::rows( $this->location, $this->queue );
		self::assertCount( 1, $rows );
		self::assertSame( '09:30:00', $rows[0]['closes'] );
		self::assertSame( array(), OpeningHours::rows( $this->location ), 'The location\'s own hours stay apart.' );

		// A card that posts no day part keeps what is stored.
		self::assertNotNull( $this->post( 'save_queues', array( 'queues' => array( $this->queue => array( 'name' => 'Main queue' ) ) ) ) );
		self::assertTrue( Queues::find( $this->queue )['own_hours'] ?? null );
		self::assertCount( 1, OpeningHours::rows( $this->location, $this->queue ) );

		// Turned off, the rows stay for when it is turned on again.
		self::assertNotNull(
			$this->post(
				'save_queues',
				array(
					'queues'      => array( $this->queue => array( 'name' => 'Main queue', 'day_posted' => '1' ) ),
					'queue_hours' => array( $this->queue => $week ),
				)
			)
		);
		self::assertFalse( Queues::find( $this->queue )['own_hours'] ?? null );
		self::assertSame( '', Queues::find( $this->queue )['leftover'] ?? null );
		self::assertFalse( Queues::find( $this->queue )['accept_forwarded_late'] ?? null );
		self::assertCount( 1, OpeningHours::rows( $this->location, $this->queue ) );

		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'name="queue_hours[' . $this->queue . '][1][closes]" value="09:30"', $html );
	}

	public function test_a_refused_queue_week_keeps_what_was_typed(): void {
		$url = $this->post(
			'save_queues',
			array(
				'queues'      => array(
					$this->queue => array(
						'name'       => 'Main queue',
						'day_posted' => '1',
						'own_hours'  => '1',
					),
				),
				'queue_hours' => array(
					$this->queue => array(
						2 => array(
							'open'       => '1',
							'opens'      => '10:00',
							'last_issue' => '09:00',
							'closes'     => '08:00',
						),
					),
				),
			)
		);
		self::assertNull( $url );
		self::assertSame( array(), OpeningHours::rows( $this->location, $this->queue ) );
		$html = $this->render( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'name="queue_hours[' . $this->queue . '][2][opens]" value="10:00"', $html );
		self::assertStringContainsString( 'waitcast-queue-hours-' . $this->queue . '-2-error', $html );
	}

	public function test_the_now_card_lists_each_queue_when_there_are_several(): void {
		self::assertSame( array(), LocationDayEnd::now( $this->location, time() )['queues'], 'One queue: the location says it all.' );
		$finance = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		self::assertTrue( Queues::update( $finance, array( 'own_hours' => true ) ) );
		$now = LocationDayEnd::now( $this->location, time() );
		self::assertSame( array( 'Main queue', 'Finance' ), array_column( $now['queues'], 'name' ) );
		self::assertTrue( $now['queues'][0]['issuing'], 'A location with no hours is always open.' );
		self::assertFalse( $now['queues'][1]['issuing'], 'Own hours with no day are never open.' );
		self::assertStringContainsString( '<strong>Finance:</strong>', $this->render( LocationsPage::TAB_QUEUES ) );
	}
}
