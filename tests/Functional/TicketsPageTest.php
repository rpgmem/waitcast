<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Capture;
use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Admin\TicketsPage;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketSearch;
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
 * @covers \WaitCast\Queue\TicketSearch
 */
final class TicketsPageTest extends WP_UnitTestCase {

	private int $location;
	private int $other;
	private int $enrolment;
	private int $records;
	private int $desk;
	private string $today;

	/**
	 * What Free Form Certificate's log received.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'time_format', 'H:i' );
		$_POST           = array();
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		$this->logged = array();
		add_action(
			'ffc_log_external_activity',
			function ( ...$args ): void {
				$this->logged[] = $args;
			},
			10,
			4
		);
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
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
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

		$found = TicketSearch::search( TicketsPage::filter( array( 'name' => '  jose DA conceicao ' ) ), 50, 0 );
		self::assertSame( 1, $found['total'] );
		self::assertSame( 'José da Conceição', Encryption::decrypt( $found['rows'][0]['name_encrypted'] ) );

		self::assertSame( 0, TicketSearch::search( TicketsPage::filter( array( 'name' => 'José' ) ), 50, 0 )['total'], 'Part of a name finds nothing.' );
		self::assertSame( 2, TicketSearch::search( TicketsPage::filter( array( 'name' => '' ) ), 50, 0 )['total'] );
	}

	public function test_each_filter_narrows_the_day(): void {
		$yesterday = TicketsPage::days()[1];
		$this->ticket( 'Ana Lima' );
		$this->ticket( 'Bia Melo', array( 'service_id' => $this->records ) );
		$this->ticket( 'Caio Reis', array( 'status' => TicketService::STATUS_ABSENT ) );
		$this->ticket( 'Davi Rocha', array( 'location_id' => $this->other ) );
		$this->ticket( 'Eva Nunes', array( 'day' => $yesterday ) );

		$count = static fn( array $values ): int => TicketSearch::search( TicketsPage::filter( $values ), 50, 0 )['total'];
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
		$first  = TicketSearch::search( TicketsPage::filter( array() ), TicketsPage::PER_PAGE, 0 );
		$second = TicketSearch::search( TicketsPage::filter( array() ), TicketsPage::PER_PAGE, TicketsPage::PER_PAGE );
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
				'finished_at' => 1796638500,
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
		self::assertSame( '10:00', $row['wait'], 'Called ten minutes after it was issued.' );
		self::assertSame( '15:00', $row['serving'], 'Finished fifteen minutes after the call.' );

		$bare = TicketsPage::row( (array) Tickets::find( $this->ticket( '' ) ) );
		self::assertSame( '—', $bare['name'] );
		self::assertSame( '—', $bare['called'] );
		self::assertSame( '—', $bare['desk'] );
		self::assertSame( '—', $bare['operator'] );
		self::assertSame( 'General', $bare['kind'] );
		self::assertSame( 'Issuer', $bare['source'] );
		self::assertSame( '—', $bare['wait'] );
		self::assertSame( '—', $bare['serving'] );

		$this->manager();
		$html = $this->render();
		self::assertStringContainsString( '<td>José da Conceição</td>', $html );
		self::assertStringContainsString( '<td>Ana Operadora</td>', $html );
		self::assertStringContainsString( '<td>10:00</td>', $html );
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

	private function auditor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::ADMINISTRATOR ) ) );
	}

	private function logAvailable(): void {
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
	}

	/**
	 * The CSV of a filter, read back as rows.
	 *
	 * @param array<string, mixed> $values The filter's values.
	 * @return array{0: int, 1: list<list<string>>}
	 */
	private function csv( array $values ): array {
		$out = fopen( 'php://memory', 'w+' );
		self::assertIsResource( $out );
		$written = TicketsPage::csv( $out, TicketsPage::filter( $values ) );
		rewind( $out );
		$text = (string) stream_get_contents( $out );
		fclose( $out );
		self::assertStringStartsWith( "\xEF\xBB\xBF", $text );
		$rows = array();
		foreach ( explode( "\n", trim( substr( $text, 3 ) ) ) as $line ) {
			$rows[] = str_getcsv( $line, ';', '"', '' );
		}
		return array( $written, $rows );
	}

