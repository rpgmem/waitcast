<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The ↑ / ↓ of a location's queues, services and desks (#340): one route,
 * the generic repository order, and the tabs that no longer post an order.
 *
 * @covers \WaitCast\Rest\StructureOrderController
 * @covers \WaitCast\Database\TableRepository
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\LocationsPage
 */
final class StructureOrderTest extends WP_UnitTestCase {

	private int $location;
	private int $other;

	/**
	 * Queue ids, in the order they were added.
	 *
	 * @var list<int>
	 */
	private array $queues = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->queues   = array();
		foreach ( array( 'Front', 'Back', 'Side' ) as $position => $name ) {
			$this->queues[] = (int) Queues::insert(
				array(
					'location_id' => $this->location,
					'name'        => $name,
					'position'    => $position,
				)
			);
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Post an order as the current user.
	 *
	 * @param array<string, mixed> $body The body.
	 * @param int                  $location The location; this test's by default.
	 */
	private function order( array $body, int $location = 0 ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/locations/' . ( $location ? $location : $this->location ) . '/order' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * A service of a queue at a position.
	 *
	 * @param int    $queue    The queue.
	 * @param string $name     The name.
	 * @param int    $position The position.
	 */
	private function service( int $queue, string $name, int $position ): int {
		return (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => $name,
				'position'    => $position,
			)
		);
	}

	/**
	 * Ids of rows by position.
	 *
	 * @param list<array<string, mixed>> $rows The rows.
	 * @return list<int>
	 */
	private static function ids( array $rows ): array {
		return array_map( static fn( array $row ): int => (int) $row['id'], $rows );
	}

	public function test_a_queue_moves_and_the_rest_keep_their_order(): void {
		[ $front, $back, $side ] = $this->queues;
		$answer                  = $this->order(
			array(
				'kind' => 'queues',
				'ids'  => array( $back, $front ),
			)
		);
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( array( $back, $front, $side ), $answer->get_data() );
		self::assertSame( array( $back, $front, $side ), self::ids( Queues::where( array( 'location_id' => $this->location ), 'position' ) ) );
		self::assertSame( 'no-store', $answer->get_headers()['Cache-Control'] ?? '' );
	}

	public function test_services_move_within_their_queue_and_keep_the_places_it_holds(): void {
		[ $front, $back ] = $this->queues;
		$a                = $this->service( $front, 'A', 0 );
		$x                = $this->service( $back, 'X', 1 );
		$b                = $this->service( $front, 'B', 2 );
		$y                = $this->service( $back, 'Y', 3 );

		$answer = $this->order(
			array(
				'kind'  => 'services',
				'queue' => $front,
				'ids'   => array( $b, $a ),
			)
		);
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( array( $b, $x, $a, $y ), $answer->get_data(), 'The front queue swaps within the places it held; the issuer\'s list keeps X and Y where they were.' );

		self::assertSame( 400, $this->order( array( 'kind' => 'services', 'queue' => $front, 'ids' => array( $x ) ) )->get_status(), 'A service of another queue is refused.' );
		self::assertSame( 400, $this->order( array( 'kind' => 'services', 'queue' => 999999, 'ids' => array() ) )->get_status(), 'A queue with no service here is refused.' );
		self::assertSame( array( $b, $x, $a, $y ), self::ids( Services::where( array( 'location_id' => $this->location ), 'position' ) ) );
	}

	public function test_desks_move_and_another_location_s_row_is_refused(): void {
		$one   = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$two   = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'position' => 1 ) );
		$there = (int) Desks::insert( array( 'location_id' => $this->other, 'label' => 'Desk 9' ) );

		self::assertSame( array( $two, $one ), $this->order( array( 'kind' => 'desks', 'ids' => array( $two ) ) )->get_data() );
		self::assertSame( 400, $this->order( array( 'kind' => 'desks', 'ids' => array( $there, $one ) ) )->get_status() );
		self::assertSame( 0, Desks::find( $there )['position'] ?? null, 'Nothing of the other location moved.' );
		self::assertSame( array( $two, $one ), self::ids( Desks::where( array( 'location_id' => $this->location ), 'position' ) ), 'A refused order changes nothing.' );
	}

	public function test_an_unknown_location_or_kind_is_refused(): void {
		self::assertSame( 404, $this->order( array( 'kind' => 'queues', 'ids' => array() ), 999999 )->get_status() );
		self::assertSame( 400, $this->order( array( 'kind' => 'locations', 'ids' => array() ) )->get_status() );
		self::assertSame( 400, $this->order( array( 'kind' => 'queues' ) )->get_status() );
	}

	public function test_only_a_manager_of_locations_orders(): void {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) ) as $user ) {
			wp_set_current_user( $user );
			self::assertContains( $this->order( array( 'kind' => 'queues', 'ids' => array( $this->queues[2] ) ) )->get_status(), array( 401, 403 ) );
		}
		self::assertSame( $this->queues, self::ids( Queues::where( array( 'location_id' => $this->location ), 'position' ) ) );
	}

	public function test_arrange_needs_a_scope_and_writes_only_what_moved(): void {
		self::assertInstanceOf( \WP_Error::class, Queues::arrange( array(), $this->queues ) );
		self::assertInstanceOf( \WP_Error::class, Locations::arrange( array( 'id' => $this->location ), array() ), 'A table with no position has no order.' );

		$writes = 0;
		$count  = static function ( string $query ) use ( &$writes ): string {
			if ( str_starts_with( $query, 'UPDATE' ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		self::assertTrue( Queues::arrange( array( 'location_id' => $this->location ), array( $this->queues[0], $this->queues[2] ) ) );
		remove_filter( 'query', $count );
		self::assertSame( 2, $writes, 'Front stays first; only Back and Side change places.' );
	}

	public function test_the_tabs_print_the_arrows_and_a_save_keeps_the_order(): void {
		$this->service( $this->queues[0], 'Enrolment', 0 );
		Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		foreach ( array( LocationsPage::TAB_QUEUES => 'queues', LocationsPage::TAB_DESKS => 'desks' ) as $tab => $kind ) {
			$_GET = array(
				'page'     => Menu::SLUG,
				'section'  => Menu::LOCATIONS,
				'location' => (string) $this->location,
				'tab'      => $tab,
			);
			ob_start();
			LocationsPage::render();
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-wc-order="' . $kind . '"', $html );
			self::assertStringContainsString( 'data-wc-move="-1"', $html );
			self::assertStringContainsString( 'data-wc-order-status', $html );
			self::assertStringNotContainsString( '[position]', $html, 'No order field is left to undo a move.' );
		}

		Queues::update( $this->queues[0], array( 'position' => 2 ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		LocationsPage::process(
			array(
				'waitcast_action' => 'save_queues',
				'location'        => (string) $this->location,
				'queues'          => array(
					$this->queues[0] => array(
						'name'           => 'Front',
						'priority_order' => Queues::ORDER_ALWAYS,
						'priority_ratio' => '2',
						'position'       => '0',
					),
				),
			)
		);
		unset( $_REQUEST['_wpnonce'] );
		self::assertSame( 2, Queues::find( $this->queues[0] )['position'] ?? null, 'A posted position, from a page printed before the arrows, is ignored.' );
	}
}
