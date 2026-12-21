<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationStructure;
use WaitCast\Admin\Menu;
use WaitCast\Console\OperatorLocations;
use WaitCast\Console\OperatorQueues;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The queues an operator serves at a location (#363): which desks the
 * console offers them and the server lets them open, forwarding left free
 * within the location, managers never limited, deleted queues dropped, and
 * the location's Desks tab that sets it.
 *
 * @covers \WaitCast\Console\OperatorQueues
 * @covers \WaitCast\Console\OperatorLocations
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Model\Locations
 */
final class OperatorQueuesTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $secretaria;
	private int $library;
	private int $enrolment;
	private int $loans;
	/**
	 * Desks by what they call from: Secretaria, Library, both, and none
	 * given (the whole location).
	 *
	 * @var array<string, int>
	 */
	private array $desks = array();
	private int $ana;
	private int $bia;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location   = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->secretaria = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Secretaria', 'position' => 0 ) );
		$this->library    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Library', 'position' => 1 ) );
		$this->enrolment  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->secretaria, 'name' => 'Enrolment' ) );
		$this->loans      = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->library, 'name' => 'Loans' ) );
		$queues           = array(
			'secretaria' => array( $this->secretaria ),
			'library'    => array( $this->library ),
			'both'       => array( $this->secretaria, $this->library ),
			'none'       => array(),
		);
		$position         = 0;
		foreach ( $queues as $key => $ids ) {
			$this->desks[ $key ] = (int) Desks::insert(
				array(
					'location_id' => $this->location,
					'label'       => 'Desk ' . $key,
					'position'    => $position++,
				)
			);
			self::assertTrue( Desks::setQueues( $this->desks[ $key ], $ids ) );
		}
		$this->ana = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana',
			)
		);
		$this->bia = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Bia',
			)
		);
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
	 * The ids of the desks the console offers an operator.
	 *
	 * @param int $user The operator.
	 * @return list<int>
	 */
	private function offered( int $user ): array {
		return array_column( State::forUser( $user, self::NOW )['desks'], 'id' );
	}

	/**
	 * The desks by key, in the location's order.
	 *
	 * @param string ...$keys Keys of {@see $desks}.
	 * @return list<int>
	 */
	private function desks( string ...$keys ): array {
		return array_map( fn( string $key ): int => $this->desks[ $key ], $keys );
	}

	private function errorCode( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) $result->get_error_code();
	}

	/**
	 * Act as a manager on the location's screen.
	 */
	private function asManager(): int {
		$manager = self::factory()->user->create(
			array(
				'role'         => Roles::MANAGER,
				'display_name' => 'Manager',
			)
		);
		wp_set_current_user( $manager );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		return $manager;
	}

	/**
	 * Post a tab's one form (#575).
	 *
	 * @param string               $action `save_queues` or `save_desks`.
	 * @param array<string, mixed> $fields The fields.
	 */
	private function save( string $action, array $fields ): ?string {
		return LocationsPage::process(
			$fields + array(
				'waitcast_action' => $action,
				'location'        => (string) $this->location,
			)
		);
	}

	/**
	 * Post who serves each queue from the Queues tab.
	 *
	 * @param array<int, list<int>> $served Queue => the operators ticked on it.
	 */
	private function saveServed( array $served ): ?string {
		return $this->save(
			'save_queues',
			array(
				'queue_operators_posted' => '1',
				'queue_operators'        => array_map( static fn( array $users ): array => array_map( 'strval', $users ), $served ),
			)
		);
	}

	/**
	 * Print the location's Desks tab.
	 */
	private function renderDesks(): string {
		return $this->renderTab( LocationsPage::TAB_DESKS );
	}

	/**
	 * Print a tab of the location.
	 *
	 * @param string $tab The tab.
	 */
	private function renderTab( string $tab ): string {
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

	public function test_an_operator_with_no_queue_ticked_works_as_before(): void {
		self::assertSame( array(), OperatorQueues::of( $this->ana, $this->location ) );
		self::assertSame( $this->desks( 'secretaria', 'library', 'both', 'none' ), $this->offered( $this->ana ) );
		foreach ( $this->desks as $desk ) {
			self::assertTrue( OperatorQueues::opens( $this->ana, Desks::find( $desk ) ?? array() ) );
		}
		self::assertIsArray( Shift::choose( $this->ana, $this->desks['none'], self::NOW ), 'A desk of the whole location stays open to everyone.' );
		self::assertSame( '', get_user_meta( $this->ana, OperatorQueues::META, true ), 'Nothing is stored until a manager ticks a queue.' );
	}

	public function test_a_limited_operator_sees_and_opens_only_the_desks_whose_queues_are_all_theirs(): void {
		OperatorQueues::set( $this->ana, $this->location, array( $this->secretaria ) );
		self::assertSame( array( $this->location => array( $this->secretaria ) ), get_user_meta( $this->ana, OperatorQueues::META, true ), 'Kept per location on the account.' );
		self::assertSame( array( $this->secretaria ), OperatorQueues::of( $this->ana, $this->location ) );

		self::assertSame( $this->desks( 'secretaria' ), $this->offered( $this->ana ) );
		foreach ( array( 'library', 'both', 'none' ) as $key ) {
			$refused = Shift::choose( $this->ana, $this->desks[ $key ], self::NOW );
			self::assertSame( 'waitcast_desk_queues', $this->errorCode( $refused ), "Desk {$key}" );
			self::assertSame( 'This desk serves queues that are not yours.', $refused->get_error_message() );
			self::assertSame( 403, $refused->get_error_data()['status'] ?? null );
			self::assertFalse( Desks::find( $this->desks[ $key ] )['is_open'] ?? true, 'A refused desk stays closed.' );
		}
		self::assertIsArray( Shift::choose( $this->ana, $this->desks['secretaria'], self::NOW ) );

		// Every queue of the location ticked: every desk is theirs, the whole location's too.
		OperatorQueues::set( $this->bia, $this->location, array( $this->library, $this->secretaria ) );
		self::assertSame( $this->desks( 'secretaria', 'library', 'both', 'none' ), $this->offered( $this->bia ) );
		self::assertSame( $this->desks( 'secretaria', 'library', 'both', 'none' ), $this->offered( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) ), 'Another operator is not limited by Ana\'s queues.' );
	}

	public function test_the_console_route_refuses_another_desk_with_403(): void {
		do_action( 'rest_api_init', rest_get_server() );
		OperatorQueues::set( $this->ana, $this->location, array( $this->library ) );
		wp_set_current_user( $this->ana );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/desk' );
		$request->set_param( 'desk', $this->desks['none'] );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 403, $response->get_status() );
		self::assertSame( 'waitcast_desk_queues', $response->get_data()['code'] ?? '' );

		$request->set_param( 'desk', $this->desks['library'] );
		self::assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_a_limited_operator_forwards_to_any_queue_of_the_location_and_never_to_another(): void {
		$branch       = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$branch_queue = (int) Queues::insert( array( 'location_id' => $branch, 'name' => 'Main' ) );
		$elsewhere    = (int) Services::insert( array( 'location_id' => $branch, 'queue_id' => $branch_queue, 'name' => 'Elsewhere' ) );
		OperatorQueues::set( $this->ana, $this->location, array( $this->secretaria ) );
		self::assertIsArray( Shift::choose( $this->ana, $this->desks['secretaria'], self::NOW ) );
		self::assertIsArray( TicketService::issue( $this->enrolment, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER, array(), self::NOW ) );
		$called = TicketService::callNext( $this->desks['secretaria'], $this->ana, self::NOW + 60 );
		self::assertIsArray( $called );

		self::assertSame( 'waitcast_unavailable', $this->errorCode( TicketService::forward( (int) $called['id'], $this->desks['secretaria'], $elsewhere ) ), 'Another location stays refused.' );
		$moved = TicketService::forward( (int) $called['id'], $this->desks['secretaria'], $this->loans );
		self::assertIsArray( $moved, 'A queue that is not Ana\'s, at her location, takes the ticket.' );
		self::assertSame( $this->library, $moved['queue_id'] );
		self::assertSame( $this->loans, $moved['service_id'] );
	}

	public function test_managers_and_administrators_are_not_limited(): void {
		$manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		foreach ( array( $manager, $admin ) as $user ) {
			update_user_meta( $user, OperatorQueues::META, array( $this->location => array( $this->secretaria ) ) );
			self::assertTrue( OperatorQueues::unlimited( $user ) );
			self::assertSame( array(), OperatorQueues::of( $user, $this->location ) );
			self::assertSame( array( $this->secretaria ), OperatorQueues::stored( $user, $this->location ) );
			self::assertSame( $this->desks( 'secretaria', 'library', 'both', 'none' ), $this->offered( $user ) );
		}
		self::assertIsArray( Shift::choose( $manager, $this->desks['none'], self::NOW ) );
		self::assertFalse( OperatorQueues::unlimited( $this->ana ) );
	}

	public function test_a_deleted_queue_drops_out_and_an_operator_left_with_none_serves_every_queue(): void {
		$archive = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Archive' ) );
		OperatorQueues::set( $this->ana, $this->location, array( $this->secretaria, $archive ) );
		OperatorQueues::set( $this->bia, $this->location, array( $archive ) );
		self::assertSame( array( $this->secretaria, $archive ), OperatorQueues::of( $this->ana, $this->location ) );
		self::assertSame( array(), $this->offered( $this->bia ), 'No desk calls from Archive alone.' );

		self::assertTrue( Queues::delete( $archive ) );
		self::assertSame( array( $this->secretaria ), OperatorQueues::of( $this->ana, $this->location ) );
		self::assertSame( array(), OperatorQueues::of( $this->bia, $this->location ), 'Left with none: every queue.' );
		self::assertSame( $this->desks( 'secretaria', 'library', 'both', 'none' ), $this->offered( $this->bia ) );

		// A queue of another location never counts, read or written.
		$branch = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$other  = (int) Queues::insert( array( 'location_id' => $branch, 'name' => 'Other' ) );
		update_user_meta( $this->bia, OperatorQueues::META, array( $this->location => array( $other ) ) );
		self::assertSame( array(), OperatorQueues::of( $this->bia, $this->location ) );
		OperatorQueues::set( $this->bia, $this->location, array( $other, 999999 ) );
		self::assertSame( '', get_user_meta( $this->bia, OperatorQueues::META, true ), 'Nothing of another location is stored.' );
	}

	public function test_a_deleted_location_takes_its_entry_from_every_account(): void {
		$branch       = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$branch_queue = (int) Queues::insert( array( 'location_id' => $branch, 'name' => 'Main' ) );
		OperatorQueues::set( $this->ana, $this->location, array( $this->secretaria ) );
		OperatorQueues::set( $this->ana, $branch, array( $branch_queue ) );
		OperatorQueues::set( $this->bia, $branch, array( $branch_queue ) );

		Locations::delete( $branch );
		self::assertSame( array( $this->location => array( $this->secretaria ) ), get_user_meta( $this->ana, OperatorQueues::META, true ) );
		self::assertSame( '', get_user_meta( $this->bia, OperatorQueues::META, true ), 'An account left with nothing keeps no meta.' );
	}

	public function test_each_operator_row_names_where_they_may_serve(): void {
		$branch = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$cid    = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Cid',
			)
		);
		update_user_meta( $this->ana, OperatorLocations::META, array( $this->location, $branch ) );
		update_user_meta( $this->bia, OperatorLocations::META, array( $branch ) );

		$rows = array_column( OperatorLocations::forLocation( $this->location ), null, 'id' );
		self::assertSame( OperatorLocations::WORKS_HERE, $rows[ $this->ana ]['works'] );
		self::assertSame( OperatorLocations::WORKS_ELSEWHERE, $rows[ $this->bia ]['works'] );
		self::assertSame( OperatorLocations::WORKS_ANYWHERE, $rows[ $cid ]['works'] );

		$this->asManager();
		$html = $this->renderDesks();
		self::assertMatchesRegularExpression( '/data-wc-transfer-item="' . $this->ana . '".*?Also at other locations.*?name="operators\[\]" value="' . $this->ana . '">/s', $html, 'Ana works here and at the branch: on the right, posted.' );
		self::assertMatchesRegularExpression( '/data-wc-transfer-item="' . $this->bia . '".*?data-wc-transfer-only="available">At another location.*?value="' . $this->bia . '" disabled>/s', $html );
		self::assertMatchesRegularExpression( '/data-wc-transfer-item="' . $cid . '".*?data-wc-transfer-only="available">No location set.*?value="' . $cid . '" disabled>/s', $html );
		self::assertMatchesRegularExpression( '/data-wc-transfer-side="available".*?value="' . $this->bia . '".*?data-wc-transfer-side="selected".*?value="' . $this->ana . '"/s', $html, 'Each operator starts in its column.' );
		self::assertStringNotContainsString( 'queues_served', $html, 'Who serves which queue is set on the Queues tab (#575).' );
		self::assertStringNotContainsString( 'data-wc-queue-notice', $html, 'Nobody is limited to queues: no notice.' );
	}

	public function test_each_queue_card_chooses_who_serves_it_and_fixes_the_managers(): void {
		$manager = $this->asManager();
		$admin   = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Zed Admin',
			)
		);
		OperatorQueues::set( $this->ana, $this->location, array( $this->library ) );
		$html = $this->renderTab( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'name="queue_operators[' . $this->library . '][]" value="' . $this->ana . '">', $html, 'Ana serves the library: on the right, posted.' );
		self::assertStringContainsString( 'name="queue_operators[' . $this->secretaria . '][]" value="' . $this->ana . '" disabled>', $html, 'Ana does not serve the office: on the left, not posted.' );
		self::assertStringContainsString( 'name="queue_operators[' . $this->secretaria . '][]" value="' . $this->bia . '">', $html, 'Nothing stored is every queue.' );
		self::assertStringContainsString( 'data-wc-transfer-only="selected">All queues', $html, 'Bia serves every queue and says so.' );
		self::assertMatchesRegularExpression( '/class="wc-transfer-item is-fixed"[^>]*data-wc-transfer-item="' . $manager . '".*?Manager<\/span><\/li>/s', $html, 'A manager serves every queue: fixed, with its badge.' );
		// Only the operators' field: a queue, service or desk id equal to the manager's id elsewhere on the tab is not the manager (#634).
		self::assertDoesNotMatchRegularExpression( '/name="queue_operators\[\d+\]\[\]" value="' . $manager . '"/', $html, 'A fixed manager posts nothing.' );
		self::assertMatchesRegularExpression( '/class="wc-transfer-item is-fixed"[^>]*data-wc-transfer-item="' . $admin . '".*?Zed Admin.*?Administrator<\/span><\/li>/s', $html, 'A WordPress administrator holds the capabilities through a filter, and is shown fixed too.' );
		self::assertSame( array( $this->ana => 'Ana', $this->bia => 'Bia' ), LocationStructure::limitable( $this->location ) );

		update_user_meta( $this->bia, OperatorLocations::META, array( (int) Locations::insert( array( 'name' => 'Branch' ) ) ) );
		self::assertSame( array( $this->ana => 'Ana' ), LocationStructure::limitable( $this->location ), 'An operator who works elsewhere is not listed here.' );
	}

	public function test_the_queues_tab_saves_who_serves_each_queue(): void {
		$this->asManager();
		$saved = $this->saveServed(
			array(
				$this->library    => array( $this->ana, $this->bia ),
				$this->secretaria => array( $this->bia ),
			)
		);
		self::assertStringContainsString( 'done=queues', (string) $saved );
		self::assertSame( array( $this->library ), OperatorQueues::of( $this->ana, $this->location ) );
		self::assertSame( '', get_user_meta( $this->bia, OperatorQueues::META, true ), 'Ticked on every queue: nothing stored, so a queue added later is hers too.' );

		// A queue added in the same save does not limit anyone ticked on every other queue.
		$this->resetState();
		$this->save(
			'save_queues',
			array(
				'queue_operators_posted' => '1',
				'queue_operators'        => array(
					$this->library    => array( (string) $this->ana, (string) $this->bia ),
					$this->secretaria => array( (string) $this->ana, (string) $this->bia ),
				),
				'new_queues'             => array( 1 => array( 'name' => 'Annex' ) ),
			)
		);
		self::assertSame( '', get_user_meta( $this->ana, OperatorQueues::META, true ) );
		self::assertCount( 1, Queues::where( array( 'name' => 'Annex' ) ) );

		// A queue being deleted counts for nobody.
		$annex = (int) Queues::where( array( 'name' => 'Annex' ) )[0]['id'];
		$this->resetState();
		$this->save(
			'save_queues',
			array(
				'queue_operators_posted' => '1',
				'queue_operators'        => array(
					$this->library    => array( (string) $this->ana ),
					$this->secretaria => array( (string) $this->ana, (string) $this->bia ),
				),
				'delete_queues'          => array( (string) $annex ),
			)
		);
		self::assertNull( Queues::find( $annex ) );
		self::assertSame( '', get_user_meta( $this->ana, OperatorQueues::META, true ), 'Ticked on every queue that stays.' );
		self::assertSame( array( $this->secretaria ), OperatorQueues::of( $this->bia, $this->location ) );
	}

	public function test_an_operator_serving_no_queue_is_refused(): void {
		$this->asManager();
		OperatorQueues::set( $this->ana, $this->location, array( $this->library ) );
		self::assertNull( $this->saveServed( array( $this->library => array( $this->bia ) ) ) );
		self::assertSame( array( $this->library ), OperatorQueues::of( $this->ana, $this->location ), 'Her queues are kept.' );
		self::assertSame( array( $this->library ), OperatorQueues::of( $this->bia, $this->location ), 'The others are saved.' );
		$html = $this->renderTab( LocationsPage::TAB_QUEUES );
		self::assertStringContainsString( 'Ana serves no queue.', $html );
		self::assertStringContainsString( 'name="queue_operators[' . $this->library . '][]" value="' . $this->ana . '" disabled>', $html, 'The form comes back as it was posted.' );
	}

	public function test_saving_the_desks_tab_keeps_the_queues_and_prunes_who_stops_working_here(): void {
		$branch  = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$manager = $this->asManager();
		OperatorQueues::set( $this->ana, $this->location, array( $this->library ) );
		OperatorQueues::set( $this->bia, $this->location, array( $this->secretaria ) );
		self::assertStringContainsString( 'done=desks', (string) $this->save( 'save_desks', array( 'operators_posted' => '1', 'operators' => array( (string) $this->ana ) ) ) );
		self::assertSame( array( $this->library ), OperatorQueues::of( $this->ana, $this->location ) );
		self::assertSame( array( $this->secretaria ), OperatorQueues::of( $this->bia, $this->location ), 'Bia has no location, so she may serve here, and her queues are kept.' );
		self::assertSame( '', get_user_meta( $manager, OperatorQueues::META, true ), 'A manager is left alone.' );

		// Ana now works at the branch only: unticked here, her queues here go.
		update_user_meta( $this->ana, OperatorLocations::META, array( $this->location, $branch ) );
		$this->save( 'save_desks', array( 'operators_posted' => '1' ) );
		self::assertSame( array( $branch ), OperatorLocations::of( $this->ana ) );
		self::assertSame( '', get_user_meta( $this->ana, OperatorQueues::META, true ) );
		self::assertSame( array( $this->secretaria ), OperatorQueues::of( $this->bia, $this->location ) );
	}

	public function test_the_desks_tab_warns_about_queues_a_limit_leaves_uncovered(): void {
		self::assertSame( array(), LocationStructure::queueNotices( $this->location ), 'Nobody limited: nothing to say.' );

		// Ana serves Secretaria, but the only desk calling from it also calls from Library.
		Desks::delete( $this->desks['secretaria'] );
		OperatorQueues::set( $this->ana, $this->location, array( $this->secretaria ) );
		$notices = LocationStructure::queueNotices( $this->location );
		self::assertContains( 'Ana serves Secretaria, but no desk they may open calls from it: every desk that calls from it also calls from a queue that is not theirs, or there is none.', $notices );

		// Bia is the only other operator: she alone reaches each queue.
		self::assertContains( 'Only Bia can serve Library. Without them, nobody calls from it.', $notices );
		self::assertContains( 'Only Bia can serve Secretaria. Without them, nobody calls from it.', $notices );

		// Bia limited to Library: nobody can serve Secretaria.
		OperatorQueues::set( $this->bia, $this->location, array( $this->library ) );
		self::assertContains( 'Nobody can serve Secretaria: no operator who may serve here can open a desk that calls from it.', LocationStructure::queueNotices( $this->location ) );

		// A manager may call too, so on the screen the manager is the one left.
		$this->asManager();
		$html = $this->renderDesks();
		self::assertStringContainsString( 'data-wc-queue-notice', $html );
		self::assertStringContainsString( 'Only Manager can serve Secretaria. Without them, nobody calls from it.', $html );
	}
}
