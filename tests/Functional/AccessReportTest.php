<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use DateTimeImmutable;
use WaitCast\Access\Capture;
use WaitCast\Access\EntryReport;
use WaitCast\Access\Identity;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Admin\AccessPage;
use WaitCast\Database\Schema;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * The access report (#380): entries and people per station and day on the
 * site's calendar, read live, naming nobody; its CSV neutralises a cell a
 * spreadsheet would run and is written to Free Form Certificate's log.
 *
 * @covers \WaitCast\Access\EntryReport
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Admin\AccessPage
 */
final class AccessReportTest extends WP_UnitTestCase {

	private int $location;

	private int $issuer;

	/**
	 * What Free Form Certificate's log received.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$this->logged = array();
		add_action(
			'ffc_log_external_activity',
			function ( ...$args ): void {
				$this->logged[] = $args;
			},
			10,
			4
		);
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$this->issuer   = $this->issuer( '=SUM(1)' );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		unset( $_GET['report_from'], $_GET['report_to'], $_GET['report_location'] );
		parent::tear_down();
	}

	public function test_the_filter_defaults_orders_and_caps_the_period(): void {
		$now = $this->moment( '2026-12-13 10:00' );
		self::assertSame(
			array(
				'from'     => '2026-11-14',
				'to'       => '2026-12-13',
				'location' => 0,
			),
			EntryReport::filter( array(), $now ),
			'thirty days ending today'
		);
		$swapped = EntryReport::filter(
			array(
				'from'     => '2026-12-10',
				'to'       => '2026-12-01',
				'location' => '7',
			),
			$now
		);
		self::assertSame( array( '2026-12-01', '2026-12-10', 7 ), array( $swapped['from'], $swapped['to'], $swapped['location'] ) );
		$long = EntryReport::filter(
			array(
				'from' => '2020-01-01',
				'to'   => '2026-12-31',
			),
			$now
		);
		self::assertSame( '2025-12-31', $long['from'], 'cut to the longest period a record is kept' );
		self::assertSame( '2026-12-13', EntryReport::filter( array( 'to' => '2026-02-30' ), $now )['to'], 'an impossible date takes its default' );
	}

	public function test_rows_count_entries_and_people_per_station_and_site_day(): void {
		$other = $this->issuer( 'Gate' );
		$this->entry( 1, $this->issuer, '2026-12-01 00:10' );
		$this->entry( 1, $this->issuer, '2026-12-01 23:50' );
		$this->entry( 2, $this->issuer, '2026-12-01 12:00' );
		$this->entry( 3, $other, '2026-12-01 09:00' );
		// 01:30 UTC on the 2nd is still the 1st in São Paulo.
		$this->entry( 4, $other, '2026-12-01 22:30' );
		$this->entry( 2, $this->issuer, '2026-12-02 08:00' );
		$this->entry( 5, $this->issuer, '2026-11-30 23:59' );

		$rows = EntryReport::rows(
			array(
				'from'     => '2026-12-01',
				'to'       => '2026-12-02',
				'location' => 0,
			)
		);
		self::assertSame(
			array(
				array( '2026-12-01', $this->issuer, 3, 2 ),
				array( '2026-12-01', $other, 2, 2 ),
				array( '2026-12-02', $this->issuer, 1, 1 ),
			),
			array_map( static fn( array $row ): array => array( $row['day'], $row['issuer_id'], $row['entries'], $row['visitors'] ), $rows )
		);
		self::assertSame( 'Front desk', $rows[0]['location'] );
		self::assertSame( 'Gate', $rows[1]['station'] );

		self::assertSame(
			array(),
			EntryReport::rows(
				array(
					'from'     => '2026-12-01',
					'to'       => '2026-12-02',
					'location' => $this->location + 1,
				)
			),
			'another location counts nothing'
		);

		Devices::delete( $other );
		$gone = EntryReport::rows(
			array(
				'from'     => '2026-12-01',
				'to'       => '2026-12-01',
				'location' => $this->location,
			)
		);
		self::assertStringContainsString( (string) $other, $gone[1]['station'], 'a deleted station is named by its id' );
	}

	public function test_the_csv_names_nobody_neutralises_formulas_and_is_logged(): void {
		$this->entry( 1, $this->issuer, '2026-12-01 10:00' );
		$filter = array(
			'from'     => '2026-12-01',
			'to'       => '2026-12-01',
			'location' => 0,
		);
		$out = fopen( 'php://memory', 'w+' );
		self::assertIsResource( $out );
		self::assertSame( 1, EntryReport::csv( $out, $filter ) );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		self::assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		self::assertStringContainsString( "2026-12-01;\"Front desk\";'=SUM(1);1;1", $csv, 'a station named like a formula does not run' );

		EntryReport::log( $filter, 1 );
		self::assertSame( Capture::LOG_SOURCE, $this->logged[0][0] );
		self::assertSame( EntryReport::LOG_EXPORTED, $this->logged[0][1] );
		self::assertSame( array( 'from', 'to', 'location', 'rows' ), array_keys( $this->logged[0][2] ) );
		self::assertArrayHasKey( 'external_waitcast_' . EntryReport::LOG_EXPORTED, Capture::labels( array() ) );
	}

	public function test_the_screen_shows_the_report_with_a_signed_download(): void {
		$this->entry( 1, $this->issuer, '2026-12-01 10:00' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		$_GET['report_from'] = '2026-12-01';
		$_GET['report_to']   = '2026-12-01';
		ob_start();
		AccessPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Entries per station and day', $html );
		self::assertStringContainsString( '=SUM(1)', $html, 'the station, escaped as text' );
		self::assertStringContainsString( 'action=' . AccessPage::CSV_ACTION, $html );
		self::assertStringContainsString( '_wpnonce=', $html );

		$url = AccessPage::csvUrl( AccessPage::period() );
		self::assertStringContainsString( 'report_from=2026-12-01', $url );

		remove_all_filters( Identity::FILTER );
		ob_start();
		AccessPage::render();
		self::assertStringNotContainsString( 'action=' . AccessPage::CSV_ACTION, (string) ob_get_clean(), 'no download while nothing can log it' );
	}

	/**
	 * An issuer of the location.
	 *
	 * @param string $label Its label.
	 */
	private function issuer( string $label ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( Schema::DEVICES ),
			array(
				'kind'        => Devices::KIND_ISSUER,
				'location_id' => $this->location,
				'label'       => $label,
				'token_hash'  => hash( 'sha256', $label . wp_generate_password( 12, false ) ),
				'rotated_at'  => time(),
				'paired_at'   => time(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * An entry at a moment on the site's clock.
	 *
	 * @param int    $visitor A visitor id.
	 * @param int    $issuer  The issuer.
	 * @param string $when    `Y-m-d H:i`, the site's time.
	 */
	private function entry( int $visitor, int $issuer, string $when ): void {
		Records::insertEntry(
			array(
				'visitor_id'  => $visitor,
				'location_id' => $this->location,
				'issuer_id'   => $issuer,
				'declared_by' => Records::BY_VISITOR,
				'notice'      => '',
				'entered_at'  => $this->moment( $when ),
			)
		);
	}

	/**
	 * A moment on the site's clock.
	 *
	 * @param string $when `Y-m-d H:i`.
	 */
	private function moment( string $when ): int {
		return ( new DateTimeImmutable( $when, wp_timezone() ) )->getTimestamp();
	}
}
