<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\OverviewPage;
use WaitCast\Admin\ReportsPage;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Follow\Survey;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\LowScore;
use WaitCast\Queue\TicketService;
use WaitCast\Reports\Report;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * What the satisfaction scores feed (#222): the reports and their CSV, the
 * Overview, and the push notice on a low score.
 *
 * @covers \WaitCast\Reports\Report
 * @covers \WaitCast\Admin\ReportsPage
 * @covers \WaitCast\Admin\OverviewPage
 * @covers \WaitCast\Push\LowScore
 * @covers \WaitCast\Follow\Survey
 */
final class SurveyReportsTest extends WP_UnitTestCase {

	private int $location;
	private int $service;
	private int $desk;
	private int $operator;
	private int $manager;

	/**
	 * What `site_pwa_push` was asked to send.
	 *
	 * @var list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->operator = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Ana Lima',
			)
		);
		$this->manager  = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		Settings::update( array( 'survey' => true ) );
		$this->sent = array();
		add_action(
			'site_pwa_push',
			function ( $users, $message, $kind ): void {
				$this->sent[] = array(
					'users'   => $users,
					'message' => $message,
					'kind'    => $kind,
				);
			},
			10,
			3
		);
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_push' );
		parent::tear_down();
	}

	/**
	 * Issue, call and finish a ticket, then rate it.
	 *
	 * @param int    $score   The score.
	 * @param string $comment The comment.
	 */
	private function rate( int $score, string $comment = '' ): void {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		$called = TicketService::callNext( $this->desk, $this->operator );
		self::assertIsArray( $called );
		$done = TicketService::finish( (int) $called['id'], $this->desk );
		self::assertIsArray( $done );
		self::assertTrue( Survey::rate( $done, $score, $comment, time() ) );
	}

	/**
	 * Today's filter for a grouping.
	 *
	 * @param string $group One of Report::GROUPS.
	 * @return array{from: string, to: string, location: int, service: int, group: string}
	 */
	private function today( string $group ): array {
		$day = (string) wp_date( 'Y-m-d' );
		return Report::filter(
			array(
				'from'  => $day,
				'to'    => $day,
				'group' => $group,
			),
			time()
		);
	}

	public function test_the_scores_report_counts_each_score_by_service_desk_and_operator(): void {
		$this->rate( 5 );
		$this->rate( 4 );
		$this->rate( 1, 'Slow' );

		$table = ReportsPage::table( $this->today( Report::GROUP_SCORES ) );
		self::assertCount( 1, $table['rows'], 'One service, one desk, one operator.' );
		$row = array_map( array( ReportsPage::class, 'screenCell' ), $table['rows'][0] );
		self::assertSame( array( 'Reception', 'Enrolment', 'Desk 2', 'Ana Lima', '3', number_format_i18n( 10 / 3, 1 ) ), array_slice( $row, 0, 6 ) );
		self::assertSame( array( '33%', '0%', '0%', '33%', '33%' ), array_slice( $row, 6 ), 'The share of each score, from the lowest.' );
		self::assertSame( '3', ReportsPage::screenCell( $table['total'][0] ) );
		self::assertSame( '3.33', ReportsPage::csvCell( $table['total'][1] ), 'The CSV keeps two decimals.' );

		$other = ReportsPage::table( Report::filter( array( 'group' => Report::GROUP_SCORES ), time() ) );
		self::assertSame( array(), $other['rows'], 'The default period ends yesterday, so today\'s answers wait for a period that holds today.' );
		$elsewhere = $this->today( Report::GROUP_SCORES );
		$elsewhere['location'] = $this->location + 1000;
		self::assertSame( array(), ReportsPage::table( $elsewhere )['rows'], 'The location narrows the scores.' );
	}

	public function test_the_comments_report_lists_the_kept_comments_newest_first_with_no_total(): void {
		$this->rate( 2, 'First one' );
		$this->rate( 5 );
		$this->rate( 4, "Second\none" );

		$table = ReportsPage::table( $this->today( Report::GROUP_COMMENTS ) );
		self::assertSame( array(), $table['total'] );
		self::assertCount( 2, $table['rows'], 'An answer with no comment is not listed.' );
		self::assertSame( "Second\none", $table['rows'][0][4][1], 'Newest first, decrypted.' );
		self::assertSame( 4, $table['rows'][0][5][1] );
		self::assertSame( 'First one', $table['rows'][1][4][1] );

		Survey::clearComments( time() + ( Survey::COMMENT_DAYS + 1 ) * DAY_IN_SECONDS );
		self::assertSame( array(), ReportsPage::table( $this->today( Report::GROUP_COMMENTS ) )['rows'], 'A cleared comment leaves the list.' );
		self::assertCount( 1, ReportsPage::table( $this->today( Report::GROUP_SCORES ) )['rows'], 'Its score stays.' );
	}

	public function test_the_csv_carries_the_scores_and_the_comments(): void {
		$this->rate( 1, '=HYPERLINK("x")' );
		foreach ( array( Report::GROUP_SCORES, Report::GROUP_COMMENTS ) as $group ) {
			$out = fopen( 'php://memory', 'w+' );
			self::assertIsResource( $out );
			ReportsPage::csv( $out, $this->today( $group ) );
			rewind( $out );
			$lines[ $group ] = explode( "\n", trim( substr( (string) stream_get_contents( $out ), 3 ) ) );
			fclose( $out );
		}
		self::assertStringContainsString( '"Mean score";"1 · Very bad (%)"', $lines[ Report::GROUP_SCORES ][0] );
		self::assertSame( 'Reception;Enrolment;"Desk 2";"Ana Lima";1;1.00;100;0;0;0;0', $lines[ Report::GROUP_SCORES ][1] );
		self::assertStringEndsWith( ';"\'=HYPERLINK(""x"")";1', $lines[ Report::GROUP_COMMENTS ][1], 'A comment that opens like a formula is neutralised.' );
	}

	public function test_the_reports_screen_offers_both_views_with_their_note(): void {
		$this->rate( 3, 'Fine' );
		wp_set_current_user( $this->manager );
		$_GET = $this->today( Report::GROUP_COMMENTS );
		ob_start();
		ReportsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		self::assertStringContainsString( 'value="' . Report::GROUP_SCORES . '"', $html );
		self::assertStringContainsString( '<td>Fine</td>', $html );
		self::assertStringNotContainsString( '<tfoot>', $html, 'The comments have no total.' );
		self::assertStringContainsString( 'never to a name', $html );
		self::assertStringNotContainsString( 'The wait runs from the issue', $html );
	}

	public function test_the_overview_shows_todays_mean_and_low_scores_while_the_survey_is_on(): void {
		$this->rate( 5 );
		$this->rate( 2 );
		$this->rate( 1 );

		$figures = Survey::day( $this->location, (string) wp_date( 'Y-m-d' ) );
		self::assertSame( 3, $figures['count'] );
		self::assertSame( 2, $figures['low'] );
		self::assertEqualsWithDelta( 8 / 3, $figures['mean'], 0.0001 );

		$html = OverviewPage::today( OverviewPage::locations( time() ), time() );
		self::assertStringContainsString( 'Mean score', $html );
		self::assertStringContainsString( number_format_i18n( 8 / 3, 1 ), $html );
		self::assertStringContainsString( '3 answers', $html );
		self::assertStringContainsString( '2 scores of 2 or less', $html );

		Settings::update( array( 'survey' => false ) );
		self::assertStringNotContainsString( 'Mean score', OverviewPage::today( OverviewPage::locations( time() ), time() ), 'Off, the column leaves.' );
		self::assertSame(
			array(
				'count' => 0,
				'mean'  => null,
				'low'   => 0,
			),
			Survey::day( $this->location + 1000, (string) wp_date( 'Y-m-d' ) )
		);
	}

	public function test_a_low_score_sends_one_notice_to_the_readers_of_reports_without_the_comment(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->rate( 4, 'Nice' );
		self::assertSame( array(), $this->sent, 'A good score sends nothing.' );

		$this->rate( 2, 'Maria was rude' );
		self::assertCount( 1, $this->sent );
		$notice = $this->sent[0];
		self::assertSame( LowScore::KIND, $notice['kind'] );
		self::assertContains( $this->manager, $notice['users'] );
		self::assertContains( $admin, $notice['users'], 'An administrator holds every capability.' );
		self::assertNotContains( $this->operator, $notice['users'], 'Never an operator.' );
		self::assertSame( 'Low score at Reception', $notice['message']['title'] );
		self::assertSame( 'Enrolment · Desk 2 · Score 2 of 5', $notice['message']['body'] );
		self::assertStringNotContainsString( 'Maria', (string) wp_json_encode( $notice['message'] ), 'The comment never travels.' );
		self::assertStringContainsString( 'group=' . Report::GROUP_COMMENTS, $notice['message']['url'] );
		self::assertStringStartsWith( 'waitcast-rating-', $notice['message']['tag'] );

		$this->rate( 1 );
		self::assertCount( 2, $this->sent, 'One notice per low score.' );
		self::assertNotSame( $this->sent[0]['message']['tag'], $this->sent[1]['message']['tag'] );
	}

	public function test_no_reader_means_no_notice(): void {
		wp_delete_user( $this->manager );
		foreach ( get_users( array( 'capability__in' => array( Roles::VIEW_REPORTS, 'manage_options' ) ) ) as $user ) {
			wp_delete_user( $user->ID );
		}
		self::assertSame( array(), LowScore::readers() );
		$this->rate( 1 );
		self::assertSame( array(), $this->sent );
	}

	public function test_the_kind_is_declared_to_readers_of_reports_and_to_the_follow_page_only(): void {
		self::assertArrayHasKey( LowScore::KIND, apply_filters( 'site_pwa_push_types', array() ), 'The follow page asks with no account.' );
		wp_set_current_user( $this->manager );
		self::assertArrayHasKey( LowScore::KIND, LowScore::types( array() ) );
		wp_set_current_user( $this->operator );
		self::assertArrayNotHasKey( LowScore::KIND, LowScore::types( array() ) );
		self::assertSame( array( 'other' => 1 ), LowScore::types( array( 'other' => 1 ) ) );
		wp_set_current_user( 0 );
		self::assertSame( array( LowScore::KIND ), array_keys( LowScore::types( 'not a list' ) ), 'A value that is not a list starts a new one.' );
	}

	public function test_a_deleted_operator_and_a_rating_with_no_desk_are_named(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- an answer as an older row could hold it.
		$wpdb->insert(
			Schema::table( Schema::RATINGS ),
			array(
				'ticket_id'         => 999999,
				'day'               => (string) wp_date( 'Y-m-d' ),
				'location_id'       => $this->location,
				'service_id'        => $this->service,
				'score'             => 3,
				'comment_encrypted' => 'not a ciphertext',
				'created_at'        => time(),
			)
		);
		$row = array_map( array( ReportsPage::class, 'screenCell' ), ReportsPage::table( $this->today( Report::GROUP_SCORES ) )['rows'][0] );
		self::assertSame( array( 'No desk', 'No operator' ), array( $row[2], $row[3] ) );
		self::assertSame( array(), ReportsPage::table( $this->today( Report::GROUP_COMMENTS ) )['rows'], 'A comment that no longer decrypts is left out.' );
	}
}
