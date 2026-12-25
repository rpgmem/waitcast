<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\LocationHours;
use WaitCast\Admin\CallOrderPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Queue\CallOrder;
use WP_UnitTestCase;

/**
 * WaitCast → Locations (#44): the list, a location's general tab, its hours
 * and closed days, and who reaches any of it.
 *
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Admin\LocationHours
 * @covers \WaitCast\Admin\LocationDayEnd
 */
final class LocationsPageTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'start_of_week', 1 );
		delete_option( Holidays::OPTION );
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * The page keeps a refused form for the render of the same request; no
	 * test should see another's.
	 */
	private function resetState(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			$property = new \ReflectionProperty( LocationsPage::class, $name );
			$property->setValue( null, array() );
		}
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::LOCATIONS );
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A week of posted hours, every day closed unless given.
	 *
	 * @param array<int, array<string, string>> $days Weekday => fields.
	 * @return array<string, mixed>
	 */
	private function hoursPost( array $days ): array {
		return array(
			'waitcast_action' => 'save_hours',
			'location'        => (string) $this->location,
			'hours'           => $days,
		);
	}

	public function test_only_a_manager_of_locations_reaches_the_screen_and_its_forms(): void {
		foreach ( array( 'subscriber', Roles::OPERATOR ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			try {
				LocationsPage::process( array( 'waitcast_action' => 'add_location' ) );
				self::fail( "process ran for {$role}" );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
			try {
				$this->render();
				self::fail( "render ran for {$role}" );
			} catch ( \WPDieException $e ) {
				ob_end_clean();
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
		self::assertSame( 1, count( Locations::where( array() ) ) );
	}

	public function test_a_form_without_its_nonce_writes_nothing(): void {
		$_REQUEST = array();
		try {
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_location',
					'name'            => 'Annex',
				)
			);
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertCount( 1, Locations::where( array() ) );
		}
	}

	public function test_adding_a_location_gives_it_a_queue_and_opens_its_page(): void {
		$redirect = (string) LocationsPage::process(
			array(
				'waitcast_action' => 'add_location',
				'name'            => 'Annex',
			)
		);
		$added    = Locations::where( array( 'name' => 'Annex' ) );
		self::assertCount( 1, $added );
		$id = (int) $added[0]['id'];
		self::assertSame( LocationsPage::url( $id, LocationsPage::TAB_GENERAL, array( 'done' => 'added' ) ), $redirect );
		$queues = Queues::where( array( 'location_id' => $id ) );
		self::assertCount( 1, $queues );
		self::assertSame( 'Main queue', $queues[0]['name'] );
	}

	public function test_a_location_without_a_name_is_refused_and_the_list_says_why(): void {
		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_location',
					'name'            => '   ',
				)
			)
		);
		self::assertCount( 1, Locations::where( array() ) );
		$html = $this->render();
		self::assertStringContainsString( 'Give the location a name, up to 100 characters.', $html );
		self::assertStringContainsString( 'aria-invalid="true"', $html );
	}

	public function test_the_general_tab_saves_the_name_and_turns_the_location_off(): void {
		$redirect = LocationsPage::process(
			array(
				'waitcast_action' => 'save_general',
				'location'        => (string) $this->location,
				'name'            => 'Front desk',
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_GENERAL, array( 'done' => 'saved' ) ), $redirect );
		$row = Locations::find( $this->location );
		self::assertNotNull( $row );
		self::assertSame( 'Front desk', $row['name'] );
		self::assertFalse( (bool) $row['active'], 'An unticked box posts nothing, which is off.' );

		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'save_general',
					'location'        => (string) $this->location,
					'name'            => str_repeat( 'x', 101 ),
					'active'          => '1',
				)
			)
		);
		$row = Locations::find( $this->location );
		self::assertNotNull( $row );
		self::assertSame( 'Front desk', $row['name'] );
	}

	public function test_deleting_returns_to_the_list_and_an_unknown_location_is_refused(): void {
		$redirect = LocationsPage::process(
			array(
				'waitcast_action' => 'delete_location',
				'location'        => (string) $this->location,
			)
		);
		self::assertSame( LocationsPage::url( 0, '', array( 'done' => 'deleted' ) ), $redirect );
		self::assertNull( Locations::find( $this->location ) );

		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'save_general',
					'location'        => (string) $this->location,
					'name'            => 'Ghost',
				)
			)
		);
		self::assertStringContainsString( 'This location no longer exists.', $this->render() );
		self::assertSame( array(), Locations::where( array( 'name' => 'Ghost' ) ) );
	}

	public function test_hours_insert_update_and_delete_each_weekday(): void {
		$redirect = LocationsPage::process(
			$this->hoursPost(
				array(
					1 => array(
						'open'       => '1',
						'opens'      => '08:00',
						'last_issue' => '16:30',
						'closes'     => '17:00',
					),
					2 => array(
						'open'       => '1',
						'opens'      => '09:00',
						'last_issue' => '12:00',
						'closes'     => '12:30',
					),
				)
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'hours' ) ), $redirect );
		self::assertCount( 2, OpeningHours::where( array( 'location_id' => $this->location ) ) );

		LocationsPage::process(
			$this->hoursPost(
				array(
					1 => array(
						'open'       => '1',
						'opens'      => '07:30',
						'last_issue' => '16:30',
						'closes'     => '17:00',
					),
				)
			)
		);
		$rows = OpeningHours::where( array( 'location_id' => $this->location ) );
		self::assertCount( 1, $rows, 'Tuesday was unticked, so its row is gone.' );
		self::assertSame( '07:30:00', $rows[0]['opens'] );
		$hours = LocationHours::hours( $this->location );
		self::assertTrue( $hours[1]['open'] );
		self::assertSame( '07:30', $hours[1]['opens'] );
		self::assertFalse( $hours[2]['open'] );
		self::assertSame( LocationHours::DEFAULT_HOURS['opens'], $hours[2]['opens'] );
	}

	public function test_a_refused_day_keeps_what_was_typed_while_the_others_save(): void {
		self::assertNull(
			LocationsPage::process(
				$this->hoursPost(
					array(
						1 => array(
							'open'       => '1',
							'opens'      => '08:00',
							'last_issue' => '18:00',
							'closes'     => '17:00',
						),
						2 => array(
							'open'       => '1',
							'opens'      => '8h',
							'last_issue' => '12:00',
							'closes'     => '12:30',
						),
						3 => array(
							'open'       => '1',
							'opens'      => '08:00',
							'last_issue' => '11:00',
							'closes'     => '12:00',
						),
					)
				)
			)
		);
		$rows = OpeningHours::where( array( 'location_id' => $this->location ) );
		self::assertCount( 1, $rows );
		self::assertSame( 3, (int) $rows[0]['weekday'] );

		$html = $this->render(
			array(
				'location' => (string) $this->location,
				'tab'      => LocationsPage::TAB_HOURS,
			)
		);
		self::assertStringContainsString( 'The last issue must come after opening and no later than closing.', $html );
		self::assertStringContainsString( 'Use times such as 08:00.', $html );
		self::assertStringContainsString( 'value="18:00"', $html, 'The refused value stays on screen.' );
		self::assertStringContainsString( 'value="8h"', $html );
		self::assertStringContainsString( 'Nothing was saved where a field is marked below.', $html );
	}

	public function test_closed_days_are_added_once_and_removed_only_from_their_location(): void {
		$day      = gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS );
		$redirect = LocationsPage::process(
			array(
				'waitcast_action' => 'add_closure',
				'location'        => (string) $this->location,
				'day'             => $day,
				'label'           => 'Holiday',
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'closure-added' ) ), $redirect );
		$closures = LocationHours::upcomingClosures( $this->location );
		self::assertCount( 1, $closures );
		self::assertSame( 'Holiday', $closures[0]['label'] );

		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_closure',
					'location'        => (string) $this->location,
					'day'             => $day,
				)
			)
		);
		self::assertStringContainsString(
			'This day is already closed.',
			$this->render(
				array(
					'location' => (string) $this->location,
					'tab'      => LocationsPage::TAB_HOURS,
				)
			)
		);

		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_closure',
					'location'        => (string) $this->location,
					'day'             => '2026-02-30',
				)
			)
		);
		self::assertStringContainsString(
			'Choose a date.',
			$this->render(
				array(
					'location' => (string) $this->location,
					'tab'      => LocationsPage::TAB_HOURS,
				)
			)
		);

		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		LocationsPage::process(
			array(
				'waitcast_action' => 'delete_closure',
				'location'        => (string) $other,
				'closure'         => (string) $closures[0]['id'],
			)
		);
		self::assertNotNull( Closures::find( $closures[0]['id'] ), 'Another location cannot remove it.' );

		LocationsPage::process(
			array(
				'waitcast_action' => 'delete_closure',
				'location'        => (string) $this->location,
				'closure'         => (string) $closures[0]['id'],
			)
		);
		self::assertNull( Closures::find( $closures[0]['id'] ) );
	}

	public function test_a_past_closed_day_is_not_listed_ahead(): void {
		Closures::insert(
			array(
				'location_id' => $this->location,
				'day'         => '2020-01-01',
				'label'       => 'Gone',
			)
		);
		self::assertSame( array(), LocationHours::upcomingClosures( $this->location ) );
	}

	public function test_holidays_are_added_and_removed_from_the_list_with_their_kind_shown(): void {
		$day      = gmdate( 'Y-m-d', time() + 40 * DAY_IN_SECONDS );
		$optional = gmdate( 'Y-m-d', time() + 50 * DAY_IN_SECONDS );
		$redirect = LocationsPage::process(
			array(
				'waitcast_action' => 'add_holiday',
				'day'             => $day,
				'kind'            => Holidays::KIND_HOLIDAY,
				'label'           => '<i>Founding</i> day',
			)
		);
		self::assertSame( LocationsPage::url( 0, '', array( 'done' => 'holiday-added' ) ), $redirect, 'A holiday belongs to no location.' );
		LocationsPage::process(
			array(
				'waitcast_action' => 'add_holiday',
				'day'             => $optional,
				'kind'            => Holidays::KIND_OPTIONAL,
			)
		);
		Holidays::add( '2020-01-01', Holidays::KIND_HOLIDAY, 'Past' );

		$html = $this->render( array( 'done' => 'holiday-added' ) );
		self::assertStringContainsString( 'Holiday added. Every location is closed that day.', $html );
		self::assertStringContainsString( '<span class="wc-holiday-kind is-holiday">Holiday</span>', $html );
		self::assertStringContainsString( '<span class="wc-holiday-kind is-optional">Optional holiday</span>', $html );
		self::assertStringContainsString( 'Founding day', $html );
		self::assertStringNotContainsString( 'Past', $html, 'Only the holidays ahead are listed.' );
		self::assertStringContainsString( 'name="waitcast_action" value="add_holiday"', $html );
		self::assertStringContainsString( 'name="waitcast_action" value="delete_holiday"', $html );
		self::assertStringNotContainsString( 'Kept in Free Form Certificate', $html );

		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_holiday',
					'day'             => $day,
					'kind'            => Holidays::KIND_OPTIONAL,
					'label'           => 'Again',
				)
			)
		);
		$html = $this->render();
		self::assertStringContainsString( 'This day is already a holiday.', $html );
		self::assertStringContainsString( 'value="Again"', $html, 'A refused holiday keeps what was typed.' );
		self::assertMatchesRegularExpression( '/<option value="optional"\s+selected/', $html );

		$this->resetState();
		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'add_holiday',
					'day'             => gmdate( 'Y-m-d', time() + 60 * DAY_IN_SECONDS ),
					'kind'            => 'bank',
				)
			)
		);
		self::assertStringContainsString( 'Choose a holiday or an optional holiday.', $this->render() );

		$redirect = LocationsPage::process(
			array(
				'waitcast_action' => 'delete_holiday',
				'day'             => $optional,
			)
		);
		self::assertSame( LocationsPage::url( 0, '', array( 'done' => 'holiday-deleted' ) ), $redirect );
		self::assertSame( array( '2020-01-01', $day ), array_column( Holidays::own(), 'day' ) );
	}

	public function test_a_location_points_to_the_holidays_and_closes_on_them(): void {
		$html = $this->render(
			array(
				'location' => (string) $this->location,
				'tab'      => LocationsPage::TAB_HOURS,
			)
		);
		self::assertStringContainsString( 'The holidays close every location and are kept on the list of locations.', $html );
		self::assertStringContainsString( esc_url( LocationsPage::url() . '#waitcast-holidays-title' ), $html );

		Holidays::add( (string) wp_date( 'Y-m-d' ), Holidays::KIND_OPTIONAL, '' );
		self::assertStringContainsString( 'Closed, and no opening in the next two weeks.', $this->render( array( 'location' => (string) $this->location ) ), 'With no hours set the location would issue; the holiday closes it.' );
	}

	public function test_the_list_summarises_each_location_and_escapes_names(): void {
		global $wpdb;
		// Past the model, which strips tags: the screen escapes whatever is stored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a fixture written past the model on purpose.
		$wpdb->update( Schema::table( Schema::LOCATIONS ), array( 'name' => '<b>Reception</b>' ), array( 'id' => $this->location ) );
		OpeningHours::insert(
			array(
				'location_id' => $this->location,
				'weekday'     => 1,
				'opens'       => '08:00',
				'last_issue'  => '16:00',
				'closes'      => '17:00',
			)
		);
		$html = $this->render( array( 'done' => 'deleted' ) );
		self::assertStringContainsString( '&lt;b&gt;Reception&lt;/b&gt;', $html );
		self::assertStringNotContainsString( '<b>Reception</b>', $html );
		self::assertStringContainsString( 'Open 1 day a week', $html );
		self::assertStringContainsString( 'Location deleted. Its figures stay in the reports.', $html );
		self::assertStringContainsString( 'name="waitcast_action" value="add_location"', $html );
	}

	public function test_the_edit_page_shows_its_tabs_and_what_the_location_does_now(): void {
		$html = $this->render( array( 'location' => (string) $this->location ) );
		self::assertStringContainsString( 'Edit location: Reception', $html );
		self::assertStringContainsString( 'id="waitcast-location-general"', $html );
		self::assertStringContainsString( 'form="waitcast-location-general"', $html );
		self::assertStringContainsString( 'aria-current="page"', $html );
		self::assertStringContainsString( 'Issuing tickets.', $html, 'With no hours set, the location issues at any time.' );

		Locations::update( $this->location, array( 'active' => false ) );
		$html = $this->render(
			array(
				'location' => (string) $this->location,
				'tab'      => LocationsPage::TAB_HOURS,
			)
		);
		self::assertStringContainsString( 'id="waitcast-location-hours"', $html );
		self::assertStringContainsString( 'form="waitcast-location-hours"', $html );
		self::assertStringContainsString( 'Off: issuing no ticket.', $html );
		self::assertStringContainsString( 'No closed day ahead.', $html );
		self::assertMatchesRegularExpression( '/<th scope="row">\s*<label class="wc-toggle">\s*<input[^>]+>\s*<span class="wc-toggle-track" aria-hidden="true"><\/span>\s*<span class="wc-toggle-label">Monday/', $html, 'The week starts on the site\'s first day.' );
	}

	public function test_the_desk_rule_shows_only_while_operators_may_close_the_day(): void {
		$args = array(
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_HOURS,
		);
		self::assertMatchesRegularExpression( '/data-wc-shown-by="waitcast-location-close-operators"\s+hidden>/', $this->render( $args ), 'Off by default, the rule starts hidden (#356).' );

		Locations::update( $this->location, array( 'close_by_operators' => true ) );
		$html = $this->render( $args );
		self::assertMatchesRegularExpression( '/data-wc-shown-by="waitcast-location-close-operators"\s*>/', $html );
		self::assertMatchesRegularExpression( '/<label class="wc-toggle" for="waitcast-location-close-operators">/', $html );
	}

	public function test_an_unknown_location_shows_the_list_with_a_warning(): void {
		$html = $this->render( array( 'location' => '999999' ) );
		self::assertStringContainsString( 'This location no longer exists.', $html );
		self::assertStringContainsString( 'All locations', $html );
	}


	/**
	 * The Call order tab's post (#564): the location's call order, here
	 * left on the general order, with the Absent and returned card.
	 *
	 * @param array<string, string> $fields The absent fields.
	 * @return array<string, string>
	 */
	private function callOrderPost( array $fields = array() ): array {
		return array(
			'waitcast_action' => CallOrderPage::LOCATION_ACTION,
			'location'        => (string) $this->location,
			'inherit'         => '1',
		) + $fields;
	}

	public function test_the_call_order_tab_saves_whether_operators_may_mark_absent(): void {
		$html = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_CALL ) );
		self::assertMatchesRegularExpression( '/name="absent_marking" value="1"\s*checked/', $html, 'On by default, as Absent always was.' );
		self::assertStringContainsString( 'id="waitcast-location-call-order"', $html );
		self::assertStringContainsString( 'form="waitcast-location-call-order"', $html, 'Save changes posts the tab\'s one form.' );
		self::assertStringNotContainsString( 'name="absent_mode"', $html, 'The return settings moved to the call order (#365).' );
		self::assertStringNotContainsString( 'name="leftover_mode"', $html );

		$redirect = LocationsPage::process( $this->callOrderPost( array( 'absent_marking' => '0' ) ) );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_CALL, array( 'done' => 'order-general' ) ) . '#waitcast-location-call-order', $redirect );
		self::assertFalse( Locations::find( $this->location )['absent_marking'] ?? null, 'The hidden 0 unticks it.' );
		self::assertNull( CallOrder::own( $this->location ), 'The location still follows the general order.' );

		self::assertIsString( LocationsPage::process( $this->callOrderPost() ), 'A form without the field keeps it.' );
		self::assertFalse( Locations::find( $this->location )['absent_marking'] ?? null );

		self::assertIsString( LocationsPage::process( $this->callOrderPost( array( 'absent_marking' => '1' ) ) ) );
		self::assertTrue( Locations::find( $this->location )['absent_marking'] ?? null );
	}

	public function test_the_call_order_tab_saves_whole_names_in_the_absent_tab(): void {
		self::assertFalse( Locations::find( $this->location )['absent_full_names'] ?? null, 'Off by default: lists abbreviate (#204).' );
		$html = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_CALL ) );
		self::assertMatchesRegularExpression( '/name="absent_full_names" value="0">/', $html, 'A hidden 0 before the toggle (#510).' );
		self::assertDoesNotMatchRegularExpression( '/name="absent_full_names" value="1"\s*checked/', $html );

		self::assertIsString( LocationsPage::process( $this->callOrderPost( array( 'absent_full_names' => '1' ) ) ) );
		self::assertTrue( Locations::find( $this->location )['absent_full_names'] ?? null );
		self::assertMatchesRegularExpression( '/name="absent_full_names" value="1"\s*checked/', $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_CALL ) ) );

		self::assertIsString( LocationsPage::process( $this->callOrderPost( array( 'absent_full_names' => '0' ) ) ), 'The hidden 0 unticks it.' );
		self::assertFalse( Locations::find( $this->location )['absent_full_names'] ?? null );
	}

	public function test_the_general_tab_no_longer_carries_the_day_s_end_nor_the_absent_tickets(): void {
		$html = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_GENERAL ) );
		foreach ( array( 'absent_marking', 'absent_full_names', 'day_turnover', 'close_by_operators', 'close_desk_rule', 'waitcast-location-call-order' ) as $field ) {
			self::assertStringNotContainsString( $field, $html, "{$field} moved to another tab (#564)." );
		}

		$redirect = LocationsPage::process(
			array(
				'waitcast_action'    => 'save_general',
				'location'           => (string) $this->location,
				'name'               => 'Reception',
				'active'             => '1',
				'absent_marking'     => '0',
				'day_turnover'       => '04:00',
				'close_by_operators' => '1',
			)
		);
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_GENERAL, array( 'done' => 'saved' ) ), $redirect );
		$row = Locations::find( $this->location );
		self::assertTrue( $row['absent_marking'] ?? null, 'General saves only its own fields.' );
		self::assertSame( '00:00:00', $row['day_turnover'] ?? null );
		self::assertFalse( $row['close_by_operators'] ?? null );
	}

	public function test_the_hours_tab_saves_the_day_turnover_and_refuses_one_off_the_step(): void {
		$hours = $this->hoursPost( array() );
		$html  = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_HOURS ) );
		self::assertStringContainsString( 'name="day_turnover" form="waitcast-location-hours" min="00:00" max="12:00" step="900" required value="00:00"', $html, 'Midnight by default.' );
		self::assertStringContainsString( 'End of the day', $html );

		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'hours' ) ), LocationsPage::process( $hours + array( 'day_turnover' => '04:00' ) ) );
		self::assertSame( '04:00:00', Locations::find( $this->location )['day_turnover'] ?? null );
		self::assertIsString( LocationsPage::process( $hours ), 'A form without the field keeps it.' );
		self::assertSame( '04:00:00', Locations::find( $this->location )['day_turnover'] ?? null );

		self::assertNull( LocationsPage::process( $hours + array( 'day_turnover' => '04:10' ) ) );
		$html = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_HOURS ) );
		self::assertStringContainsString( 'Choose a time from 00:00 to 12:00, in steps of 15 minutes.', $html );
		self::assertStringContainsString( 'value="04:10"', $html, 'A refused value keeps what was typed.' );
		self::assertSame( '04:00:00', Locations::find( $this->location )['day_turnover'] ?? null );
	}

	public function test_the_hours_tab_saves_who_may_close_the_day_and_refuses_an_unknown_rule(): void {
		$hours = $this->hoursPost( array() );
		self::assertIsString( LocationsPage::process( $hours + array( 'close_by_operators' => '1', 'close_desk_rule' => Locations::CLOSE_ANY ) ) );
		$row = Locations::find( $this->location );
		self::assertTrue( $row['close_by_operators'] ?? null );
		self::assertSame( Locations::CLOSE_ANY, $row['close_desk_rule'] ?? null );

		self::assertIsString( LocationsPage::process( $hours + array( 'close_by_operators' => '0' ) ), 'The hidden 0 unticks it.' );
		self::assertFalse( Locations::find( $this->location )['close_by_operators'] ?? null );

		self::assertNull( LocationsPage::process( $hours + array( 'close_desk_rule' => 'nowhere' ) ) );
		$html = $this->render( array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_HOURS ) );
		self::assertStringContainsString( 'Choose from which desk an operator may close the day.', $html );
		self::assertSame( Locations::CLOSE_ANY, Locations::find( $this->location )['close_desk_rule'] ?? null );
	}

	public function test_the_end_of_the_day_and_absent_cards_read_the_order_in_force(): void {
		$day  = array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_HOURS );
		$call = array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_CALL );
		$html = $this->render( $day );
		self::assertMatchesRegularExpression( '/Tickets still waiting at the end of the day:<\/strong>\s*Marked unattended/', $html );
		self::assertStringContainsString( 'Normal queue block of the general call order', $html );
		self::assertStringContainsString( esc_url( LocationsPage::url( $this->location, LocationsPage::TAB_CALL ) ) . '"', $html, 'The link opens the tab, which links to the general order.' );
		self::assertStringContainsString( 'Goes back 2nd', $this->render( $call ), 'The general order\'s Returned block.' );

		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::NORMAL === $block['id'] ) {
				$order['blocks'][ $i ]['leftover'] = Locations::LEFTOVER_CARRY;
			}
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['enabled'] = false;
			}
		}
		CallOrder::saveOwn( $this->location, $order );
		$html = $this->render( $day );
		self::assertMatchesRegularExpression( '/Tickets still waiting at the end of the day:<\/strong>\s*Carried to the next day/', $html );
		self::assertStringContainsString( 'this location&#039;s own call order', $html );
		self::assertStringContainsString( esc_url( LocationsPage::url( $this->location, LocationsPage::TAB_CALL ) ) . '#waitcast-block-normal', $html );
		$html = $this->render( $call );
		self::assertStringContainsString( 'never, the call order leaves Returned out.', $html );
		self::assertStringContainsString( 'Returned block of this location&#039;s own call order, above', $html );
	}
}
