<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Agenda;
use WaitCast\Content\Media;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use WaitCast\Rest\DevicesController;
use WaitCast\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The agenda (#477): Free Form Certificate's events, read through its
 * contract, kept for an hour, formatted for the panel and offered only
 * while the contract answers.
 *
 * @covers \WaitCast\Content\Agenda
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 */
final class AgendaTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;
	private int $other;
	private int $panel;

	/**
	 * The queries the events filter received.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $queries = array();

	/**
	 * What the events filter answers.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $events = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Settings::OPTION );
		delete_option( Agenda::CHANGED );
		wp_set_current_user( 0 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$pairing        = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$this->panel   = (int) $claim['device']['id'];
		$this->queries = array();
		$this->events  = $this->sample();
		add_filter( 'ffc_audience_api', static fn(): int => 1 );
		add_filter(
			'ffc_audience_catalogue',
			static fn(): array => array(
				'schedules' => array(
					array(
						'id'     => 3,
						'name'   => 'Auditorium',
						'spaces' => array(
							array( 'id' => 31, 'name' => 'Main hall', 'color' => '#2271b1' ),
							array( 'id' => 32, 'name' => 'Room 2', 'color' => '#00a32a' ),
						),
					),
				),
				'audiences' => array(
					array( 'id' => 7, 'name' => 'Teachers', 'color' => '#d63638', 'parent_id' => 0 ),
					array( 'id' => 8, 'name' => 'Year 5', 'color' => '#dba617', 'parent_id' => 7 ),
				),
			)
		);
		add_filter(
			'ffc_audience_events',
			function ( mixed $answer, array $query ): array {
				$this->queries[] = $query;
				return $this->events;
			},
			10,
			2
		);
		$this->clear();
	}

	public function tear_down(): void {
		$this->clear();
		parent::tear_down();
	}

	/**
	 * Empty the signal folder and what this request marked.
	 */
	private function clear(): void {
		Signal::flush();
		$files = glob( Signal::path() . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			unlink( $file );
		}
	}

	/**
	 * Whether a location's content signal was written.
	 */
	private function signalled( int $location ): bool {
		Signal::flush();
		return file_exists( Signal::path() . '/' . Signal::name( $location, Signal::CONTENT ) . '.txt' );
	}

	/**
	 * The events Free Form Certificate answers in these tests.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function sample(): array {
		return array(
			array(
				'id'        => 11,
				'title'     => 'Pedagogical meeting',
				'all_day'   => false,
				'days'      => array( '2026-12-07' ),
				'times'     => array( '2026-12-07' => array( 'start' => '09:00', 'end' => '11:30' ) ),
				'space'     => array( 'id' => 31, 'name' => 'Main hall', 'color' => '#2271b1' ),
				'audiences' => array( array( 'id' => 7, 'name' => 'Teachers', 'color' => '#d63638' ) ),
			),
			array(
				'id'        => 12,
				'title'     => 'Book fair',
				'all_day'   => true,
				'days'      => array( '2026-12-10', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09' ),
				'times'     => array(),
				'space'     => array( 'id' => 32, 'name' => 'Room 2', 'color' => '#00a32a' ),
				'audiences' => array(
					array( 'id' => 7, 'name' => 'Teachers', 'color' => '#d63638' ),
					array( 'id' => 8, 'name' => 'Year 5', 'color' => 'not a colour' ),
				),
			),
			array(
				'id'        => 13,
				'title'     => 'Parents <b>evening</b>',
				'all_day'   => false,
				'days'      => array( '2026-12-08' ),
				'times'     => array( '2026-12-08' => array( 'start' => '14:00', 'end' => '16:00' ) ),
				'space'     => array( 'id' => 31, 'name' => 'Main hall', 'color' => '#2271b1' ),
				'audiences' => array(),
			),
			array(
				'id'      => 14,
				'title'   => 'Outside the range',
				'all_day' => true,
				'days'    => array( '2026-12-30' ),
			),
			array(
				'id'      => 15,
				'title'   => '',
				'all_day' => true,
				'days'    => array( '2026-12-07' ),
			),
			array(
				'id'      => 16,
				'title'   => 'No hours',
				'all_day' => false,
				'days'    => array( '2026-12-07' ),
			),
		);
	}

	/**
	 * Add an agenda.
	 *
	 * @param array<string, mixed> $data Columns.
	 * @return int|WP_Error
	 */
	private function agenda( array $data = array() ): int|WP_Error {
		return ContentItems::insert(
			array_merge(
				array(
					'location_id'      => $this->location,
					'kind'             => ContentItems::KIND_AGENDA,
					'caption_title'    => 'This week',
					'agenda_schedules' => '3',
					'agenda_days'      => 3,
					'agenda_count'     => 5,
				),
				$data
			)
		);
	}

	/**
	 * Today's screen list for the panel.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function items(): array {
		return Schedule::manifest( (array) Devices::find( $this->panel ), self::MONDAY )['items'];
	}

	public function test_an_agenda_is_checked_across_its_columns(): void {
		self::assertIsInt( $this->agenda() );
		self::assertIsInt( $this->agenda( array( 'agenda_spaces' => '31,32', 'agenda_audiences' => '7', 'agenda_show' => 0, 'agenda_days' => ContentItems::AGENDA_DAYS_MAX, 'agenda_count' => ContentItems::AGENDA_COUNT_MAX ) ) );

		$refusals = array(
			'caption_title'    => array( array( 'caption_title' => '' ) ),
			'agenda_schedules' => array( array( 'agenda_schedules' => '' ), array( 'agenda_schedules' => '3,x' ) ),
			'agenda_spaces'    => array( array( 'agenda_spaces' => '31;32' ) ),
			'agenda_days'      => array( array( 'agenda_days' => 0 ), array( 'agenda_days' => ContentItems::AGENDA_DAYS_MAX + 1 ) ),
			'agenda_count'     => array( array( 'agenda_count' => 0 ), array( 'agenda_count' => ContentItems::AGENDA_COUNT_MAX + 1 ) ),
			'agenda_show'      => array( array( 'agenda_show' => 4 ) ),
			'attachment_id'    => array( array( 'url' => 'https://example.org/' ) ),
		);
		foreach ( $refusals as $column => $cases ) {
			foreach ( $cases as $case ) {
				$error = $this->agenda( $case );
				self::assertWPError( $error, $column . ' ' . wp_json_encode( $case ) );
				self::assertSame( $column, $error->get_error_data()['column'] ?? '', (string) wp_json_encode( $case ) );
			}
		}

		$text = ContentItems::insert(
			array(
				'location_id'      => $this->location,
				'kind'             => ContentItems::KIND_TEXT,
				'caption_title'    => 'Closed',
				'agenda_schedules' => '3',
			)
		);
		self::assertWPError( $text, 'Another kind keeps the agenda columns empty.' );
		self::assertSame( 'agenda_schedules', $text->get_error_data()['column'] ?? '' );
	}

	public function test_the_manifest_carries_the_events_as_the_panel_draws_them(): void {
		$agenda = $this->agenda( array( 'agenda_spaces' => '31', 'agenda_audiences' => '7,8', 'time_from' => '08:00', 'time_to' => '18:00' ) );
		self::assertIsInt( $agenda );

		$items = $this->items();
		self::assertCount( 1, $items );
		$entry = $items[0];
		self::assertSame( $agenda, $entry['id'] );
		self::assertSame( 'agenda', $entry['kind'] );
		self::assertSame( '', $entry['url'] );
		self::assertSame( 0, $entry['bytes'] );
		self::assertSame( 'This week', $entry['title'] );
		self::assertSame( Media::POST_SECONDS, $entry['seconds'] );
		self::assertSame( '08:00', $entry['from'] );
		self::assertSame( '18:00', $entry['to'] );
		self::assertArrayNotHasKey( 'sources', $entry, 'Nothing to download.' );

		self::assertSame(
			array(
				'start_date'   => '2026-12-07',
				'end_date'     => '2026-12-09',
				'schedule_ids' => array( 3 ),
				'space_ids'    => array( 31 ),
				'audience_ids' => array( 7, 8 ),
				'limit'        => Agenda::READ_LIMIT,
			),
			$this->queries[0],
			'The range runs from today for the item\'s days, with its filters.'
		);

		$view = $entry['agenda'];
		self::assertSame( 'Main hall', $view['subtitle'], 'The chosen spaces head the agenda.' );
		self::assertSame( 5, $view['count'] );
		self::assertSame(
			array(
				'2026-12-07' => 'Today · Mon, 7 Dec',
				'2026-12-08' => 'Tomorrow · Tue, 8 Dec',
			),
			$view['days']
		);
		self::assertSame( array( 11, 12, 13 ), array_column( $view['events'], 'id' ), 'An empty title, a day outside the range and an event with no hours are left out.' );

		[ $meeting, $fair, $evening ] = $view['events'];
		self::assertSame( 'Pedagogical meeting', $meeting['title'] );
		self::assertSame( '2026-12-07', $meeting['day'] );
		self::assertSame( '09:00', $meeting['time'] );
		self::assertSame( 'until 11:30', $meeting['until'] );
		self::assertSame( 'Today · 09:00 to 11:30', $meeting['strip'] );
		self::assertSame( 'Now · until 11:30', $meeting['strip_now'] );
		self::assertFalse( $meeting['several'] );
		self::assertSame( array( '2026-12-07' => array( '09:00', '11:30' ) ), $meeting['spans'] );
		self::assertSame( 'Main hall', $meeting['space'] );
		self::assertSame( array( array( 'name' => 'Teachers', 'color' => '#d63638' ) ), $meeting['audiences'] );
		self::assertSame( '', $meeting['more'] );

		self::assertSame( '2026-12-07', $fair['day'], 'An event that began before today shows from today.' );
		self::assertSame( '2026-12-10', $fair['last'], 'Its last day is kept even outside the range.' );
		self::assertTrue( $fair['all_day'] );
		self::assertTrue( $fair['several'] );
		self::assertSame( 'All day', $fair['time'] );
		self::assertSame( 'until Thu, 10 Dec', $fair['until'] );
		self::assertSame( 'Today · all day, until Thu 10/12', $fair['strip'] );
		self::assertSame( 'Now · until Thu 10/12', $fair['strip_now'] );
		self::assertSame( array( '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10' ), array_keys( $fair['spans'] ), 'The range\'s days and the last one, not the days before today.' );
		self::assertSame( array(), $fair['audiences'], 'Several audiences are counted, not listed.' );
		self::assertSame( '2 audiences', $fair['more'] );

		self::assertSame( 'Parents evening', $evening['title'], 'A title is plain text.' );
		self::assertSame( 'Tomorrow · 14:00 to 16:00', $evening['strip'] );
		self::assertSame( '', $evening['more'] );
	}

	public function test_the_toggles_leave_the_space_and_the_audiences_out(): void {
		self::assertIsInt( $this->agenda( array( 'agenda_show' => 0 ) ) );
		$view = $this->items()[0]['agenda'];
		self::assertSame( '', $view['subtitle'] );
		foreach ( $view['events'] as $event ) {
			self::assertSame( '', $event['space'] );
			self::assertSame( array(), $event['audiences'] );
			self::assertSame( '', $event['more'] );
		}

		self::assertIsInt( $this->agenda( array( 'agenda_show' => ContentItems::AGENDA_SPACE ) ) );
		self::assertSame( 'All spaces', $this->items()[1]['agenda']['subtitle'], 'No space chosen: every space.' );
	}

	public function test_a_single_all_day_event_says_no_end(): void {
		$this->events = array(
			array(
				'id'      => 21,
				'title'   => 'Holiday drive',
				'all_day' => true,
				'days'    => array( '2026-12-09' ),
			),
		);
		self::assertIsInt( $this->agenda() );
		$event = $this->items()[0]['agenda']['events'][0];
		self::assertSame( '', $event['until'] );
		self::assertSame( 'Wed, 9 Dec · all day', $event['strip'] );
		self::assertSame( 'Now · all day', $event['strip_now'] );
		self::assertSame( array( '2026-12-09' => 'Wed, 9 Dec' ), $this->items()[0]['agenda']['days'] );
	}

	public function test_an_agenda_without_events_is_left_out(): void {
		$this->events = array();
		self::assertIsInt( $this->agenda() );
		self::assertSame( array(), $this->items() );
	}

	public function test_the_events_are_kept_for_an_hour_until_a_booking_changes(): void {
		self::assertIsInt( $this->agenda() );
		$first = $this->items()[0]['version'];
		self::assertCount( 1, $this->queries );

		$this->events = array_slice( $this->sample(), 0, 1 );
		self::assertSame( $first, $this->items()[0]['version'], 'The kept events answer.' );
		self::assertCount( 1, $this->queries, 'No second read within the hour.' );

		$this->clear();
		self::assertIsInt( ContentItems::insert( array( 'location_id' => $this->other, 'kind' => ContentItems::KIND_TEXT, 'caption_title' => 'Elsewhere' ) ) );
		$this->clear();
		do_action( 'ffc_audience_booking_changed', 99 );
		self::assertNotFalse( get_option( Agenda::CHANGED, false ) );
		self::assertTrue( $this->signalled( $this->location ), 'A location with an agenda is told.' );
		self::assertFalse( $this->signalled( $this->other ), 'A location without one is not.' );

		$second = $this->items()[0];
		self::assertCount( 2, $this->queries, 'A booking change reads the events again.' );
		self::assertNotSame( $first, $second['version'] );
		self::assertSame( array( 11 ), array_column( $second['agenda']['events'], 'id' ) );

		foreach ( Agenda::HOOKS as $hook ) {
			delete_option( Agenda::CHANGED );
			do_action( $hook, 99 );
			self::assertNotFalse( get_option( Agenda::CHANGED, false ), $hook );
		}
	}

	public function test_a_new_answer_tells_the_location(): void {
		self::assertIsInt( $this->agenda() );
		$this->items();
		$this->clear();
		self::assertFalse( $this->signalled( $this->location ), 'The first answer tells nobody.' );

		// The hour runs out: the transient goes, as it would on its own.
		$this->deleteCache();
		$this->items();
		self::assertFalse( $this->signalled( $this->location ), 'The same answer again tells nobody.' );

		$this->deleteCache();
		$this->events = array_slice( $this->sample(), 1, 1 );
		$this->items();
		self::assertTrue( $this->signalled( $this->location ), 'A different answer tells the panels.' );
	}

	/**
	 * Drop the kept events, as the hour running out does.
	 */
	private function deleteCache(): void {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . Agenda::CACHE ) . '%' ) );
		foreach ( $names as $name ) {
			$key = substr( (string) $name, strlen( '_transient_' ) );
			if ( ! str_starts_with( $key, Agenda::SEEN ) ) {
				delete_transient( $key );
			}
		}
	}

	public function test_without_the_contract_nothing_is_read_or_offered(): void {
		self::assertIsInt( $this->agenda() );
		remove_all_filters( 'ffc_audience_api' );
		self::assertFalse( Agenda::available() );
		self::assertSame( array( 'schedules' => array(), 'audiences' => array() ), Agenda::catalogue() );
		self::assertSame( array(), $this->items() );
		self::assertSame( array(), $this->queries );

		add_filter( 'ffc_audience_api', static fn(): string => '2' );
		self::assertTrue( Agenda::available(), 'A newer version of the contract still speaks this one.' );
		remove_all_filters( 'ffc_audience_api' );
		add_filter( 'ffc_audience_api', static fn(): string => 'one' );
		self::assertFalse( Agenda::available() );
	}

	public function test_the_catalogue_is_read_as_plain_values(): void {
		remove_all_filters( 'ffc_audience_catalogue' );
		add_filter(
			'ffc_audience_catalogue',
			static fn(): array => array(
				'schedules' => array(
					array( 'id' => '3', 'name' => '<i>Auditorium</i>', 'spaces' => 'none' ),
					'not a row',
				),
				'audiences' => array( array( 'id' => 8, 'name' => 'Year 5', 'parent_id' => '7' ) ),
			)
		);
		self::assertSame(
			array(
				'schedules' => array( array( 'id' => 3, 'name' => 'Auditorium', 'spaces' => array() ) ),
				'audiences' => array( array( 'id' => 8, 'name' => 'Year 5', 'parent_id' => 7 ) ),
			),
			Agenda::catalogue()
		);
		remove_all_filters( 'ffc_audience_catalogue' );
		add_filter( 'ffc_audience_catalogue', static fn(): string => 'nothing' );
		self::assertSame( array( 'schedules' => array(), 'audiences' => array() ), Agenda::catalogue() );
	}

	public function test_a_manager_adds_an_agenda_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/content' );
		$request->set_body_params(
			array(
				'location_id'      => $this->location,
				'kind'             => 'agenda',
				'caption_title'    => 'This week',
				'agenda_schedules' => array( 3 ),
				'agenda_spaces'    => array( 31, 32 ),
				'agenda_audiences' => '',
				'agenda_days'      => 7,
				'agenda_count'     => 4,
				'agenda_show'      => 2,
			)
		);
		$answer = rest_get_server()->dispatch( $request );
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$data = $answer->get_data();
		self::assertSame( 'This week', $data['title'], 'The list names it by its title.' );
		self::assertSame( '3', $data['agenda_schedules'] );
		self::assertSame( '31,32', $data['agenda_spaces'] );
		self::assertSame( 7, $data['agenda_days'] );
		self::assertSame( 4, $data['agenda_count'] );
		self::assertSame( 2, $data['agenda_show'] );
	}
}
