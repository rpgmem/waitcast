<?php
/**
 * The tickets screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Admin\TicketsPage;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the tickets screen (#929) answers at its edges: a refusal is a 403,
 * a download nothing can log is a 503; one page of tickets offers no other
 * page; the screen finds its template by the plugin's path; and a waiting
 * ticket is a status the filter knows, read from outside.
 *
 * @covers \WaitCast\Admin\TicketsPage
 */
final class TicketsPageRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$_POST = array();
		remove_all_filters( Identity::FILTER );
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		remove_all_filters( Identity::FILTER );
		parent::tear_down();
	}

	/**
	 * The response code a call dies with.
	 *
	 * @param callable $call The call.
	 */
	private function dies( callable $call ): ?int {
		$code    = null;
		$handler = static function () use ( &$code ): callable {
			return static function ( $message, $title, $args ) use ( &$code ): void {
				$code = is_array( $args ) ? ( $args['response'] ?? null ) : null;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			$call();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		return $code;
	}

	/**
	 * The screen, rendered from another working directory.
	 */
	private function render(): string {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			TicketsPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		return $html;
	}

	public function test_a_refusal_is_a_403_and_a_download_nothing_can_log_a_503(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->dies( array( TicketsPage::class, 'render' ) ) );
		self::assertSame( 403, $this->dies( array( TicketsPage::class, 'download' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::ADMINISTRATOR ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( TicketsPage::NONCE );
		self::assertSame( 503, $this->dies( array( TicketsPage::class, 'download' ) ) );
	}

	public function test_one_page_of_tickets_offers_no_other_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue    = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Main',
			)
		);
		$service  = (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		self::assertIsArray( TicketService::issue( $service, TicketService::TYPE_GENERAL, '', TicketService::SOURCE_CONSOLE ) );
		$html = $this->render();
		self::assertStringContainsString( 'Enrolment', $html );
		self::assertStringNotContainsString( 'wc-admin-pages', $html );
	}

	public function test_a_waiting_ticket_is_a_status_the_filter_knows(): void {
		self::assertSame( 'Waiting', TicketsPage::statuses()[ TicketService::STATUS_ISSUED ] );
		self::assertSame( TicketService::STATUS_ISSUED, TicketsPage::filter( array( 'status' => TicketService::STATUS_ISSUED ) )['status'] );
	}
}
