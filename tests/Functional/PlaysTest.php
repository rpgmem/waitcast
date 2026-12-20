<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Kinds;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Reports\FigureRetention;
use WaitCast\Rest\DevicesController;
use WaitCast\Reports\Plays;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What a panel showed, as its health report sends it (#649): the daily
 * totals kept by the greater value, the window a late report may still
 * change, and the shapes refused.
 *
 * @covers \WaitCast\Reports\Plays
 * @covers \WaitCast\Rest\DevicesController
 * @covers \WaitCast\Content\Kinds
 */
final class PlaysTest extends WP_UnitTestCase {

	/**
	 * 2026-12-07 10:00 UTC, 07:00 in São Paulo.
	 */
	private const NOW = 1796637600;

	private const TODAY = '2026-12-07';

	private const NOTICE = '0123456789abcdef';

	private int $location;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * A row as a panel sends it.
	 *
	 * @param array<string, mixed> $over Fields to change.
	 * @return array<string, mixed>
	 */
	private function sent( array $over = array() ): array {
		return array_merge(
			array(
				'day'       => self::TODAY,
				'kind'      => ContentItems::KIND_VIDEO,
				'ref'       => '12',
				'title'     => 'Vaccination',
				'plays'     => 3,
				'seconds'   => 90,
				'first_ago' => 3600,
				'last_ago'  => 60,
			),
			$over
		);
	}

	/**
	 * The stored rows, oldest day first.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function stored(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read by a test.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY day, kind, ref', Schema::table( Schema::PLAYS ) ), ARRAY_A );
		return array_map(
			static fn( array $row ): array => array_merge( $row, array_map( 'intval', array_intersect_key( $row, array_flip( array( 'device_id', 'location_id', 'plays', 'seconds', 'first_at', 'last_at' ) ) ) ) ),
			is_array( $rows ) ? $rows : array()
		);
	}

	public function test_a_report_sent_again_never_counts_twice(): void {
		self::assertSame( 1, Plays::record( 7, $this->location, array( $this->sent() ), self::NOW ) );
		self::assertSame( 1, Plays::record( 7, $this->location, array( $this->sent() ), self::NOW + 60 ) );
		$row = $this->stored();
		self::assertCount( 1, $row );
		self::assertSame( 3, $row[0]['plays'] );
		self::assertSame( 90, $row[0]['seconds'] );
		self::assertSame( self::NOW - 3600, $row[0]['first_at'] );

		// The running total grows; an older, smaller one never lowers it.
		Plays::record( 7, $this->location, array( $this->sent( array( 'plays' => 5, 'seconds' => 150, 'last_ago' => 0 ) ) ), self::NOW + 120 );
		Plays::record( 7, $this->location, array( $this->sent( array( 'plays' => 4, 'seconds' => 120, 'first_ago' => 7300, 'last_ago' => 4000 ) ) ), self::NOW + 180 );
		$row = $this->stored()[0];
		self::assertSame( 5, $row['plays'] );
		self::assertSame( 150, $row['seconds'] );
		self::assertSame( self::NOW + 180 - 7300, $row['first_at'], 'The earliest first time is kept.' );
		self::assertSame( self::NOW + 120, $row['last_at'], 'The latest last time is kept.' );
		self::assertSame( 'Vaccination', $row['title'] );
		self::assertSame( 7, $row['device_id'] );
		self::assertSame( $this->location, $row['location_id'] );
	}

	public function test_each_panel_and_each_thing_shown_has_its_own_row(): void {
		Plays::record(
			7,
			$this->location,
			array(
				$this->sent(),
				$this->sent( array( 'kind' => ContentItems::KIND_POST, 'ref' => '4:51', 'title' => 'Science fair' ) ),
				$this->sent( array( 'kind' => ContentItems::KIND_POST, 'ref' => '4:52', 'title' => 'Enrolment' ) ),
				$this->sent( array( 'kind' => Plays::KIND_EMERGENCY, 'ref' => self::NOTICE, 'plays' => 0, 'seconds' => 0 ) ),
			),
			self::NOW
		);
		Plays::record( 8, $this->location, array( $this->sent() ), self::NOW );
		self::assertCount( 5, $this->stored() );
	}

	public function test_a_day_takes_a_late_report_for_seven_days_then_stays(): void {
		self::assertSame( array( '2026-12-07', '2026-12-06', '2026-12-05', '2026-12-04', '2026-12-03', '2026-12-02', '2026-12-01', '2026-11-30' ), array_keys( Plays::days( self::NOW ) ) );
		Plays::record(
			7,
			$this->location,
			array(
				$this->sent( array( 'day' => '2026-11-30', 'first_ago' => 7 * DAY_IN_SECONDS, 'last_ago' => 7 * DAY_IN_SECONDS ) ),
				$this->sent( array( 'day' => '2026-11-29' ) ),
				$this->sent( array( 'day' => '2026-12-08' ) ),
			),
			self::NOW
		);
		$rows = $this->stored();
		self::assertCount( 1, $rows );
		self::assertSame( '2026-11-30', $rows[0]['day'] );
		self::assertSame( Plays::LATE_DAYS, 7, 'The window the maintainer chose.' );
	}

	public function test_the_times_stay_inside_the_row_s_day(): void {
		// 2026-12-07 starts at 03:00 UTC in São Paulo.
		$start = self::NOW - 7 * HOUR_IN_SECONDS;
		Plays::record( 7, $this->location, array( $this->sent( array( 'first_ago' => 10 * HOUR_IN_SECONDS, 'last_ago' => 9 * HOUR_IN_SECONDS ) ) ), self::NOW );
		$row = $this->stored()[0];
		self::assertSame( $start, $row['first_at'] );
		self::assertSame( $start, $row['last_at'] );

		// A last time before the first is held at the first.
		Plays::record( 7, $this->location, array( $this->sent( array( 'day' => '2026-12-06', 'first_ago' => 20 * HOUR_IN_SECONDS, 'last_ago' => 21 * HOUR_IN_SECONDS ) ) ), self::NOW );
		$row = $this->stored()[0];
		self::assertSame( self::NOW - 20 * HOUR_IN_SECONDS, $row['first_at'] );
		self::assertSame( $row['first_at'], $row['last_at'] );

		// A time later than the day's end is held at its last second.
		Plays::record( 7, $this->location, array( $this->sent( array( 'day' => '2026-12-05', 'first_ago' => 0, 'last_ago' => 0 ) ) ), self::NOW );
		self::assertSame( $start - DAY_IN_SECONDS - 1, $this->stored()[0]['last_at'] );
	}

	public function test_what_is_not_of_its_shape_is_left_out(): void {
		$refused = array(
			'not an array',
			$this->sent( array( 'kind' => 'slideshow' ) ),
			$this->sent( array( 'ref' => '0' ) ),
			$this->sent( array( 'ref' => '12:3' ) ),
			$this->sent( array( 'kind' => ContentItems::KIND_POST, 'ref' => '4' ) ),
			$this->sent( array( 'kind' => Plays::KIND_MESSAGE, 'ref' => '12' ) ),
			$this->sent( array( 'day' => '7/12/2026' ) ),
			$this->sent( array( 'first_ago' => -1 ) ),
			$this->sent( array( 'last_ago' => '60' ) ),
			array( 'day' => self::TODAY, 'kind' => ContentItems::KIND_VIDEO, 'ref' => '12' ),
		);
		self::assertSame( 0, Plays::record( 7, $this->location, $refused, self::NOW ) );
		self::assertSame( 0, Plays::record( 7, $this->location, 'rows', self::NOW ) );
		self::assertSame( array(), $this->stored() );

		foreach ( Kinds::names() as $kind ) {
			$ref = Kinds::COUNTS_POST === Kinds::value( $kind, 'counts' ) ? '4:51' : '4';
			self::assertTrue( Plays::refers( $kind, $ref ), $kind );
		}
		self::assertTrue( Plays::refers( Plays::KIND_MESSAGE, self::NOTICE ) );
	}

	public function test_counts_and_titles_are_kept_in_bounds(): void {
		$rows = array_fill( 0, Plays::MAX_ROWS + 5, $this->sent() );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['ref'] = (string) ( $index + 1 );
		}
		$rows[0]['plays']   = Plays::MAX_PLAYS + 1;
		$rows[0]['seconds'] = DAY_IN_SECONDS + 1;
		$rows[0]['title']   = "<b>Line\none</b> " . str_repeat( 'x', 200 );
		$rows[1]['plays']   = 'many';
		self::assertSame( Plays::MAX_ROWS, Plays::record( 7, $this->location, $rows, self::NOW ) );
		$first = array_values( array_filter( $this->stored(), static fn( array $row ): bool => '1' === $row['ref'] ) )[0];
		self::assertSame( Plays::MAX_PLAYS, $first['plays'] );
		self::assertSame( DAY_IN_SECONDS, $first['seconds'] );
		self::assertSame( Plays::TITLE_MAX, mb_strlen( $first['title'] ) );
		self::assertStringStartsWith( 'Line one xxx', $first['title'] );
		$second = array_values( array_filter( $this->stored(), static fn( array $row ): bool => '2' === $row['ref'] ) )[0];
		self::assertSame( 0, $second['plays'] );
	}

	public function test_a_panel_s_health_report_carries_its_plays_and_an_issuer_s_never(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$today                  = wp_date( 'Y-m-d' );
		$sent                   = array( $this->sent( array( 'day' => $today, 'first_ago' => 0, 'last_ago' => 0 ) ) );
		foreach ( array( Devices::KIND_PANEL, Devices::KIND_ISSUER ) as $kind ) {
			$pairing = Pairing::create( $kind, $this->location, 'Hall', 1, time() );
			self::assertIsArray( $pairing );
			$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
			self::assertIsArray( $claim );
			$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/health' );
			$request->set_header( DeviceAuth::HEADER, (string) $claim['token'] );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'version' => '0.0.1', 'plays' => $sent ) ) );
			self::assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		}
		unset( $_SERVER['REMOTE_ADDR'] );
		$rows = $this->stored();
		self::assertCount( 1, $rows );
		self::assertSame( Devices::KIND_PANEL, Devices::find( $rows[0]['device_id'] )['kind'] ?? '' );
		self::assertSame( $today, $rows[0]['day'] );
	}

	public function test_each_kind_counts_as_the_maintainer_decided(): void {
		$counts = array();
		foreach ( Kinds::names() as $kind ) {
			$counts[ $kind ] = Kinds::value( $kind, 'counts' );
		}
		self::assertSame( Kinds::COUNTS_TIME, $counts[ ContentItems::KIND_TICKER ] );
		self::assertSame( Kinds::COUNTS_TIME, $counts[ ContentItems::KIND_AGENDA ] );
		self::assertSame( Kinds::COUNTS_POST, $counts[ ContentItems::KIND_POST ] );
		// A PDF (#650) counts one play per run of its pages, and every page's time.
		self::assertSame( Kinds::COUNTS_RUN, $counts[ ContentItems::KIND_PDF ] );
		unset( $counts[ ContentItems::KIND_TICKER ], $counts[ ContentItems::KIND_AGENDA ], $counts[ ContentItems::KIND_POST ], $counts[ ContentItems::KIND_PDF ] );
		self::assertSame( array( Kinds::COUNTS_PLAYS ), array_values( array_unique( $counts ) ) );
	}

	public function test_plays_are_kept_as_long_as_the_other_figures(): void {
		self::assertContains( Schema::PLAYS, FigureRetention::TABLES );
		self::assertContains( Schema::PLAYS, Schema::ALL );
	}
}