	public function test_a_duration_needs_both_its_times_and_never_goes_below_zero(): void {
		$base = array(
			'issued_at'   => 1000,
			'called_at'   => null,
			'finished_at' => null,
		);
		self::assertSame(
			array(
				'wait'    => null,
				'serving' => null,
			),
			TicketsPage::durations( array_merge( (array) Tickets::find( $this->ticket( 'Ana Lima' ) ), $base ) )
		);
		$id = $this->ticket( 'Bia Melo' );
		self::assertSame(
			array(
				'wait'    => 90,
				'serving' => null,
			),
			TicketsPage::durations( array_merge( (array) Tickets::find( $id ), array( 'issued_at' => 1000, 'called_at' => 1090 ) ) )
		);
		self::assertSame(
			array(
				'wait'    => 0,
				'serving' => 0,
			),
			TicketsPage::durations(
				array_merge(
					(array) Tickets::find( $id ),
					array(
						'issued_at'   => 1000,
						'called_at'   => 990,
						'finished_at' => 980,
					)
				)
			),
			'A clock that moved back gives zero, never a negative duration.'
		);
		self::assertNull(
			TicketsPage::durations( array_merge( (array) Tickets::find( $id ), array( 'called_at' => null, 'finished_at' => 2000 ) ) )['serving'],
			'Never called, never served.'
		);
	}

	public function test_the_csv_holds_every_ticket_of_the_filtered_day_with_its_durations(): void {
		$operator = self::factory()->user->create( array( 'display_name' => 'Ana Operadora' ) );
		$this->ticket(
			'=HYPERLINK("x")',
			array(
				'status'      => TicketService::STATUS_FINISHED,
				'desk_id'     => $this->desk,
				'called_by'   => $operator,
				'issued_at'   => 1796637000,
				'called_at'   => 1796637090,
				'finished_at' => 1796637400,
			)
		);
		$this->ticket( '', array( 'issued_at' => 1796638000 ) );
		$this->ticket( 'Davi Rocha', array( 'location_id' => $this->other ) );

		list( $written, $rows ) = $this->csv( array( 'location' => (string) $this->location ) );
		self::assertSame( 2, $written );
		self::assertCount( 3, $rows );
		self::assertSame( array( 'Day', 'Ticket', 'Name', 'Service', 'Kind', 'Status', 'Issued', 'Called', 'Finished', 'Wait (seconds)', 'Service time (seconds)', 'Desk', 'Operator', 'Source' ), $rows[0] );
		self::assertSame( $this->today, $rows[1][0] );
		self::assertSame( "'=HYPERLINK(\"x\")", $rows[1][2], 'A name that opens like a formula is neutralised.' );
		self::assertSame( '90', $rows[1][9] );
		self::assertSame( '310', $rows[1][10] );
		self::assertSame( 'Desk 3', $rows[1][11] );
		self::assertSame( 'Ana Operadora', $rows[1][12] );
		self::assertSame( '', $rows[2][2], 'No name is an empty cell, not a dash.' );
		self::assertSame( '', $rows[2][7], 'Nor is a time that never came.' );
		self::assertSame( '', $rows[2][11] );
		self::assertSame( '', $rows[2][12] );
		self::assertSame( '', $rows[2][9] );
		self::assertSame( '', $rows[2][10] );
	}

	public function test_the_csv_reads_past_one_chunk(): void {
		for ( $i = 0; $i < TicketsPage::CSV_CHUNK + 2; $i++ ) {
			$this->ticket( 'Ana Lima' );
		}
		list( $written, $rows ) = $this->csv( array() );
		self::assertSame( TicketsPage::CSV_CHUNK + 2, $written );
		self::assertCount( TicketsPage::CSV_CHUNK + 3, $rows );
	}

