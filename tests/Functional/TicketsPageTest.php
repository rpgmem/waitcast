<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\TicketsPage;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;
use WPDieException;

/**
 * WaitCast → Tickets (#109): who reaches it, what the filter accepts, the
 * exact-name match through the keyed hash, the pages, and each row.
 *
 * @covers \WaitCast\Admin\TicketsPage
 * @covers \WaitCast\Queue\Tickets
 */
final class TicketsPageTest extends WP_UnitTestCase {

	private int $location;
	private int $other;
	private int $enrolment;
	private int $records;
	private int $desk;
	private string $today;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'time_format', 'H:i' );
		$_POST           = array();
		$this->today     = TicketsPage::days()[0];
		$this->location  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue           = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->enrolment = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		$this->records   = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Records',
				'prefix_general' => 'B',
			)
		);
		$this->desk      = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 3',
			)
		);
	}

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * A ticket written straight to the table.
	 *
	 * @param string               $name    The name typed on the issuer.
	 * @param array<string, mixed> $columns Columns to override.
	 */
	private function ticket( string $name, array $columns = array() ): int {
		static $number = 0;
		++$number;
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => $this->location,
				'queue_id'       => 1,
				'service_id'     => $this->enrolment,
				'day'            => $this->today,
				'number'         => $number,
				'code'           => 'A' . str_pad( (string) $number, 3, '0', STR_PAD_LEFT ),
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => '' === $name ? '' : Encryption::encrypt( $name ),
				'name_hash'      => TicketService::nameHash( $name ),
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $number ),
				'issued_at'      => 1000 + $number,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	/**
	 * Post the form as the screen prints it.
	 *
	 * @param array<string, mixed> $fields The fields.
	 * @param string|null          $nonce  The nonce, a valid one by default.
	 */
	private function post( array $fields, ?string $nonce = null ): void {
		$_POST = array_map( 'wp_slash', $fields + array( '_wpnonce' => $nonce ?? wp_create_nonce( TicketsPage::NONCE ) ) );
	}

	private function render(): string {
		ob_start();
		TicketsPage::render();
		return (string) ob_get_clean();
	}

	private function manager(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function test_only_a_holder_of_the_capability_reaches_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		try {
			TicketsPage::render();
			self::fail( 'An operator must not see the tickets.' );
		} catch ( WPDieException $e ) {
			self::assertStringContainsString( 'permission', $e->getMessage() );
		}
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ), Roles::VIEW_TICKETS ) );
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => 'administrator' ) ), Roles::VIEW_TICKETS ) );
		self::assertFalse( user_can( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ), Roles::VIEW_TICKETS ) );
	}

	public function test_the_days_are_today_and_the_kept_ones_before_it(): void {
		$days = TicketsPage::days();
		self::assertCount( DailyJob::RETENTION_DAYS + 1, $days );
		self::assertSame( wp_date( 'Y-m-d' ), $days[0] );
		self::assertSame( ( new \DateTimeImmutable( $days[0] ) )->modify( '-' . DailyJob::RETENTION_DAYS . ' days' )->format( 'Y-m-d' ), end( $days ) );
	}

	public function test_the_filter_refuses_what_it_does_not_know(): void {
		$filter = TicketsPage::filter(
			array(
				'day'      => '2001-01-01',
				'location' => '-4',
				'service'  => array( 1 ),
				'status'   => 'deleted',
				'name'     => array( 'x' ),
				'page'     => '-3',
			)
		);
		self::assertSame( $this->today, $filter['day'], 'A day out of the window falls back to today.' );
		self::assertSame( 4, $filter['location'] );
		self::assertSame( 0, $filter['service'] );
		self::assertSame( '', $filter['status'] );
		self::assertSame( '', $filter['name'] );
		self::assertSame( '', $filter['name_hash'] );
		self::assertSame( 3, $filter['page'] );
		self::assertSame( 1, TicketsPage::filter( array( 'page' => '0' ) )['page'] );

		$kept = TicketsPage::days()[ DailyJob::RETENTION_DAYS ];
		self::assertSame( $kept, TicketsPage::filter( array( 'day' => $kept ) )['day'] );
		self::assertSame( TicketService::STATUS_ABSENT, TicketsPage::filter( array( 'status' => 'ABSENT' ) )['status'] );
	}

	public function test_a_post_without_a_valid_nonce_is_ignored(): void {
		$this->post( array( 'status' => TicketService::STATUS_ABSENT ), 'fake-nonce' );
		self::assertSame( '', TicketsPage::requested()['status'] );

		$_POST = array( 'status' => TicketService::STATUS_ABSENT );
		self::assertSame( '', TicketsPage::requested()['status'] );

		$this->post( array( 'status' => TicketService::STATUS_ABSENT ) );
		self::assertSame( TicketService::STATUS_ABSENT, TicketsPage::requested()['status'] );
	}

	public function test_the_name_matches_whole_in_any_case_and_with_or_without_accents(): void {
		$this->ticket( 'José da Conceição' );
		$this->ticket( 'Maria Souza' );

		$found = Tickets::search( TicketsPage::filter( array( 'name' => '  jose DA conceicao ' ) ), 50, 0 );
		self::assertSame( 1, $found['total'] );
		self::assertSame( 'José da Conceição', Encryption::decrypt( $found['rows'][0]['name_encrypted'] ) );

		self::assertSame( 0, Tickets::search( TicketsPage::filter( array( 'name' => 'José' ) ), 50, 0 )['total'], 'Part of a name finds nothing.' );
		self::assertSame( 2, Tickets::search( TicketsPage::filter( array( 'name' => '' ) ), 50, 0 )['total'] );
	}

	public function test_each_filter_narrows_the_day(): void {
		$yesterday = TicketsPage::days()[1];
		$this->ticket( 'Ana Lima' );
		$this->ticket( 'Bia Melo', array( 'service_id' => $this->records ) );
		$this->ticket( 'Caio Reis', array( 'status' => TicketService::STATUS_ABSENT ) );
		$this->ticket( 'Davi Rocha', array( 'location_id' => $this->other ) );
		$this->ticket( 'Eva Nunes', array( 'day' => $yesterday ) );

		$count = static fn( array $values ): int => Tickets::search( TicketsPage::filter( $values ), 50, 0 )['total'];
		self::assertSame( 4, $count( array() ) );
		self::assertSame( 1, $count( array( 'day' => $yesterday ) ) );
		self::assertSame( 3, $count( array( 'location' => (string) $this->location ) ) );
		self::assertSame( 1, $count( array( 'service' => (string) $this->records ) ) );
		self::assertSame( 1, $count( array( 'status' => TicketService::STATUS_ABSENT ) ) );
		self::assertSame( 0, $count( array( 'status' => TicketService::STATUS_ABSENT, 'service' => (string) $this->records ) ) );
	}

	public function test_a_page_holds_fifty_in_the_order_they_were_issued(): void {
		for ( $i = 0; $i < TicketsPage::PER_PAGE + 3; $i++ ) {
			$this->ticket( 'Ana Lima' );
		}
		$first  = Tickets::search( TicketsPage::filter( array() ), TicketsPage::PER_PAGE, 0 );
		$second = Tickets::search( TicketsPage::filter( array() ), TicketsPage::PER_PAGE, TicketsPage::PER_PAGE );
		self::assertSame( TicketsPage::PER_PAGE + 3, $first['total'] );
		self::assertCount( TicketsPage::PER_PAGE, $first['rows'] );
		self::assertCount( 3, $second['rows'] );
		self::assertLessThan( $second['rows'][0]['issued_at'], $first['rows'][ TicketsPage::PER_PAGE - 1 ]['issued_at'] );

		$this->manager();
		$this->post( array( 'page' => '2' ) );
		$html = $this->render();
		self::assertStringContainsString( 'Page 2 of 2', $html );
		self::assertMatchesRegularExpression( '/name="page" value="3"\s+disabled=\'disabled\'/', $html, 'Next stops at the last page.' );
		self::assertSame( 3, substr_count( $html, 'class="wc-tickets-code"' ) );
	}

	public function test_a_row_shows_the_full_name_the_desk_and_the_operator(): void {
		$operator = self::factory()->user->create( array( 'display_name' => 'Ana Operadora' ) );
		$id       = $this->ticket(
			'José da Conceição',
			array(
				'type'        => TicketService::TYPE_PRIORITY,
				'status'      => TicketService::STATUS_FINISHED,
				'desk_id'     => $this->desk,
				'called_by'   => $operator,
				'called_at'   => 1796637600,
				'finished_at' => 1796638200,
				'issued_at'   => 1796637000,
				'source'      => TicketService::SOURCE_BOOKING,
			)
		);
		$row      = TicketsPage::row( (array) Tickets::find( $id ) );
		self::assertSame( 'José da Conceição', $row['name'] );
		self::assertSame( 'Enrolment', $row['service'] );
		self::assertSame( 'Priority', $row['kind'] );
		self::assertSame( 'Finished', $row['status'] );
		self::assertSame( wp_date( 'H:i', 1796637600 ), $row['called'] );
		self::assertSame( 'Desk 3', $row['desk'] );
		self::assertSame( 'Ana Operadora', $row['operator'] );
		self::assertSame( 'Booking', $row['source'] );

		$bare = TicketsPage::row( (array) Tickets::find( $this->ticket( '' ) ) );
		self::assertSame( '—', $bare['name'] );
		self::assertSame( '—', $bare['called'] );
		self::assertSame( '—', $bare['desk'] );
		self::assertSame( '—', $bare['operator'] );
		self::assertSame( 'General', $bare['kind'] );
		self::assertSame( 'Issuer', $bare['source'] );

		$this->manager();
		$html = $this->render();
		self::assertStringContainsString( '<td>José da Conceição</td>', $html );
		self::assertStringContainsString( '<td>Ana Operadora</td>', $html );
		self::assertStringContainsString( '2 tickets', $html );
	}

	public function test_the_screen_says_so_when_nothing_matches_and_keeps_the_name_out_of_the_address(): void {
		$this->manager();
		$this->post( array( 'name' => 'Nobody Here' ) );
		$html = $this->render();
		self::assertStringContainsString( 'No tickets match.', $html );
		self::assertStringNotContainsString( '<table', $html );
		self::assertStringContainsString( 'method="post"', $html );
		self::assertStringContainsString( 'value="Nobody Here"', $html, 'The field keeps what was searched.' );
		self::assertStringNotContainsString( 'name=Nobody', $html );
	}

	public function test_the_entry_joins_the_waitcast_menu_and_its_style_loads_there_only(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		$this->manager();
		TicketsPage::menu();
		$entry = array_values( array_filter( $submenu[ ContentPage::SLUG ], static fn( array $item ): bool => TicketsPage::SLUG === $item[2] ) );
		self::assertCount( 1, $entry );
		self::assertSame( Roles::VIEW_TICKETS, $entry[0][1] );

		wp_styles()->queue = array();
		TicketsPage::enqueue( 'toplevel_page_' . ContentPage::SLUG );
		self::assertFalse( wp_style_is( 'waitcast-admin' ) );
		TicketsPage::enqueue( get_plugin_page_hookname( TicketsPage::SLUG, ContentPage::SLUG ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
	}
}
