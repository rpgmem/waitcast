<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Database\Schema;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Reports\Report;
use WaitCast\Reports\WaitHistogram;
use WP_UnitTestCase;

/**
 * WaitCast → Reports (#42): the filter, the sums and weighted means of each
 * grouping, the CSV, and who reaches either.
 *
 * @covers \WaitCast\Reports\Report
 * @covers \WaitCast\Admin\ReportsPage
 */
final class ReportsTest extends WP_UnitTestCase {

	private int $location;
	private int $enrolment;
	private int $records;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'date_format', 'Y-m-d' );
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
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Records',
				'prefix_general' => 'B',
			)
		);
	}

	/**
	 * Write one consolidated row, as the daily job would.
	 *
	 * @param string             $day     The day.
	 * @param int                $service The service.
	 * @param array<string, int> $figures The columns that differ from zero.
	 * @param int|null           $location The location, this test's by default.
	 */
	private function stat( string $day, int $service, array $figures, ?int $location = null ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
		$wpdb->insert(
			Schema::table( Schema::DAILY_STATS ),
			$figures + array(
				'day'         => $day,
				'location_id' => $location ?? $this->location,
				'service_id'  => $service,
			)
		);
	}

	/**
	 * A filter for a fixed period.
	 *
	 * @param array<string, mixed> $input What the request adds.
	 * @return array{from: string, to: string, location: int, service: int, group: string}
	 */
	private function filter( array $input = array() ): array {
		return Report::filter( $input + array( 'from' => '2026-11-01', 'to' => '2026-11-30' ), time() );
	}

	private function fixtures(): void {
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 3, 'served' => 2, 'absent' => 1, 'wait_seconds' => 600, 'wait_count' => 2, 'service_seconds' => 300, 'service_count' => 2 ) );
		$this->stat( '2026-11-02', $this->records, array( 'issued' => 2, 'served' => 1, 'unattended' => 1, 'wait_seconds' => 60, 'wait_count' => 1, 'service_seconds' => 90, 'service_count' => 1 ) );
		$this->stat( '2026-11-03', $this->enrolment, array( 'issued' => 1, 'served' => 1, 'wait_seconds' => 120, 'wait_count' => 1, 'service_seconds' => 60, 'service_count' => 1 ) );
		$this->stat( '2026-10-31', $this->enrolment, array( 'issued' => 50, 'served' => 50 ) );
	}

	public function test_the_filter_defaults_to_the_thirty_days_ending_yesterday_in_the_sites_timezone(): void {
		// 02:00 UTC on 6 December is still 5 December in São Paulo.
		$now    = (int) gmmktime( 2, 0, 0, 12, 6, 2026 );
		$filter = Report::filter( array(), $now );
		self::assertSame( '2026-12-04', $filter['to'] );
		self::assertSame( '2026-11-05', $filter['from'] );
		self::assertSame( 0, $filter['location'] );
		self::assertSame( 0, $filter['service'] );
		self::assertSame( Report::GROUP_DAY, $filter['group'] );
	}

	public function test_the_filter_checks_every_value_it_is_given(): void {
		$now = (int) gmmktime( 15, 0, 0, 12, 6, 2026 );

		$swapped = Report::filter( array( 'from' => '2026-11-30', 'to' => '2026-11-01' ), $now );
		self::assertSame( array( '2026-11-01', '2026-11-30' ), array( $swapped['from'], $swapped['to'] ), 'A period given backwards is put in order.' );

		$long = Report::filter( array( 'from' => '2020-01-01', 'to' => '2026-11-30' ), $now );
		self::assertSame( '2025-11-30', $long['from'], 'A period is cut to 366 days from its end.' );

		$bad = Report::filter( array( 'from' => '2026-02-30', 'to' => "2026-11-30' OR 1=1", 'group' => 'location', 'location' => '-3', 'service' => array( 1 ) ), $now );
		self::assertSame( '2026-12-05', $bad['to'], 'A date that is not a real Y-m-d takes its default.' );
		self::assertSame( '2026-11-06', $bad['from'] );
		self::assertSame( Report::GROUP_DAY, $bad['group'] );
		self::assertSame( 0, $bad['location'] );
		self::assertSame( 0, $bad['service'] );

		$ids = Report::filter( array( 'location' => '7', 'service' => 9, 'group' => Report::GROUP_BOTH ), $now );
		self::assertSame( array( 7, 9, Report::GROUP_BOTH ), array( $ids['location'], $ids['service'], $ids['group'] ) );
	}

	public function test_by_day_sums_the_services_and_weighs_each_ticket_alike(): void {
		$this->fixtures();
		$rows = Report::rows( $this->filter() );
		self::assertSame( array( '2026-11-02', '2026-11-03' ), array_column( $rows, 'day' ), 'Only days inside the period, in order.' );
		self::assertSame( 'Reception', $rows[0]['location'] );
		self::assertSame( 0, $rows[0]['service_id'] );
		self::assertSame( '', $rows[0]['service'] );
		self::assertSame( array( 5, 3, 1, 1 ), array( $rows[0]['issued'], $rows[0]['served'], $rows[0]['absent'], $rows[0]['unattended'] ) );
		self::assertSame( 220, $rows[0]['wait'], '(600 + 60) / 3, not the mean of 300 and 60.' );
		self::assertSame( 130, $rows[0]['service_time'], '(300 + 90) / 3.' );
	}

	public function test_by_service_sums_the_days_and_by_both_keeps_each_row(): void {
		$this->fixtures();
		$rows = Report::rows( $this->filter( array( 'group' => Report::GROUP_SERVICE ) ) );
		self::assertSame( array( $this->enrolment, $this->records ), array_column( $rows, 'service_id' ) );
		self::assertSame( array( '', '' ), array_column( $rows, 'day' ) );
		self::assertSame( array( 'Enrolment', 'Records' ), array_column( $rows, 'service' ) );
		self::assertSame( 4, $rows[0]['issued'] );
		self::assertSame( 240, $rows[0]['wait'], '(600 + 120) / 3.' );

		$both = Report::rows( $this->filter( array( 'group' => Report::GROUP_BOTH ) ) );
		self::assertCount( 3, $both );
		self::assertSame( array( '2026-11-02', $this->enrolment, 300 ), array( $both[0]['day'], $both[0]['service_id'], $both[0]['wait'] ) );
	}

	public function test_a_location_and_a_service_narrow_the_rows(): void {
		$this->fixtures();
		$other = (int) Locations::insert( array( 'name' => 'Library' ) );
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 9 ), $other );

		self::assertSame( 15, Report::totals( $this->filter() )['issued'], 'Every location by default.' );
		self::assertSame( 6, Report::totals( $this->filter( array( 'location' => $this->location ) ) )['issued'] );
		self::assertSame( 9, Report::totals( $this->filter( array( 'location' => $other ) ) )['issued'] );
		self::assertSame( 2, Report::totals( $this->filter( array( 'service' => $this->records ) ) )['issued'] );
	}

	public function test_the_totals_weigh_every_row_and_measure_nothing_when_nothing_ran(): void {
		$this->fixtures();
		$totals = Report::totals( $this->filter() );
		self::assertSame( array( 6, 4, 1, 1 ), array( $totals['issued'], $totals['served'], $totals['absent'], $totals['unattended'] ) );
		self::assertSame( 195, $totals['wait'], '780 / 4.' );
		self::assertSame( 113, $totals['service_time'], '450 / 4, rounded.' );
		self::assertSame( 0, $totals['reclassified'] );
		$this->stat( '2026-11-05', $this->records, array( 'issued' => 2, 'served' => 2, 'reclassified' => 2 ) );
		$this->stat( '2026-11-05', $this->enrolment, array( 'issued' => 1, 'served' => 1, 'reclassified' => 1 ) );
		self::assertSame( 3, Report::totals( $this->filter() )['reclassified'], 'Reclassified tickets are summed like every count (#514).' );
		self::assertSame( 2, Report::rows( $this->filter( array( 'group' => Report::GROUP_BOTH, 'service' => $this->records ) ) )[1]['reclassified'] ?? null );

		$none = Report::totals( $this->filter( array( 'from' => '2025-01-01', 'to' => '2025-01-31' ) ) );
		self::assertSame( array( 0, 0, null, null ), array( $none['issued'], $none['served'], $none['wait'], $none['service_time'] ) );
		self::assertSame( array(), Report::rows( $this->filter( array( 'from' => '2025-01-01', 'to' => '2025-01-31' ) ) ) );
	}

	public function test_a_service_deleted_since_keeps_its_rows_under_its_id(): void {
		$this->stat( '2026-11-02', 999, array( 'issued' => 4 ) );
		$rows = Report::rows( $this->filter( array( 'group' => Report::GROUP_SERVICE ) ) );
		self::assertSame( '', $rows[0]['service'] );
		self::assertSame( 'Deleted (#999)', ReportsPage::name( $rows[0]['service'], $rows[0]['service_id'] ) );
		self::assertSame( 'Reception', ReportsPage::name( 'Reception', $this->location ) );
	}

	/**
	 * The CSV of a filter, as written.
	 *
	 * @param array<string, mixed> $input What the filter adds.
	 */
	private function csv( array $input = array() ): string {
		$out = fopen( 'php://memory', 'w+' );
		self::assertNotFalse( $out );
		ReportsPage::csv( $out, $this->filter( $input ) );
		rewind( $out );
		return (string) stream_get_contents( $out );
	}

	public function test_the_csv_carries_the_screens_rows_in_seconds_and_runs_no_formula(): void {
		$this->fixtures();
		$this->stat( '2026-11-04', $this->records, array( 'issued' => 1, 'absent' => 1, 'returned' => 1, 'reclassified' => 1 ) );
		Services::update( $this->records, array( 'name' => '=HYPERLINK("https://example.test")' ) );

		$csv = $this->csv( array( 'group' => Report::GROUP_BOTH ) );
		self::assertStringStartsWith( "\xEF\xBB\xBF", $csv, 'A byte-order mark, so a spreadsheet reads the accents.' );
		$lines = explode( "\n", trim( substr( $csv, 3 ) ) );
		self::assertSame( 'Day;Location;Service;Issued;Served;Absent;Returned;Carried;Reclassified;Unattended;"Mean wait (seconds)";"Median wait (seconds)";"Wait p90 (seconds)";"Mean service (seconds)";"Within target (%)";"Absent rate (%)"', $lines[0] );
		self::assertSame( '2026-11-02;Reception;Enrolment;3;2;1;0;0;0;0;300;;;150;0;50', $lines[1], 'A day counted without the bands has no median or p90.' );
		self::assertStringContainsString( ";\"'=HYPERLINK(\"\"https://example.test\"\")\";", $lines[2], 'A name that opens like a formula is neutralised.' );
		self::assertStringEndsWith( ';1;0;1;1;0;1;0;;;;;0;', $lines[4], 'A mean or a rate that measured nothing is an empty cell.' );

		$by_day = explode( "\n", trim( substr( $this->csv(), 3 ) ) );
		self::assertSame( 'Day;Location;Issued;Served;Absent;Returned;Carried;Reclassified;Unattended;"Mean wait (seconds)";"Median wait (seconds)";"Wait p90 (seconds)";"Mean service (seconds)";"Within target (%)";"Absent rate (%)"', $by_day[0] );
		self::assertSame( '2026-11-02;Reception;5;3;1;0;0;0;1;220;;;130;0;33', $by_day[1] );

		$by_service = explode( "\n", trim( substr( $this->csv( array( 'group' => Report::GROUP_SERVICE ) ), 3 ) ) );
		self::assertSame( 'Location;Service;Issued;Served;Absent;Returned;Carried;Reclassified;Unattended;"Mean wait (seconds)";"Median wait (seconds)";"Wait p90 (seconds)";"Mean service (seconds)";"Within target (%)";"Absent rate (%)"', $by_service[0] );
	}

	public function test_a_cell_and_a_duration(): void {
		foreach ( array( '=1+1', '+1', '-1', '@SUM(A1)', "\tx", "\rx" ) as $risky ) {
			self::assertSame( "'" . $risky, ReportsPage::cell( $risky ) );
		}
		foreach ( array( '', 'Reception', '2026-11-02', '12' ) as $plain ) {
			self::assertSame( $plain, ReportsPage::cell( $plain ) );
		}
		self::assertSame( '—', ReportsPage::duration( null ) );
		self::assertSame( '0:59', ReportsPage::duration( 59 ) );
		self::assertSame( '2:05', ReportsPage::duration( 125 ) );
		self::assertSame( '1:02:05', ReportsPage::duration( 3725 ) );
		self::assertSame( '2026-11-02', ReportsPage::day( '2026-11-02' ) );
		self::assertSame( 'nope', ReportsPage::day( 'nope' ) );
	}

	public function test_the_download_address_carries_the_filter_and_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$filter = $this->filter( array( 'service' => $this->records ) );
		$url    = ReportsPage::csvUrl( $filter );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		self::assertSame( ReportsPage::CSV_ACTION, $query['action'] );
		self::assertSame( '2026-11-01', $query['from'] );
		self::assertSame( (string) $this->records, $query['service'] );
		self::assertSame( 1, wp_verify_nonce( $query['_wpnonce'], ReportsPage::CSV_ACTION ) );
		self::assertSame( 'waitcast-report-2026-11-01-2026-11-30.csv', ReportsPage::filename( $filter ) );
	}

	public function test_a_manager_reads_reports_and_an_operator_or_an_editor_does_not(): void {
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ), ReportsPage::CAPABILITY ) );
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => 'administrator' ) ), ReportsPage::CAPABILITY ) );
		foreach ( array( Roles::OPERATOR, 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( array( 'render', 'download' ) as $method ) {
				try {
					ReportsPage::$method();
					self::fail( "{$method} ran for {$role}" );
				} catch ( \WPDieException $e ) {
					self::assertStringContainsString( 'permission', $e->getMessage() );
				}
			}
		}
	}

	public function test_the_download_refuses_a_request_without_its_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$this->expectException( \WPDieException::class );
		ReportsPage::download();
	}

	public function test_the_screen_prints_the_rows_the_totals_and_escapes_names(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$this->fixtures();
		global $wpdb;
		// Past the model, which strips tags: the screen escapes whatever is stored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a fixture written past the model on purpose.
		$wpdb->update( Schema::table( Schema::LOCATIONS ), array( 'name' => '<b>Reception</b>' ), array( 'id' => $this->location ) );
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => Menu::REPORTS,
			'from'  => '2026-11-01',
			'to'    => '2026-11-30',
			'group' => Report::GROUP_SERVICE,
		);
		ob_start();
		ReportsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		self::assertStringContainsString( '&lt;b&gt;Reception&lt;/b&gt;', $html );
		self::assertStringNotContainsString( '<b>Reception</b>', $html );
		self::assertStringContainsString( '<td>Enrolment</td>', $html );
		self::assertMatchesRegularExpression( '/<option value="service"\s+selected=\'selected\'>/', $html );
		self::assertStringContainsString( '<td class="wc-reports-number">4:00</td>', $html, 'Enrolment\'s mean wait, 720 / 3.' );
		self::assertStringContainsString( '<td class="wc-reports-number">3:15</td>', $html, 'The total mean wait, 780 / 4.' );
		self::assertStringContainsString( 'colspan="2"', $html );
		self::assertStringContainsString( 'action=' . ReportsPage::CSV_ACTION, $html );
		self::assertStringNotContainsString( 'No figures for this period.', $html );
	}

	public function test_the_screen_says_so_when_the_period_has_no_figures(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		ob_start();
		ReportsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'No figures for this period.', $html );
		self::assertStringNotContainsString( '<table', $html );
	}

	/**
	 * Write one row of a figures table, as the daily job would.
	 *
	 * @param string               $table  One of the Schema stats tables.
	 * @param array<string, mixed> $values The row.
	 */
	private function row( string $table, array $values ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
		$wpdb->insert( Schema::table( $table ), $values + array( 'location_id' => $this->location ) );
	}

	/**
	 * The band columns of a consolidated row, counted by the current version.
	 *
	 * @param array<int, int> $counts Band => count.
	 * @return array<string, int>
	 */
	private function bands( array $counts ): array {
		$bands = array( WaitHistogram::VERSION_COLUMN => WaitHistogram::VERSION );
		foreach ( $counts as $band => $count ) {
			$bands[ WaitHistogram::columns()[ $band ] ] = $count;
		}
		return $bands;
	}

	public function test_the_median_and_the_p90_are_read_off_the_bands_summed_over_the_group(): void {
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 10, 'wait_seconds' => 3000, 'wait_count' => 10 ) + $this->bands( array( 8, 2 ) ) );
		$this->stat( '2026-11-03', $this->enrolment, array( 'issued' => 10, 'wait_seconds' => 12000, 'wait_count' => 10 ) + $this->bands( array( 1 => 2, 2 => 4, 3 => 4 ) ) );
		$this->stat( '2026-11-03', $this->records, array( 'issued' => 1 ) );

		$days = Report::rows( $this->filter() );
		self::assertSame( array( 188, 450 ), array( $days[0]['wait_median'], $days[0]['wait_p90'] ), 'Monday: the 5th of ten is 5/8 into the first band, the 9th half into the second.' );
		self::assertSame( 1050, Report::rows( $this->filter( array( 'group' => Report::GROUP_SERVICE ) ) )[0]['wait_p90'], 'Over both days the bands add up before the percentile is read.' );
		self::assertSame( 1050, Report::totals( $this->filter() )['wait_p90'], 'A service that called nobody leaves the totals alone.' );
		self::assertSame( array( null, null ), array( Report::rows( $this->filter( array( 'group' => Report::GROUP_BOTH ) ) )[2]['wait_median'], Report::totals( $this->filter( array( 'service' => $this->records ) ) )['wait_p90'] ), 'Nothing called, nothing to read.' );
	}

	public function test_a_day_that_called_a_ticket_without_the_bands_leaves_the_period_with_the_mean_alone(): void {
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 2, 'wait_seconds' => 600, 'wait_count' => 2 ) );
		$this->stat( '2026-11-03', $this->enrolment, array( 'issued' => 2, 'wait_seconds' => 200, 'wait_count' => 2 ) + $this->bands( array( 2 ) ) );

		$totals = Report::totals( $this->filter() );
		self::assertSame( 200, $totals['wait'] );
		self::assertSame( array( null, null ), array( $totals['wait_median'], $totals['wait_p90'] ), 'The first day was counted before the bands: no percentile over a period that includes it.' );
		self::assertSame( 150, Report::rows( $this->filter() )[1]['wait_median'], 'The second day alone still has its own.' );

		$this->stat( '2026-11-04', $this->enrolment, array( 'issued' => 1, 'wait_count' => 1, WaitHistogram::VERSION_COLUMN => WaitHistogram::VERSION + 1, 'wait_h0' => 1 ) );
		self::assertNull( Report::totals( $this->filter( array( 'from' => '2026-11-03' ) ) )['wait_p90'], 'Bands of another version are never summed with these.' );
	}

	public function test_the_daily_table_and_the_csv_carry_the_median_and_the_p90(): void {
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 10, 'wait_seconds' => 3000, 'wait_count' => 10 ) + $this->bands( array( 8, 2 ) ) );
		$table = ReportsPage::table( $this->filter() );
		$heads = array_column( $table['head'], 0 );
		$at    = array_search( 'Median wait', $heads, true );
		self::assertIsInt( $at );
		self::assertSame( 'Wait p90', $heads[ $at + 1 ] );
		self::assertSame( array( '3:08', '7:30' ), array( ReportsPage::screenCell( $table['rows'][0][ $at ] ), ReportsPage::screenCell( $table['rows'][0][ $at + 1 ] ) ) );
		self::assertSame( array( '188', '450' ), array( ReportsPage::csvCell( $table['total'][ $at - 2 ] ), ReportsPage::csvCell( $table['total'][ $at - 1 ] ) ), 'The total row starts at the figures, after the day and the location.' );
	}

	public function test_the_daily_rows_carry_the_share_within_target_and_the_absent_rate(): void {
		$this->stat( '2026-11-02', $this->enrolment, array( 'issued' => 4, 'absent' => 1, 'wait_count' => 3, 'within_target' => 3 ) );
		$row = Report::rows( $this->filter() )[0];
		self::assertSame( 0.75, $row['within'], 'Over the tickets issued, so one never called counts against it.' );
		self::assertSame( 1 / 3, $row['absent_rate'], 'Over the tickets called.' );
		self::assertNull( Report::totals( $this->filter( array( 'from' => '2025-01-01', 'to' => '2025-01-02' ) ) )['within'] );
		self::assertSame( '75%', ReportsPage::screenCell( array( ReportsPage::SHARE, 0.75 ) ) );
		self::assertSame( '—', ReportsPage::screenCell( array( ReportsPage::SHARE, null ) ) );
		self::assertSame( '33', ReportsPage::csvCell( array( ReportsPage::SHARE, 1 / 3 ) ) );
	}

	public function test_by_hour_sums_the_days_and_the_services_of_each_hour(): void {
		$this->row( Schema::HOURLY_STATS, array( 'day' => '2026-11-02', 'service_id' => $this->enrolment, 'hour' => 9, 'issued' => 4, 'served' => 3, 'absent' => 1, 'wait_seconds' => 400, 'wait_count' => 4, 'within_target' => 2 ) );
		$this->row( Schema::HOURLY_STATS, array( 'day' => '2026-11-03', 'service_id' => $this->records, 'hour' => 9, 'issued' => 2, 'served' => 2, 'wait_seconds' => 200, 'wait_count' => 2, 'within_target' => 2 ) );
		$this->row( Schema::HOURLY_STATS, array( 'day' => '2026-11-03', 'service_id' => $this->records, 'hour' => 14, 'issued' => 1 ) );
		$this->row( Schema::HOURLY_STATS, array( 'day' => '2026-10-31', 'service_id' => $this->records, 'hour' => 8, 'issued' => 9 ) );

		$hours = Report::hours( $this->filter() );
		self::assertSame( array( 9, 14 ), array_column( $hours, 'hour' ), 'Only the period, by hour.' );
		self::assertSame( array( 6, 5, 1, 600, 6, 4 ), array( $hours[0]['issued'], $hours[0]['served'], $hours[0]['absent'], $hours[0]['wait_seconds'], $hours[0]['wait_count'], $hours[0]['within_target'] ) );
		self::assertSame( 4, Report::hours( $this->filter( array( 'service' => $this->enrolment ) ) )[0]['issued'] );

		$lines = explode( "\n", trim( substr( $this->csv( array( 'group' => Report::GROUP_HOUR ) ), 3 ) ) );
		self::assertSame( '"Hour of issue";Issued;Served;Absent;Returned;Carried;"Mean wait (seconds)";"Within target (%)";"Absent rate (%)"', $lines[0] );
		self::assertSame( '09:00–09:59;6;5;1;0;0;100;67;17', $lines[1] );
		self::assertSame( '14:00–14:59;1;0;0;0;0;;0;', $lines[2] );
	}

	public function test_forwards_by_reason_sum_the_days_under_the_latest_name_and_a_service_narrows_either_way(): void {
		$this->row( Schema::FORWARD_STATS, array( 'day' => '2026-11-02', 'from_service_id' => $this->enrolment, 'service_id' => $this->records, 'reason' => 'doc', 'reason_label' => 'Missing document', 'forwards' => 3 ) );
		$this->row( Schema::FORWARD_STATS, array( 'day' => '2026-11-05', 'from_service_id' => $this->enrolment, 'service_id' => $this->records, 'reason' => 'doc', 'reason_label' => 'Missing ID', 'forwards' => 2 ) );
		$this->row( Schema::FORWARD_STATS, array( 'day' => '2026-11-05', 'from_service_id' => $this->enrolment, 'service_id' => $this->records, 'reason' => '', 'forwards' => 1 ) );
		$this->row( Schema::FORWARD_STATS, array( 'day' => '2026-11-06', 'from_service_id' => $this->records, 'service_id' => 999999, 'reason' => 'sign', 'reason_label' => 'Signature', 'forwards' => 4 ) );
		$this->row( Schema::FORWARD_STATS, array( 'day' => '2026-12-01', 'from_service_id' => $this->enrolment, 'service_id' => $this->records, 'reason' => 'doc', 'reason_label' => 'Later', 'forwards' => 9 ) );

		$rows = Report::forwards( $this->filter() );
		self::assertSame(
			array( array( '', 1 ), array( 'Missing ID', 5 ), array( 'Signature', 4 ) ),
			array_map( static fn( array $row ): array => array( $row['reason_label'], $row['forwards'] ), $rows ),
			'Summed over the period, under the name of its last day there; a day outside the period does not count.'
		);
		self::assertSame( array( 'Enrolment', 'Records' ), array( $rows[1]['from_service'], $rows[1]['service'] ) );
		self::assertCount( 3, Report::forwards( $this->filter( array( 'service' => $this->records ) ) ), 'Records left or reached in every row.' );
		self::assertCount( 2, Report::forwards( $this->filter( array( 'service' => $this->enrolment ) ) ) );

		$table = ReportsPage::table( $this->filter( array( 'group' => Report::GROUP_FORWARDS ) ) );
		self::assertSame( array( 'Location', 'From', 'To', 'Reason', 'Forwards' ), array_column( $table['head'], 0 ) );
		self::assertSame( 'No reason given', ReportsPage::screenCell( $table['rows'][0][3] ) );
		self::assertSame( 'Deleted (#999999)', ReportsPage::screenCell( $table['rows'][2][2] ) );
		self::assertSame( array( array( ReportsPage::COUNT, 10 ) ), $table['total'] );
	}

	public function test_by_operator_lists_the_calls_and_the_pauses_and_names_a_removed_account(): void {
		$ana = self::factory()->user->create( array( 'display_name' => 'Ana Lima' ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => $ana, 'desk_id' => 3, 'service_id' => $this->enrolment, 'called' => 4, 'served' => 3, 'absent' => 1, 'service_seconds' => 900, 'service_count' => 3 ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-03', 'user_id' => $ana, 'desk_id' => 4, 'service_id' => $this->records, 'called' => 1, 'served' => 1, 'service_seconds' => 100, 'service_count' => 1 ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => '2026-11-02', 'user_id' => $ana, 'desk_id' => 3, 'reason' => 'break', 'reason_label' => 'Break', 'pauses' => 2, 'seconds' => 600 ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => '2026-11-03', 'user_id' => 999999, 'desk_id' => 3, 'reason' => 'lunch', 'reason_label' => 'Lunch', 'pauses' => 1, 'seconds' => 3600 ) );

		$rows = Report::operators( $this->filter() );
		self::assertSame( array( $ana, 999999 ), array_column( $rows, 'user_id' ), 'An operator who only paused is listed too.' );
		self::assertSame( array( 5, 4, 1, 1000, 4, 2, 600 ), array( $rows[0]['called'], $rows[0]['served'], $rows[0]['absent'], $rows[0]['service_seconds'], $rows[0]['service_count'], $rows[0]['pauses'], $rows[0]['pause_seconds'] ) );
		self::assertSame( 4, Report::operators( $this->filter( array( 'service' => $this->enrolment ) ) )[0]['called'] );
		self::assertSame( 2, Report::operators( $this->filter( array( 'service' => $this->enrolment ) ) )[0]['pauses'], 'A pause belongs to no service.' );
		self::assertSame( 'Removed operator (#999999)', ReportsPage::operator( 999999 ) );

		$lines = explode( "\n", trim( substr( $this->csv( array( 'group' => Report::GROUP_OPERATOR ) ), 3 ) ) );
		self::assertSame( 'Operator;Called;Served;Absent;"Mean service (seconds)";"Absent rate (%)";Pauses;"Time paused (seconds)"', $lines[0] );
		self::assertSame( '"Ana Lima";5;4;1;250;20;2;600', $lines[1] );
		self::assertSame( '"Removed operator (#999999)";0;0;0;;;1;3600', $lines[2] );
	}

	public function test_by_desk_names_the_desk_and_the_calls_without_one(): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( Schema::DESKS ),
			array(
				'id'          => 3,
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => 7, 'desk_id' => 3, 'service_id' => $this->enrolment, 'called' => 2, 'served' => 2, 'service_seconds' => 200, 'service_count' => 2 ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => 8, 'desk_id' => 3, 'service_id' => $this->enrolment, 'called' => 1, 'absent' => 1 ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => 8, 'desk_id' => 0, 'service_id' => $this->enrolment, 'called' => 1, 'absent' => 1 ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => 8, 'desk_id' => 77, 'service_id' => $this->enrolment, 'called' => 1, 'served' => 1 ) );

		$rows = Report::desks( $this->filter() );
		self::assertSame( array( 0, 3, 77 ), array_column( $rows, 'desk_id' ) );
		self::assertSame( array( 3, 2, 1 ), array( $rows[1]['called'], $rows[1]['served'], $rows[1]['absent'] ) );

		$lines = explode( "\n", trim( substr( $this->csv( array( 'group' => Report::GROUP_DESK ) ), 3 ) ) );
		self::assertSame( 'Location;Desk;Called;Served;Absent;"Mean service (seconds)";"Absent rate (%)"', $lines[0] );
		self::assertSame( 'Reception;"No desk";1;0;1;;100', $lines[1] );
		self::assertSame( 'Reception;"Desk 1";3;2;1;100;33', $lines[2] );
		self::assertSame( 'Reception;"Deleted (#77)";1;1;0;;0', $lines[3] );
	}

	public function test_pauses_by_reason_take_the_latest_name_in_the_period(): void {
		$ana = self::factory()->user->create( array( 'display_name' => 'Ana Lima' ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => '2026-11-02', 'user_id' => $ana, 'desk_id' => 3, 'reason' => 'break', 'reason_label' => 'Break', 'pauses' => 2, 'seconds' => 600 ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => '2026-11-05', 'user_id' => $ana, 'desk_id' => 4, 'reason' => 'break', 'reason_label' => 'Coffee', 'pauses' => 1, 'seconds' => 300 ) );
		$this->row( Schema::PAUSE_STATS, array( 'day' => '2026-12-01', 'user_id' => $ana, 'desk_id' => 4, 'reason' => 'break', 'reason_label' => 'Later', 'pauses' => 1, 'seconds' => 300 ) );

		$rows = Report::pauses( $this->filter() );
		self::assertCount( 1, $rows );
		self::assertSame( array( 'Coffee', 3, 900 ), array( $rows[0]['reason_label'], $rows[0]['pauses'], $rows[0]['seconds'] ) );

		$lines = explode( "\n", trim( substr( $this->csv( array( 'group' => Report::GROUP_PAUSES ) ), 3 ) ) );
		self::assertSame( 'Operator;Reason;Pauses;"Time paused (seconds)";"Mean pause (seconds)"', $lines[0] );
		self::assertSame( '"Ana Lima";Coffee;3;900;300', $lines[1] );
	}

	public function test_each_grouping_prints_its_table_with_the_total(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$ana = self::factory()->user->create( array( 'display_name' => 'Ana Lima' ) );
		$this->row( Schema::OPERATOR_STATS, array( 'day' => '2026-11-02', 'user_id' => $ana, 'desk_id' => 3, 'service_id' => $this->enrolment, 'called' => 4, 'served' => 3, 'absent' => 1, 'service_seconds' => 900, 'service_count' => 3 ) );
		$_GET = array(
			'from'  => '2026-11-01',
			'to'    => '2026-11-30',
			'group' => Report::GROUP_OPERATOR,
		);
		ob_start();
		ReportsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		self::assertStringContainsString( '<td>Ana Lima</td>', $html );
		self::assertStringContainsString( '<td class="wc-reports-number">5:00</td>', $html, 'The mean service, 900 / 3.' );
		self::assertStringContainsString( '<td class="wc-reports-number">25%</td>', $html );
		self::assertStringContainsString( '<th scope="row" colspan="1">', $html );
		foreach ( Report::GROUPS as $group ) {
			self::assertStringContainsString( 'value="' . $group . '"', $html );
		}
	}
}