	public function test_the_download_is_offered_only_to_who_may_audit_and_while_it_can_be_logged(): void {
		$this->ticket( 'Ana Lima' );
		$this->manager();
		self::assertSame( 'hidden', TicketsPage::exportState() );
		self::assertStringNotContainsString( 'action=' . TicketsPage::CSV_ACTION, $this->render() );

		$this->auditor();
		self::assertSame( 'unavailable', TicketsPage::exportState() );
		$html = $this->render();
		self::assertStringNotContainsString( 'action=' . TicketsPage::CSV_ACTION, $html );
		self::assertStringContainsString( esc_html( TicketsPage::unavailable() ), $html );

		$this->logAvailable();
		self::assertSame( '', TicketsPage::exportState() );
		$html = $this->render();
		self::assertStringContainsString( 'formaction="' . esc_url( admin_url( 'admin-post.php?action=' . TicketsPage::CSV_ACTION ) ) . '"', $html );
		self::assertStringContainsString( 'Download CSV', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertSame( '', TicketsPage::exportState(), 'A site administrator audits too (#571).' );
	}

	public function test_the_download_refuses_without_both_capabilities_a_nonce_or_the_log(): void {
		$this->logAvailable();
		$this->post( array() );

		$this->manager();
		$this->assertDies( 'permission', 'A Manager may see tickets but not download them.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		$this->assertDies( 'permission', 'An Auditor does not see tickets.' );

		$this->auditor();
		$this->post( array(), 'fake-nonce' );
		$_REQUEST = $_POST;
		$this->assertDies( 'link you followed has expired', 'A forged nonce is refused.' );

		remove_all_filters( Identity::FILTER );
		$this->post( array() );
		$_REQUEST = $_POST;
		$this->assertDies( TicketsPage::unavailable(), 'Nothing can log it.' );
		self::assertSame( array(), $this->logged );
	}

	public function test_the_log_names_the_filter_never_the_name(): void {
		$this->auditor();
		TicketsPage::log(
			TicketsPage::filter(
				array(
					'location' => (string) $this->location,
					'status'   => TicketService::STATUS_FINISHED,
					'name'     => 'José da Conceição',
				)
			),
			3
		);
		self::assertCount( 1, $this->logged );
		list( $source, $action, $details, $user ) = $this->logged[0];
		self::assertSame( Capture::LOG_SOURCE, $source );
		self::assertSame( TicketsPage::LOG_EXPORTED, $action );
		self::assertSame(
			array(
				'day'      => $this->today,
				'location' => $this->location,
				'service'  => 0,
				'status'   => TicketService::STATUS_FINISHED,
				'by_name'  => true,
				'rows'     => 3,
			),
			$details
		);
		self::assertSame( get_current_user_id(), $user );
		self::assertStringNotContainsStringIgnoringCase( 'jos', (string) wp_json_encode( $this->logged ) );
		self::assertSame( 'waitcast-tickets-' . $this->today . '.csv', TicketsPage::filename( TicketsPage::filter( array() ) ) );
		self::assertArrayHasKey( 'external_' . Capture::LOG_SOURCE . '_' . TicketsPage::LOG_EXPORTED, Capture::labels( array() ) );
		TicketsPage::register();
		self::assertSame( 10, has_action( 'admin_post_' . TicketsPage::CSV_ACTION, array( TicketsPage::class, 'download' ) ) );
	}

	/**
	 * Run the download and expect it to stop with a message.
	 *
	 * @param string $message Part of the message.
	 * @param string $why     What the refusal proves.
	 */
	private function assertDies( string $message, string $why ): void {
		try {
			TicketsPage::download();
			self::fail( $why );
		} catch ( WPDieException $e ) {
			self::assertStringContainsString( $message, $e->getMessage(), $why );
		}
	}
}
