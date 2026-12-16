<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Signal;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Every option a panel or an issuer reads is one whose change moves the
 * location's signal (#532). A device asks the site only when the signal
 * moves (#450, #520), so an option it reads that the signal does not watch
 * reaches it only by chance. The list in {@see Signal} is kept by hand, and
 * twice an option was missing from it (the holidays in #526, the general
 * call order here); this records what the device routes actually read.
 *
 * Only the plugin's options and Free Form Certificate's are held to the
 * list: WordPress's own (the time zone, the site address) change the site,
 * not the queue, and are read by every request.
 *
 * It sees what this setup reaches, never every path: a new read behind a
 * condition the setup does not meet passes. The setup turns on what it can
 * (weather, each content kind the routes describe, a waiting ticket and a
 * call) for that reason.
 *
 * @covers \WaitCast\Panel\Signal
 */
final class SignalOptionsTest extends WP_UnitTestCase {

	/**
	 * Options a device route reads that the signal does not watch, each with
	 * the reason its change needs no signal.
	 */
	private const NOT_WATCHED = array(
		'waitcast_page_previews' => 'A page item\'s summary. It is written when the item is saved, a request that marks the content through the item\'s table, and by the daily job, whose answer reaches the panels within Signal::CONTENT_HEARTBEAT.',
	);

	/**
	 * The routes a panel and an issuer poll.
	 */
	private const ROUTES = array(
		Devices::KIND_PANEL  => array( '/panel', '/panel/content' ),
		Devices::KIND_ISSUER => array( '/issuer' ),
	);

	private int $location;

	/**
	 * Option names read, by route.
	 *
	 * @var array<string, array<string, true>>
	 */
	private array $read = array();

	private string $route = '';

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert(
			array(
				'name'      => 'Reception',
				'latitude'  => '-23.55',
				'longitude' => '-46.63',
			)
		);
		$queue   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$desk    = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$user    = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $user, $desk, time() ) );
		foreach ( array( 'Ana Souza', 'Bruno Lima' ) as $name ) {
			self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, $name, 'issuer', array(), time() ) );
		}
		self::assertIsArray( TicketService::callNext( $desk, $user, time() ) );
		$items = array(
			array(
				'kind'          => ContentItems::KIND_TEXT,
				'caption_title' => 'Open today',
			),
			array( 'kind' => ContentItems::KIND_FIGURES ),
			array(
				'kind'       => ContentItems::KIND_TICKER,
				'post_count' => 3,
			),
			array(
				'kind'             => ContentItems::KIND_AGENDA,
				'caption_title'    => 'This week',
				'agenda_schedules' => '3',
				'agenda_days'      => 3,
				'agenda_count'     => 5,
			),
		);
		foreach ( $items as $item ) {
			$id = ContentItems::insert( array_merge( array( 'location_id' => $this->location ), $item ) );
			self::assertIsInt( $id, $item['kind'] . ' is stored.' );
		}
		self::assertIsInt( ContentItems::insert( array( 'location_id' => $this->location, 'kind' => ContentItems::KIND_PAGE, 'url' => 'https://example.org/notice' ) ) );
		add_filter( 'pre_option', array( $this, 'record' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_option', array( $this, 'record' ), 10 );
		parent::tear_down();
	}

	/**
	 * Note an option read during a route.
	 *
	 * @param mixed  $pre    What short-circuits the read; passed on unchanged.
	 * @param string $option The option's name.
	 * @return mixed
	 */
	public function record( mixed $pre, string $option ): mixed {
		if ( '' !== $this->route ) {
			$this->read[ $this->route ][ $option ] = true;
		}
		return $pre;
	}

	/**
	 * Dispatch every route as its device and record what each reads.
	 *
	 * @return array<string, list<string>> Option names by route.
	 */
	private function measure(): array {
		$this->read = array();
		foreach ( self::ROUTES as $kind => $routes ) {
			$pairing = Pairing::create( $kind, $this->location, 'Entrance', 1, time() );
			self::assertIsArray( $pairing );
			$claim = Pairing::claim( $pairing['code'], '', time() );
			self::assertIsArray( $claim );
			foreach ( $routes as $route ) {
				$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . $route );
				$request->set_header( DeviceAuth::HEADER, $claim['token'] );
				$this->route = $route;
				$status      = rest_get_server()->dispatch( $request )->get_status();
				$this->route = '';
				self::assertSame( 200, $status, $route . ' answers its device.' );
			}
		}
		return array_map( static fn( array $options ): array => array_keys( $options ), $this->read );
	}

	public function test_every_option_a_device_route_reads_moves_the_signal(): void {
		$read    = $this->measure();
		$missing = array();
		foreach ( $read as $route => $options ) {
			foreach ( $options as $option ) {
				if ( 1 === preg_match( '/^(waitcast|ffc)_/', $option ) && ! in_array( $option, Signal::watched(), true ) && ! isset( self::NOT_WATCHED[ $option ] ) ) {
					$missing[] = $route . ' reads ' . $option;
				}
			}
		}
		self::assertSame( array(), $missing, 'An option a device reads must be in Signal::watched(), or in NOT_WATCHED with the reason its change needs no signal.' );
	}

	public function test_the_recording_reads_what_the_routes_read(): void {
		$read = $this->measure();
		// Self-check: each route reads the settings, and the board reads the
		// call order, so a recorder that stopped seeing reads fails here
		// rather than passing with nothing to check.
		foreach ( array_merge( ...array_values( self::ROUTES ) ) as $route ) {
			self::assertContains( 'waitcast_settings', $read[ $route ] ?? array(), $route . ' is recorded.' );
		}
		self::assertContains( CallOrder::OPTION, $read['/panel'] ?? array() );
	}

	public function test_every_reason_names_an_option_a_route_still_reads(): void {
		$read = array_merge( ...array_values( $this->measure() ) );
		foreach ( array_keys( self::NOT_WATCHED ) as $option ) {
			self::assertContains( $option, $read, $option . ' is listed as read without a signal, but no route reads it any more.' );
		}
	}
}
