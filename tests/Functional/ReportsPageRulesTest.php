<?php
/**
 * The reports screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ReportsPage;
use WaitCast\Database\Schema;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Encryption;
use WaitCast\Reports\Report;
use WP_UnitTestCase;

/**
 * What the reports screen (#914) answers at its edges: a refusal is a 403,
 * a cell with nothing measured is a dash and a cell of the wrong type is
 * refused, an empty period totals to zero, every row's cells keep their
 * kinds, the totals sum every row, a duration turns at the hour, and the
 * first page is the one shown when none is asked for.
 *
 * @covers \WaitCast\Admin\ReportsPage
 */
final class ReportsPageRulesTest extends WP_UnitTestCase {

	private const DAY = '2026-11-02';

	private int $location;
	private int $enrolment;
	private int $records;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location  = (int) Locations::insert( array( 'name' => 'Reception' ) );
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
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => 'Records',
			)
		);
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * A filter over November 2026.
	 *
	 * @param string $group The grouping.
	 * @return array<string, mixed>
	 */
	private function filter( string $group ): array {
		return Report::filter(
			array(
				'from'  => '2026-11-01',
				'to'    => '2026-11-30',
				'group' => $group,
			),
			time()
		);
	}

	/**
	 * A row in one of the plugin's tables.
	 *
	 * @param string               $table  The table.
	 * @param array<string, mixed> $values The row.
	 */
	private function row( string $table, array $values ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
		$wpdb->insert( Schema::table( $table ), $values + array( 'location_id' => $this->location ) );
	}

	/**
	 * The response code a refusal asks for.
	 *
	 * @param callable $call What is refused.
	 */
	private function refusal( callable $call ): mixed {
		$args    = null;
		$handler = static function () use ( &$args ): callable {
			return static function ( $message, $title, $given ) use ( &$args ): void {
				$args = $given;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			$call();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		return is_array( $args ) ? ( $args['response'] ?? null ) : null;
	}

	public function test_a_refusal_is_a_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->refusal( array( ReportsPage::class, 'render' ) ) );
		self::assertSame( 403, $this->refusal( array( ReportsPage::class, 'download' ) ) );
	}

	public function test_a_cell_with_nothing_measured_is_a_dash_and_one_of_another_type_is_refused(): void {
		self::assertSame( '—', ReportsPage::screenCell( array( ReportsPage::SECONDS, null ) ) );
		self::assertSame( '—', ReportsPage::screenCell( array( ReportsPage::SCORE, null ) ) );
		self::assertSame( '1:05', ReportsPage::screenCell( array( ReportsPage::SECONDS, '65' ) ) );
		self::assertSame( '5', ReportsPage::screenCell( array( ReportsPage::TEXT, 5 ) ) );
	}

	public function test_a_duration_turns_at_the_hour(): void {
		self::assertSame( '59:59', ReportsPage::duration( 3599 ) );
		self::assertSame( '1:00:00', ReportsPage::duration( 3600 ) );
		self::assertSame( '2:01:00', ReportsPage::duration( 7260 ) );
	}

	public function test_an_empty_period_totals_to_zero_and_each_table_heads_with_its_grouping(): void {
		self::assertSame( array( ReportsPage::COUNT, 0 ), ReportsPage::table( $this->filter( Report::GROUP_HOUR ) )['total'][0] );
		self::assertSame( array( ReportsPage::COUNT, 0 ), ReportsPage::table( $this->filter( Report::GROUP_OPERATOR ) )['total'][0] );
		self::assertSame( array( ReportsPage::COUNT, 0 ), ReportsPage::table( $this->filter( Report::GROUP_DESK ) )['total'][0] );
		self::assertSame(
			array( array( ReportsPage::COUNT, 0 ), array( ReportsPage::SECONDS, 0 ), array( ReportsPage::SECONDS, null ) ),
			ReportsPage::table( $this->filter( Report::GROUP_PAUSES ) )['total']
		);
		self::assertSame( 'Location', ReportsPage::table( $this->filter( Report::GROUP_SCORES ) )['head'][0][0] );
		self::assertSame( 'Day', ReportsPage::table( $this->filter( Report::GROUP_COMMENTS ) )['head'][0][0] );
	}

	public function test_the_pauses_total_every_row(): void {
		$this->row( Schema::PAUSE_STATS, array( 'day' => self::DAY, 'user_id' => 7, 'desk_id' => 3, 'reason' => 'break', 'reason_label' => 'Break', 'pauses' => 2, 'seconds' => 600 ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => self::DAY, 'user_id' => 8, 'desk_id' => 3, 'reason' => 'lunch', 'reason_label' => 'Lunch', 'pauses' => 1, 'seconds' => 3600 ) );
		self::assertSame( array( array( ReportsPage::COUNT, 3 ), array( ReportsPage::SECONDS, 4200 ), array( ReportsPage::SECONDS, 1400 ) ), ReportsPage::table( $this->filter( Report::GROUP_PAUSES ) )['total'] );
	}

	public function test_a_forward_keeps_its_cells_and_its_reason_s_name(): void {
		$this->row( Schema::FORWARD_STATS, array( 'day' => self::DAY, 'from_service_id' => $this->enrolment, 'service_id' => $this->records, 'reason' => 'doc', 'reason_label' => 'Missing ID', 'forwards' => 3 ) );
		$row = ReportsPage::table( $this->filter( Report::GROUP_FORWARDS ) )['rows'][0];
		self::assertSame( array( ReportsPage::TEXT, ReportsPage::TEXT, ReportsPage::TEXT, ReportsPage::TEXT, ReportsPage::COUNT ), array_column( $row, 0 ) );
		self::assertSame( array( 'Reception', 'Enrolment', 'Records', 'Missing ID', '3' ), array_map( array( ReportsPage::class, 'screenCell' ), $row ) );
	}

	public function test_the_scores_total_every_row_and_name_an_answer_without_a_desk(): void {
		$ticket = 0;
		foreach ( array( array( $this->enrolment, 5 ), array( $this->enrolment, 4 ), array( $this->records, 1 ) ) as $answer ) {
			$this->row(
				Schema::RATINGS,
				array(
					'ticket_id'         => ++$ticket,
					'day'               => self::DAY,
					'service_id'        => $answer[0],
					'score'             => $answer[1],
					'comment_encrypted' => Encryption::encrypt( 'fake-comment' ),
					'created_at'        => time(),
				)
			);
		}
		$table = ReportsPage::table( $this->filter( Report::GROUP_SCORES ) );
		self::assertSame( 'No desk', ReportsPage::screenCell( $table['rows'][0][2] ) );
		self::assertSame( array( '3', number_format_i18n( 10 / 3, 1 ), '33%', '0%', '0%', '33%', '33%' ), array_map( array( ReportsPage::class, 'screenCell' ), $table['total'] ) );
		self::assertSame( 'No desk', ReportsPage::screenCell( ReportsPage::table( $this->filter( Report::GROUP_COMMENTS ) )['rows'][0][3] ) );
	}

	public function test_a_play_by_panel_keeps_its_cells(): void {
		global $wpdb;
		$day = (string) wp_date( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
		$this->row(
			Schema::DEVICES,
			array(
				'kind'       => Devices::KIND_PANEL,
				'label'      => 'Hall',
				'token_hash' => hash( 'sha256', wp_generate_password( 12, false ) ),
				'rotated_at' => time(),
				'paired_at'  => time(),
			)
		);
		$this->row(
			Schema::PLAYS,
			array(
				'day'       => $day,
				'device_id' => (int) $wpdb->insert_id,
				'kind'      => ContentItems::KIND_VIDEO,
				'ref'       => '12',
				'title'     => 'Vaccination',
				'plays'     => 10,
				'seconds'   => 300,
				'first_at'  => time() - 2 * DAY_IN_SECONDS,
				'last_at'   => time() - 2 * DAY_IN_SECONDS + 60,
			)
		);
		$filter = Report::filter(
			array(
				'from'  => $day,
				'to'    => $day,
				'group' => Report::GROUP_PANELS,
			),
			time()
		);
		$row    = ReportsPage::table( $filter )['rows'][0];
		self::assertSame( array( 'Hall', 'Reception' ), array_map( array( ReportsPage::class, 'screenCell' ), array_slice( $row, 2, 2 ) ) );
		self::assertSame( array( ReportsPage::TEXT, ReportsPage::TEXT ), array_column( array_slice( $row, 2, 2 ), 0 ) );
	}

	public function test_the_first_page_is_shown_when_none_is_asked_for(): void {
		for ( $day = 1; $day <= ReportsPage::PER_PAGE + 1; $day++ ) {
			$this->row(
				Schema::DAILY_STATS,
				array(
					'day'        => sprintf( '2026-11-%02d', $day ),
					'service_id' => $this->enrolment,
					'issued'     => 1,
				)
			);
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_GET  = array(
			'from'  => '2026-11-01',
			'to'    => '2026-11-30',
			'group' => Report::GROUP_DAY,
		);
		$first = ReportsPage::screenCell( ReportsPage::page( ReportsPage::table( $this->filter( Report::GROUP_DAY ) ), 1 )['table']['rows'][0][0] );
		$last  = ReportsPage::screenCell( ReportsPage::page( ReportsPage::table( $this->filter( Report::GROUP_DAY ) ), 2 )['table']['rows'][0][0] );
		// From another directory, so the template is found by the plugin's path and not the working one.
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			ReportsPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertStringContainsString( esc_html( $first ), $html );
		self::assertStringNotContainsString( esc_html( $last ), $html );
	}
}
