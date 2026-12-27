<?php
/**
 * The overview screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationHours;
use WaitCast\Admin\OverviewPage;
use WaitCast\Console\Shift;
use WaitCast\Content\PrivateMedia;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the overview screen (#925) answers at its edges: a refusal is a 403,
 * every location and every queue has its row, and each counts only its own
 * tickets and desks; a desk opened at the day's start counts; a closed
 * location says when it opens; the oldest ticket never waits less than
 * nothing; and a desk on a pause names the pause.
 *
 * @covers \WaitCast\Admin\OverviewPage
 */
final class OverviewPageRulesTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->siteClockAtNoon();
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
				'label'       => 'Desk 1',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * A second location, named to sort first, with a queue, a ticket waiting
	 * and a desk open.
	 *
	 * @param int $now Unix UTC timestamp.
	 */
	private function annex( int $now ): int {
		$annex   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue   = (int) Queues::insert(
			array(
				'location_id' => $annex,
				'name'        => 'Side',
			)
		);
		$service = (int) Services::insert(
			array(
				'location_id' => $annex,
				'queue_id'    => $queue,
				'name'        => 'Records',
			)
		);
		$desk    = (int) Desks::insert(
			array(
				'location_id' => $annex,
				'label'       => 'Desk 9',
			)
		);
		self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, '', TicketService::SOURCE_CONSOLE ) );
		self::assertTrue( Desks::take( $desk, self::factory()->user->create(), $now, Shift::dayStart( $now, $annex ) ) );
		return $annex;
	}

	public function test_a_refusal_is_a_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$code    = null;
		$handler = static function () use ( &$code ): callable {
			return static function ( $message, $title, $args ) use ( &$code ): void {
				$code = is_array( $args ) ? ( $args['response'] ?? null ) : null;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			OverviewPage::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_the_screen_and_its_cards_are_found_by_the_plugins_path(): void {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			OverviewPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertStringContainsString( 'Reception', $html );
	}

	public function test_each_location_and_queue_has_its_row_and_counts_only_its_own(): void {
		$now = time();
		$this->annex( $now );
		Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Second',
			)
		);
		$rows = OverviewPage::locations( $now );
		self::assertSame( array( 'Annex', 'Reception' ), array_column( $rows, 'name' ) );
		self::assertSame( array( 0, 0 ), array( $rows[1]['waiting'], $rows[1]['desks'] ) );
		self::assertSame( array( 'Main', 'Second' ), array_column( OverviewPage::queuesNow( $this->location, (string) wp_date( 'Y-m-d', $now ), $now ), 'name' ) );
	}

	public function test_a_desk_opened_at_the_days_start_counts(): void {
		$now   = time();
		$since = Shift::dayStart( $now, $this->location );
		self::assertTrue( Desks::take( $this->desk, get_current_user_id(), $since, $since ) );
		self::assertSame( 1, OverviewPage::locations( $now )[0]['desks'] );
	}

	public function test_a_closed_location_says_when_it_opens(): void {
		$week = array();
		for ( $day = 0; $day < 7; $day++ ) {
			$week[ $day ] = array(
				'open'       => '1',
				'opens'      => '20:00',
				'last_issue' => '21:00',
				'closes'     => '22:00',
			);
		}
		self::assertSame( array(), LocationHours::saveWeek( $this->location, 0, $week ) );
		$row = OverviewPage::locations( time() )[0];
		self::assertFalse( $row['issuing'] );
		self::assertIsInt( $row['next'] );
	}

	public function test_the_oldest_ticket_never_waits_less_than_nothing(): void {
		$now = time();
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, '', TicketService::SOURCE_CONSOLE, array(), $now + 60 ) );
		self::assertSame( 0, OverviewPage::queuesNow( $this->location, (string) wp_date( 'Y-m-d', $now ), $now )[0]['longest'] );
		self::assertSame( 0, OverviewPage::queuesNow( $this->location, (string) wp_date( 'Y-m-d', $now ), $now + 60 )[0]['longest'] );
	}

	public function test_a_desk_on_a_pause_names_the_pause(): void {
		$now = time();
		self::assertIsArray( Shift::choose( get_current_user_id(), $this->desk, $now ) );
		self::assertIsArray( Shift::pause( get_current_user_id(), $now, 'break' ) );
		$desk = OverviewPage::desksNow( $this->location, $now )[0];
		self::assertSame( OverviewPage::DESK_PAUSED, $desk['state'] );
		self::assertNotSame( '', $desk['reason'] );
	}

	public function test_only_a_device_that_needs_a_look_is_counted(): void {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Totem', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		Pairing::revoke( (int) $claim['device']['id'], 1, time() );
		self::assertSame( 0, OverviewPage::locations( time() )[0]['devices'], 'A revoked device warns of nothing.' );
	}

	public function test_the_cards_check_whether_the_panels_only_files_are_reachable(): void {
		$path    = PrivateMedia::path();
		$made    = ! is_dir( $path );
		$asked   = 0;
		$refuse  = static function () use ( &$asked ): array {
			++$asked;
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 403,
					'message' => 'Forbidden',
				),
				'cookies'  => array(),
			);
		};
		wp_mkdir_p( $path );
		delete_option( PrivateMedia::CHECK_OPTION );
		add_filter( 'pre_http_request', $refuse );
		try {
			OverviewPage::partials( time() );
		} finally {
			remove_filter( 'pre_http_request', $refuse );
			if ( $made ) {
				foreach ( (array) glob( $path . '/{,.}[!.]*', GLOB_BRACE ) as $file ) {
					wp_delete_file( (string) $file );
				}
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the folder this test made.
			}
		}
		self::assertSame( 1, $asked );
		self::assertNotNull( PrivateMedia::lastCheck() );
	}
}
