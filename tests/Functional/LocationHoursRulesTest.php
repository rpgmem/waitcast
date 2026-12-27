<?php
/**
 * A location's hours, closed days and holidays at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\LocationHours;
use WaitCast\Admin\LocationsPage;
use WaitCast\Database\Schema;
use WaitCast\Model\Closures;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WP_UnitTestCase;

/**
 * What the hours tab of a location (#916) answers at its edges: each action
 * reaches its handler, the week runs in the site's order and holds seven
 * days, a stored time shows as hours and minutes, the closed days are this
 * location's from today on, a day outside the week is never saved, and each
 * refusal names its field.
 *
 * @covers \WaitCast\Admin\LocationHours
 */
final class LocationHoursRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		delete_option( Holidays::OPTION );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->other    = (int) Locations::insert( array( 'name' => 'Library' ) );
	}

	/**
	 * Run an action and keep its errors.
	 *
	 * @param string               $action The action.
	 * @param array<string, mixed> $post   The post.
	 * @return array{0: string|null, 1: array<string, string>}
	 */
	private function process( string $action, array $post ): array {
		$errors = array();
		$url    = LocationHours::process( $action, $this->location, $post, $errors );
		return array( $url, $errors );
	}

	/**
	 * An open day.
	 *
	 * @param string $last The last issue.
	 * @return array<string, string>
	 */
	private function open( string $last = '11:30' ): array {
		return array(
			'open'       => '1',
			'opens'      => '08:00',
			'last_issue' => $last,
			'closes'     => '12:00',
		);
	}

	/**
	 * A closed day of a location.
	 *
	 * @param int    $location The location.
	 * @param string $day      The day.
	 */
	private function closure( int $location, string $day ): int {
		return (int) Closures::insert(
			array(
				'location_id' => $location,
				'day'         => $day,
				'label'       => 'Inventory',
			)
		);
	}

	public function test_each_action_reaches_its_handler_and_another_reaches_none(): void {
		self::assertNull( $this->process( 'fake-action', array() )[0] );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'hours' ) ), $this->process( 'save_hours', array( 'hours' => array() ) )[0] );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'closure-added' ) ), $this->process( 'add_closure', array( 'day' => '2031-01-02' ) )[0] );
		self::assertSame( LocationsPage::url( $this->location, LocationsPage::TAB_HOURS, array( 'done' => 'closure-deleted' ) ), $this->process( 'delete_closure', array() )[0] );
		self::assertSame( LocationsPage::url( 0, '', array( 'done' => 'holiday-added' ) ), $this->process( 'add_holiday', array( 'day' => '2031-01-02', 'kind' => Holidays::KINDS[0] ) )[0] );
		self::assertSame( LocationsPage::url( 0, '', array( 'done' => 'holiday-deleted' ) ), $this->process( 'delete_holiday', array( 'day' => '2031-01-02' ) )[0] );
	}

	public function test_the_week_runs_in_the_sites_order_from_sunday_by_default(): void {
		delete_option( 'start_of_week' );
		self::assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( LocationHours::weekdays() ) );
		self::assertSame( 'Sunday', LocationHours::weekdays()[0] );
		update_option( 'start_of_week', 1 );
		self::assertSame( array( 1, 2, 3, 4, 5, 6, 0 ), array_keys( LocationHours::weekdays() ) );
	}

	public function test_a_week_holds_seven_days_posted_or_stored(): void {
		self::assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( LocationHours::week( $this->location, 0, null ) ) );
		$posted = LocationHours::week( $this->location, 0, array( 2 => $this->open() ) );
		self::assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( $posted ) );
		self::assertTrue( $posted[2]['open'] );
		self::assertFalse( $posted[3]['open'] );
	}

	public function test_a_stored_time_shows_as_hours_and_minutes(): void {
		self::assertSame( array(), LocationHours::saveWeek( $this->location, 0, array( 2 => $this->open() ) ) );
		$day = LocationHours::hours( $this->location )[2];
		self::assertSame( array( true, '08:00', '11:30', '12:00' ), array( $day['open'], $day['opens'], $day['last_issue'], $day['closes'] ) );
	}

	public function test_hours_posted_by_another_form_are_not_the_weeks(): void {
		$old = array(
			'waitcast_action' => 'add_closure',
			'hours'           => array( 2 => $this->open() ),
		);
		self::assertFalse( LocationHours::hours( $this->location, $old )[2]['open'] );
		$old['waitcast_action'] = 'save_hours';
		self::assertTrue( LocationHours::hours( $this->location, $old )[2]['open'] );
	}

	public function test_a_day_outside_the_week_is_never_saved(): void {
		$week = array(
			-1 => $this->open(),
			2  => $this->open(),
			7  => $this->open(),
		);
		self::assertSame( array(), LocationHours::saveWeek( $this->location, 0, $week ) );
		self::assertSame( array( 2 ), array_map( 'intval', array_column( OpeningHours::rows( $this->location, 0 ), 'weekday' ) ) );
	}

	public function test_a_last_issue_after_closing_names_its_own_reason(): void {
		self::assertSame( array( 2 => 'The last issue must come after opening and no later than closing.' ), LocationHours::saveWeek( $this->location, 0, array( 2 => $this->open( '13:00' ) ) ) );
		self::assertSame( array( 2 => 'Use times such as 08:00.' ), LocationHours::saveWeek( $this->location, 0, array( 2 => array( 'open' => '1' ) + array( 'opens' => 'fake' ) + $this->open() ) ) );
	}

	public function test_the_closed_days_are_this_locations_from_today_on(): void {
		$today = (string) wp_date( 'Y-m-d' );
		$this->closure( $this->location, (string) wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		$first = $this->closure( $this->location, $today );
		$this->closure( $this->location, '2031-01-02' );
		$this->closure( $this->other, '2031-01-03' );
		$rows = LocationHours::upcomingClosures( $this->location );
		self::assertSame( array( $today, '2031-01-02' ), array_column( $rows, 'day' ) );
		self::assertSame( $first, $rows[0]['id'] );
	}

	public function test_the_holidays_name_no_ffc_screen_when_the_list_is_the_plugins(): void {
		self::assertFalse( LocationHours::holidays()['ffc'] );
		self::assertSame( '', LocationHours::holidays()['ffc_url'] );
	}

	public function test_while_ffc_keeps_the_holidays_a_holiday_is_refused_with_that_reason(): void {
		require_once dirname( __DIR__ ) . '/fixtures/ffc/date-blocking-service.php';
		add_filter( 'waitcast_ffc_active', '__return_true', 20 );
		try {
			self::assertSame( array( 'form' => 'The holidays are kept in Free Form Certificate while it is active.' ), $this->process( 'add_holiday', array( 'day' => '2031-01-02', 'kind' => Holidays::KINDS[0] ) )[1] );
		} finally {
			remove_filter( 'waitcast_ffc_active', '__return_true', 20 );
		}
	}

	public function test_a_day_closed_elsewhere_can_be_closed_here_and_each_refusal_names_its_field(): void {
		$this->closure( $this->other, '2031-01-02' );
		self::assertSame( array(), $this->process( 'add_closure', array( 'day' => '2031-01-02' ) )[1] );
		self::assertSame( array( 'day' => 'This day is already closed.' ), $this->process( 'add_closure', array( 'day' => '2031-01-02' ) )[1] );
		self::assertSame(
			array( 'label' => 'Use up to 100 characters.' ),
			$this->process(
				'add_closure',
				array(
					'day'   => '2031-01-03',
					'label' => str_repeat( 'a', 101 ),
				)
			)[1]
		);
		self::assertSame( array( 'day' => 'Choose a date.' ), $this->process( 'add_closure', array( 'day' => 'fake-day' ) )[1] );
	}

	public function test_a_closed_day_is_deleted_only_when_named_and_this_locations(): void {
		global $wpdb;
		$table = Schema::table( Schema::CLOSURES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the fixture needs id 1, whatever ran before.
		$wpdb->delete( $table, array( 'id' => 1 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a fixture row in the plugin's own table.
		$wpdb->insert(
			$table,
			array(
				'id'          => 1,
				'location_id' => $this->location,
				'day'         => '2031-01-02',
				'label'       => '',
			)
		);
		$this->process( 'delete_closure', array() );
		self::assertNotNull( Closures::find( 1 ), 'A post that names no closed day deletes none.' );
		$elsewhere = $this->closure( $this->other, '2031-01-03' );
		$this->process( 'delete_closure', array( 'closure' => (string) $elsewhere ) );
		self::assertNotNull( Closures::find( $elsewhere ) );
		$this->process( 'delete_closure', array( 'closure' => '1' ) );
		self::assertNull( Closures::find( 1 ) );
	}

	public function test_each_refused_holiday_names_its_field(): void {
		$this->process( 'add_holiday', array( 'day' => '2031-01-02', 'kind' => Holidays::KINDS[0] ) );
		self::assertSame( array( 'holiday.day' => 'This day is already a holiday.' ), $this->process( 'add_holiday', array( 'day' => '2031-01-02', 'kind' => Holidays::KINDS[0] ) )[1] );
		self::assertSame( array( 'holiday.kind' => 'Choose a holiday or an optional holiday.' ), $this->process( 'add_holiday', array( 'day' => '2031-01-03', 'kind' => 'fake-kind' ) )[1] );
		self::assertSame(
			array( 'holiday.label' => 'Use up to 100 characters.' ),
			$this->process(
				'add_holiday',
				array(
					'day'   => '2031-01-03',
					'kind'  => Holidays::KINDS[0],
					'label' => str_repeat( 'a', 101 ),
				)
			)[1]
		);
		self::assertSame( array( 'holiday.day' => 'Choose a date.' ), $this->process( 'add_holiday', array( 'day' => 'fake-day' ) )[1] );
	}
}
