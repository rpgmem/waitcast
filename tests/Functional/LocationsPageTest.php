<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\LocationsPage;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WP_UnitTestCase;

/**
 * WaitCast → Locations (#44): the list, a location's general tab, its hours
 * and closed days, and who reaches any of it.
 *
 * @covers \WaitCast\Admin\LocationsPage
 */
final class LocationsPageTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'start_of_week', 1 );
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
		$_GET = $query + array( 'page' => LocationsPage::SLUG );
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
		$hours = LocationsPage::hours( $this->location );
		self::assertTrue( $hours[1]['open'] );
		self::assertSame( '07:30', $hours[1]['opens'] );
		self::assertFalse( $hours[2]['open'] );
		self::assertSame( LocationsPage::DEFAULT_HOURS['opens'], $hours[2]['opens'] );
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
		$closures = LocationsPage::upcomingClosures( $this->location );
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
		self::assertSame( array(), LocationsPage::upcomingClosures( $this->location ) );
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
		self::assertMatchesRegularExpression( '/<th scope="row">\s*<label>\s*<input[^>]+>\s*Monday/', $html, 'The week starts on the site\'s first day.' );
	}

	public function test_an_unknown_location_shows_the_list_with_a_warning(): void {
		$html = $this->render( array( 'location' => '999999' ) );
		self::assertStringContainsString( 'This location no longer exists.', $html );
		self::assertStringContainsString( 'All locations', $html );
	}

	public function test_the_entry_joins_the_waitcast_menu_and_its_style_loads_there_only(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		LocationsPage::menu();
		$entry = array_values( array_filter( $submenu[ ContentPage::SLUG ], static fn( array $item ): bool => LocationsPage::SLUG === $item[2] ) );
		self::assertCount( 1, $entry );
		self::assertSame( Roles::MANAGE_LOCATIONS, $entry[0][1] );
		self::assertNotFalse( has_action( 'load-' . get_plugin_page_hookname( LocationsPage::SLUG, ContentPage::SLUG ), array( LocationsPage::class, 'handle' ) ) );

		wp_styles()->queue = array();
		LocationsPage::enqueue( 'toplevel_page_' . ContentPage::SLUG );
		self::assertFalse( wp_style_is( 'waitcast-admin' ) );
		LocationsPage::enqueue( get_plugin_page_hookname( LocationsPage::SLUG, ContentPage::SLUG ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
	}
}
