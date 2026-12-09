<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Consoles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The consoles in use today on WaitCast → Devices (#336): the desks held or
 * left for a pause, what each is doing, when its console was last heard
 * from, and releasing a desk an operator left held.
 *
 * @covers \WaitCast\Admin\Consoles
 * @covers \WaitCast\Admin\DevicesPage
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Rest\ConsoleController
 */
final class DevicesConsolesTest extends WP_UnitTestCase {

	private int $location;
	private int $service;
	private int $desk;
	private int $operator;
	private int $manager;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->operator = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana Operator',
			)
		);
		$this->manager  = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		wp_set_current_user( $this->manager );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * The page keeps a refused form for the render of the same request.
	 */
	private function resetState(): void {
		foreach ( array( 'errors' => array(), 'old' => array(), 'code' => null ) as $name => $value ) {
			$property = new \ReflectionProperty( DevicesPage::class, $name );
			$property->setValue( null, $value );
		}
	}

	private function render(): string {
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => Menu::DEVICES,
		);
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * The operator takes the desk now.
	 */
	private function take(): void {
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
	}

	/**
	 * A ticket the desk is serving.
	 */
	private function serve(): string {
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER ) );
		$called = TicketService::callNext( $this->desk, $this->operator, time() );
		self::assertIsArray( $called );
		return (string) $called['code'];
	}

	/**
	 * The list's only row.
	 *
	 * @return array<string, mixed>
	 */
	private function only(): array {
		$rows = Consoles::rows( 0, DevicesPage::locationNames(), time() );
		self::assertCount( 1, $rows );
		return $rows[0];
	}

	public function test_a_desk_nobody_uses_today_is_not_listed(): void {
		self::assertSame( array(), Consoles::rows( 0, DevicesPage::locationNames(), time() ) );
		self::assertStringContainsString( 'No operator holds a desk today.', $this->render() );
	}

	public function test_a_held_desk_shows_its_operator_state_and_contact(): void {
		$this->take();
		$row = $this->only();
		self::assertSame( Consoles::FREE, $row['state'] );
		self::assertSame( 'Ana Operator', $row['operator'] );
		self::assertSame( 'Desk 1', $row['desk'] );
		self::assertSame( 'Reception', $row['location'] );
		self::assertTrue( $row['online'], 'Taking the desk is the console being heard from.' );

		$code = $this->serve();
		$row  = $this->only();
		self::assertSame( Consoles::SERVING, $row['state'] );
		self::assertSame( $code, $row['serving'] );

		$html = $this->render();
		self::assertStringContainsString( 'Ana Operator', $html );
		self::assertStringContainsString( 'Serving ' . $code, $html );
		self::assertStringNotContainsString( 'Maria', $html, 'A ticket shows by its code, never a name.' );
	}

	public function test_a_console_not_heard_from_reads_offline(): void {
		$this->take();
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'waitcast_desks', array( 'seen_at' => time() - Desks::ONLINE_WITHIN - 1 ), array( 'id' => $this->desk ) );
		wp_cache_set_last_changed( 'waitcast:waitcast_desks' );
		$row = $this->only();
		self::assertFalse( $row['online'] );
		self::assertNotNull( $row['seen_at'] );
	}

	public function test_a_paused_desk_lists_its_reason_and_offers_no_release(): void {
		$this->take();
		self::assertIsArray( Shift::pause( $this->operator, time(), 'lunch' ) );
		$row = $this->only();
		self::assertSame( Consoles::PAUSED, $row['state'] );
		self::assertNotSame( '', $row['reason'] );
		self::assertNotNull( Pauses::open( $this->operator, Shift::dayStart( time() ) ) );
		self::assertStringNotContainsString( 'name="waitcast_action" value="release"', $this->render() );
	}

	public function test_the_stamp_is_written_at_most_once_per_interval_and_only_for_the_holder(): void {
		$this->take();
		$now = time();
		self::assertFalse( Desks::seen( $this->desk, $this->operator, $now ), 'Taking the desk just stamped it.' );
		self::assertFalse( Desks::seen( $this->desk, $this->manager, $now + Desks::SEEN_EVERY ), 'Only the holder stamps it.' );
		self::assertTrue( Desks::seen( $this->desk, $this->operator, $now + Desks::SEEN_EVERY ) );
		self::assertSame( $now + Desks::SEEN_EVERY, Desks::find( $this->desk )['seen_at'] );
	}

	public function test_the_consoles_own_requests_stamp_the_desk(): void {
		$this->take();
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'waitcast_desks', array( 'seen_at' => time() - 3600 ), array( 'id' => $this->desk ) );
		wp_cache_set_last_changed( 'waitcast:waitcast_desks' );
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( $this->operator );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/console' ) );
		self::assertSame( 200, $response->get_status() );
		self::assertGreaterThanOrEqual( time() - 5, (int) Desks::find( $this->desk )['seen_at'] );
	}

	public function test_releasing_frees_the_desk_and_sends_the_operator_to_choose_again(): void {
		$this->take();
		$redirect = DevicesPage::process(
			array(
				'waitcast_action' => 'release',
				'desk'            => (string) $this->desk,
				'filter'          => (string) $this->location,
			)
		);
		self::assertIsString( $redirect );
		self::assertStringContainsString( 'done=desk_released', $redirect );
		self::assertStringContainsString( 'location=' . $this->location, $redirect );
		$desk = Desks::find( $this->desk );
		self::assertFalse( (bool) $desk['is_open'] );
		self::assertNull( $desk['opened_by'] );
		self::assertNull( Shift::desk( $this->operator, time() ) );
		self::assertSame( array(), Consoles::rows( 0, DevicesPage::locationNames(), time() ) );
	}

	public function test_a_desk_serving_a_ticket_or_held_by_nobody_is_not_released(): void {
		$this->take();
		$this->serve();
		$post = array(
			'waitcast_action' => 'release',
			'desk'            => (string) $this->desk,
		);
		self::assertNull( DevicesPage::process( $post ) );
		self::assertStringContainsString( 'A ticket is being served at this desk.', $this->render() );
		self::assertTrue( (bool) Desks::find( $this->desk )['is_open'] );

		$this->resetState();
		$free = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		self::assertNull( DevicesPage::process( array( 'desk' => (string) $free ) + $post ) );
		self::assertStringContainsString( 'Nobody holds this desk now.', $this->render() );
	}

	public function test_releasing_needs_the_capability(): void {
		$this->take();
		wp_set_current_user( $this->operator );
		$this->expectException( \WPDieException::class );
		DevicesPage::process(
			array(
				'waitcast_action' => 'release',
				'desk'            => (string) $this->desk,
			)
		);
	}
}
