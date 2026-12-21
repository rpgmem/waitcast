<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Content\Kinds;
use WaitCast\Database\Schema;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Reports\Plays;
use WaitCast\Reports\Report;
use WP_UnitTestCase;

/**
 * What the panels showed, on the Reports screen and in its CSV (#649):
 * per item and per item and panel, closed days only, with a kind that
 * counts by time and a notice that counts nothing but its times.
 *
 * @covers \WaitCast\Reports\Report
 * @covers \WaitCast\Admin\ReportsPage
 * @covers \WaitCast\Content\Kinds
 */
final class PlaysReportTest extends WP_UnitTestCase {

	/**
	 * 2026-12-07 10:00 UTC, 07:00 in São Paulo.
	 */
	private const NOW = 1796637600;

	private const NOTICE = '0123456789abcdef';

	private int $location;

	private int $other;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Library' ) );
	}

	/**
	 * A panel of a location.
	 *
	 * @param string $label    Its label.
	 * @param int    $location Its location.
	 */
	private function panel( string $label, int $location ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture in the plugin's own table.
		$wpdb->insert(
			Schema::table( Schema::DEVICES ),
			array(
				'kind'        => Devices::KIND_PANEL,
				'location_id' => $location,
				'label'       => $label,
				'token_hash'  => hash( 'sha256', $label . wp_generate_password( 12, false ) ),
				'rotated_at'  => time(),
				'paired_at'   => time(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * A stored row of what a panel showed.
	 *
	 * @param array<string, mixed> $over Fields to change.
	 */
	private function play( array $over ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture in the plugin's own table.
		$wpdb->insert(
			Schema::table( Schema::PLAYS ),
			array_merge(
				array(
					'day'         => '2026-12-05',
					'device_id'   => 1,
					'kind'        => ContentItems::KIND_VIDEO,
					'ref'         => '12',
					'location_id' => $this->location,
					'title'       => 'Vaccination',
					'plays'       => 10,
					'seconds'     => 300,
					'first_at'    => self::NOW - 2 * DAY_IN_SECONDS,
					'last_at'     => self::NOW - 2 * DAY_IN_SECONDS + 3600,
				),
				$over
			)
		);
	}

	/**
	 * A filter over the week before NOW, of a grouping.
	 *
	 * @param string $group    One of Report::PLAY_GROUPS.
	 * @param int    $location A location, 0 for all.
	 * @return array{from: string, to: string, location: int, service: int, group: string}
	 */
	private function week( string $group, int $location = 0 ): array {
		return Report::filter(
			array(
				'from'     => '2026-12-01',
				'to'       => '2026-12-07',
				'location' => $location,
				'service'  => 99,
				'group'    => $group,
			),
			self::NOW
		);
	}

	public function test_per_item_sums_the_days_and_the_panels_and_never_reads_today(): void {
		$this->play( array() );
		$this->play( array( 'device_id' => 2, 'plays' => 4, 'seconds' => 120, 'first_at' => self::NOW - 2 * DAY_IN_SECONDS - 60 ) );
		$this->play( array( 'day' => '2026-12-06', 'title' => 'Vaccination 2027', 'plays' => 5, 'seconds' => 150, 'first_at' => self::NOW - DAY_IN_SECONDS, 'last_at' => self::NOW - DAY_IN_SECONDS + 7200 ) );
		$this->play( array( 'day' => '2026-12-07', 'plays' => 99, 'seconds' => 999, 'last_at' => self::NOW ) );

		$rows = Report::plays( $this->week( Report::GROUP_PLAYS ), false, self::NOW );
		self::assertCount( 1, $rows );
		self::assertSame( 19, $rows[0]['plays'], 'Three rows of closed days; today is left out.' );
		self::assertSame( 570, $rows[0]['seconds'] );
		self::assertSame( 2, $rows[0]['panels'] );
		self::assertSame( self::NOW - 2 * DAY_IN_SECONDS - 60, $rows[0]['first_at'] );
		self::assertSame( self::NOW - DAY_IN_SECONDS + 7200, $rows[0]['last_at'] );
		self::assertSame( 'Vaccination 2027', $rows[0]['title'], 'The newest title names the item.' );
	}

	public function test_a_location_narrows_the_plays_and_a_service_does_not(): void {
		$this->play( array() );
		$this->play( array( 'device_id' => 2, 'location_id' => $this->other, 'plays' => 4 ) );

		self::assertSame( 14, Report::plays( $this->week( Report::GROUP_PLAYS ), false, self::NOW )[0]['plays'], 'The service filter is ignored.' );
		self::assertSame( 4, Report::plays( $this->week( Report::GROUP_PLAYS, $this->other ), false, self::NOW )[0]['plays'] );
	}

	public function test_per_panel_names_each_panel_its_location_and_a_removed_one(): void {
		$tv = $this->panel( 'TV Reception', $this->location );
		$this->play( array( 'device_id' => $tv ) );
		$this->play( array( 'device_id' => $tv, 'day' => '2026-12-06', 'location_id' => $this->other, 'plays' => 2 ) );
		// A panel paired after it and removed since: its id is past $tv on
		// any database, and no device row has it any more (#697).
		$removed = $this->panel( 'Removed', $this->location );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture in the plugin's own table.
		$wpdb->delete( Schema::table( Schema::DEVICES ), array( 'id' => $removed ) );
		self::assertNull( Devices::find( $removed ) );
		$this->play( array( 'device_id' => $removed, 'plays' => 3 ) );

		$rows = Report::plays( $this->week( Report::GROUP_PANELS ), true, self::NOW );
		self::assertCount( 2, $rows );
		self::assertSame( array( $tv, $removed ), array_column( $rows, 'device_id' ) );
		self::assertSame( 12, $rows[0]['plays'] );
		self::assertSame( 'TV Reception', $rows[0]['device'] );
		self::assertTrue( $rows[0]['paired'] );
		self::assertSame( $this->other, $rows[0]['location_id'], 'A panel moved during the period reads under its latest location.' );
		self::assertSame( 'Library', $rows[0]['location'] );
		self::assertFalse( $rows[1]['paired'] );

		self::assertSame( 'TV Reception', ReportsPage::panel( 'TV Reception', $tv, true ) );
		self::assertSame( 'Panel #7', ReportsPage::panel( '', 7, true ) );
		self::assertSame( 'Removed panel (#' . $removed . ')', ReportsPage::panel( '', $removed, false ) );
	}

	public function test_the_table_leaves_out_what_a_kind_does_not_count(): void {
		$today = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$this->play( array( 'day' => $today, 'first_at' => 1000, 'last_at' => 2000 ) );
		$this->play( array( 'day' => $today, 'kind' => ContentItems::KIND_TICKER, 'ref' => '8', 'title' => '', 'plays' => 0, 'seconds' => 1800, 'first_at' => 500, 'last_at' => 2500 ) );
		$this->play( array( 'day' => $today, 'device_id' => 2, 'kind' => Plays::KIND_EMERGENCY, 'ref' => self::NOTICE, 'title' => 'Evacuation drill', 'plays' => 1, 'seconds' => 60, 'first_at' => 1500, 'last_at' => 1600 ) );
		$filter = Report::filter(
			array(
				'from'  => $today,
				'to'    => $today,
				'group' => Report::GROUP_PLAYS,
			),
			time()
		);

		$table = ReportsPage::table( $filter );
		self::assertSame( array( 'Content', 'Type', 'Panels', 'Plays', 'Time on screen', 'First shown', 'Last shown' ), array_column( $table['head'], 0 ) );
		self::assertSame( array( 'Evacuation drill', 'Headlines ticker #8', 'Vaccination' ), array_column( array_column( $table['rows'], 0 ), 1 ), 'In order of the name printed.' );
		$rows = array();
		foreach ( $table['rows'] as $row ) {
			$rows[ $row[1][1] ] = array_column( $row, 1 );
		}
		self::assertSame( array( 'Evacuation drill', 'Emergency notice', 1, null, null, 1500, 1600 ), $rows['Emergency notice'], 'A notice has only its times.' );
		self::assertSame( array( 'Headlines ticker #8', 'Headlines ticker', 1, null, 1800, 500, 2500 ), $rows['Headlines ticker'], 'A ticker counts time alone and is named by its kind and id.' );
		self::assertSame( array( 'Vaccination', 'Video', 1, 10, 300, 1000, 2000 ), $rows['Video'] );
		self::assertSame( array( 2, 10, 2100, 500, 2500 ), array_column( $table['total'], 1 ), 'Two panels showed something; the notice adds no plays nor time.' );

		$panels = ReportsPage::table( array_merge( $filter, array( 'group' => Report::GROUP_PANELS ) ) );
		self::assertSame( array( 'Content', 'Type', 'Panel', 'Location', 'Plays', 'Time on screen', 'First shown', 'Last shown' ), array_column( $panels['head'], 0 ) );
		self::assertCount( 4, $panels['total'], 'The total spans the four text columns.' );

		$out = fopen( 'php://memory', 'w+' );
		self::assertIsResource( $out );
		ReportsPage::csv( $out, $filter );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out );
		$lines = array_map( static fn( string $line ): array => str_getcsv( $line, ';', '"', '' ), explode( "\n", trim( $csv ) ) );
		$found = array_values( array_filter( $lines, static fn( array $line ): bool => 'Evacuation drill' === $line[0] ) );
		self::assertSame( array( 'Evacuation drill', 'Emergency notice', '1', '', '', wp_date( 'Y-m-d H:i:s', 1500 ), wp_date( 'Y-m-d H:i:s', 1600 ) ), $found[0] ?? null, 'What was not measured is an empty cell; an instant is the site\'s date and time.' );
		self::assertStringContainsString( 'Time on screen (seconds)', $csv );
	}

	public function test_a_cell_of_a_play(): void {
		self::assertSame( '—', ReportsPage::screenCell( array( ReportsPage::COUNT, null ) ) );
		self::assertSame( '—', ReportsPage::screenCell( array( ReportsPage::INSTANT, null ) ) );
		self::assertSame( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1500 ), ReportsPage::screenCell( array( ReportsPage::INSTANT, 1500 ) ) );
		self::assertSame( '', ReportsPage::csvCell( array( ReportsPage::COUNT, null ) ) );
		self::assertFalse( ReportsPage::numeric( ReportsPage::INSTANT ), 'A date reads from the left, as text does.' );
		self::assertSame( 'Posts #7', ReportsPage::playTitle( array( 'kind' => ContentItems::KIND_POST, 'ref' => '7:70', 'title' => '' ) ) );
		self::assertSame( 'Panel message', ReportsPage::kindTitle( Plays::KIND_MESSAGE ) );
		self::assertSame( 'gone', ReportsPage::kindTitle( 'gone' ) );
	}

	public function test_every_kind_has_a_title_in_the_order_the_screens_offer_them(): void {
		$titles = Kinds::titles();
		self::assertSame( Kinds::names(), array_keys( $titles ) );
		self::assertNotContains( '', $titles, 'A new kind names itself here.' );
		self::assertSame( Report::PLAY_GROUPS, array_values( array_intersect( Report::GROUPS, Report::PLAY_GROUPS ) ) );
	}
	/**
	 * The screen shows a page of rows, the total over all of them; a page out
	 * of range shows the nearest one.
	 */
	public function test_the_screen_shows_a_page_of_rows_and_the_total_of_all(): void {
		self::assertSame( 15, ReportsPage::PER_PAGE );
		$rows  = array_map( static fn( int $n ): array => array( array( ReportsPage::COUNT, $n ) ), range( 1, 31 ) );
		$table = array(
			'head'  => array( array( 'Plays', 'Plays', ReportsPage::COUNT ) ),
			'rows'  => $rows,
			'total' => array( array( ReportsPage::COUNT, 496 ) ),
		);

		$first = ReportsPage::page( $table, 1 );
		self::assertSame( 3, $first['pages'] );
		self::assertSame( 1, $first['page'] );
		self::assertSame( array_slice( $rows, 0, 15 ), $first['table']['rows'] );
		self::assertSame( $table['total'], $first['table']['total'] );

		$second = ReportsPage::page( $table, 2 );
		self::assertSame( array( array( ReportsPage::COUNT, 16 ) ), $second['table']['rows'][0] );

		$last = ReportsPage::page( $table, 99 );
		self::assertSame( 3, $last['page'] );
		self::assertSame( array( array( array( ReportsPage::COUNT, 31 ) ) ), $last['table']['rows'] );

		self::assertSame( 1, ReportsPage::page( $table, 0 )['page'] );
		$exact = ReportsPage::page( array_merge( $table, array( 'rows' => array_slice( $rows, 0, 15 ) ) ), 1 );
		self::assertSame( 1, $exact['pages'] );
		self::assertSame( 1, ReportsPage::page( array_merge( $table, array( 'rows' => array() ) ), 1 )['pages'] );
	}
	/**
	 * The screen reads the page from `paged` and posts it back with the filter.
	 */
	public function test_the_screen_turns_the_page_with_the_filter(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( range( 1, 17 ) as $n ) {
			$this->play(
				array(
					'ref'   => (string) $n,
					'title' => sprintf( 'Item %02d', $n ),
				)
			);
		}
		$_GET = array(
			'page'    => Menu::SLUG,
			'section' => Menu::REPORTS,
			'from'    => '2026-12-01',
			'to'      => '2026-12-07',
			'group'   => Report::GROUP_PLAYS,
			'paged'   => '2',
		);
		ob_start();
		ReportsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		self::assertStringContainsString( 'Page 2 of 2', $html );
		self::assertStringContainsString( '<td>Item 16</td>', $html );
		self::assertStringContainsString( '<td>Item 17</td>', $html );
		self::assertStringNotContainsString( '<td>Item 15</td>', $html );
		self::assertStringContainsString( '<td class="wc-reports-number">170</td>', $html, 'The total covers every page.' );
		self::assertMatchesRegularExpression( '/name="paged" value="1"\s*>/', $html, 'Previous is enabled.' );
		self::assertMatchesRegularExpression( '/name="paged" value="3"\s+disabled/', $html, 'Next is disabled on the last page.' );
		self::assertStringContainsString( '<input type="hidden" name="group" value="' . Report::GROUP_PLAYS . '">', $html );
		self::assertStringContainsString( '<input type="hidden" name="from" value="2026-12-01">', $html );
	}
}
