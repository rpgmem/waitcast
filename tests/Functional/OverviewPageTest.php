<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\OverviewPage;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * WaitCast → Overview (#84): today per location, what needs a look, and who
 * reaches it.
 *
 * @covers \WaitCast\Admin\OverviewPage
 */
final class OverviewPageTest extends WP_UnitTestCase {

	private int $location;

	private int $service;

	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		$this->desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * Print the screen.
	 */
	private function render(): string {
		ob_start();
		OverviewPage::render();
		return (string) ob_get_clean();
	}

	public function test_a_location_shows_who_waits_the_desks_and_the_day_so_far(): void {
		$now = time();
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana', TicketService::SOURCE_CONSOLE ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Bia', TicketService::SOURCE_CONSOLE ) );
		Locations::insert(
			array(
				'name'   => 'Closed annex',
				'active' => false,
			)
		);

		$rows = OverviewPage::locations( $now );
		self::assertCount( 1, $rows, 'An inactive location is left out.' );
		self::assertSame( 'Reception', $rows[0]['name'] );
		self::assertTrue( $rows[0]['issuing'] );
		self::assertNull( $rows[0]['next'] );
		self::assertSame( 2, $rows[0]['waiting'] );
		self::assertSame( 1, $rows[0]['priority'] );
		self::assertSame( 0, $rows[0]['desks'] );
		self::assertSame( 0, $rows[0]['finished'] );
		self::assertNull( $rows[0]['wait_mean'] );

		self::assertTrue( Desks::take( $this->desk, get_current_user_id(), $now, Shift::dayStart( $now ) ) );
		self::assertSame( 1, OverviewPage::locations( $now )[0]['desks'] );
	}

	public function test_a_desk_left_open_on_an_earlier_day_does_not_count(): void {
		$now = time();
		self::assertTrue( Desks::take( $this->desk, get_current_user_id(), Shift::dayStart( $now ) - HOUR_IN_SECONDS, 0 ) );
		self::assertSame( 0, OverviewPage::locations( $now )[0]['desks'] );
	}

	public function test_needs_a_look_names_waiting_without_a_desk_and_the_devices_with_warnings(): void {
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana', TicketService::SOURCE_CONSOLE ) );
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Totem', 1, time() );
		self::assertIsArray( $pairing );
		self::assertIsArray( Pairing::claim( $pairing['code'], '203.0.113.7', time() ) );

		$lines = OverviewPage::attention( OverviewPage::locations( time() ) );
		self::assertSame( 'Reception: 1 ticket waits and no desk is open.', $lines[0]['text'] );
		self::assertSame( '', $lines[0]['url'] );
		self::assertSame( 'Reception: 1 device needs a look.', $lines[1]['text'] );
		self::assertStringContainsString( 'page=' . DevicesPage::SLUG, $lines[1]['url'] );
		self::assertStringContainsString( 'attention=1', $lines[1]['url'] );
		self::assertStringContainsString( 'location=' . $this->location, $lines[1]['url'] );

		$html = $this->render();
		self::assertStringContainsString( 'Reception: 1 ticket waits and no desk is open.', $html );
		self::assertStringContainsString( 'attention=1', $html );
	}

	public function test_a_line_links_only_to_a_screen_the_user_opens(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		self::assertIsArray( Pairing::claim( $pairing['code'], '203.0.113.7', time() ) );
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $user )->add_cap( Roles::VIEW_REPORTS );
		wp_set_current_user( $user );

		$lines = OverviewPage::attention( OverviewPage::locations( time() ) );
		self::assertSame( 'Reception: 1 device needs a look.', $lines[0]['text'] );
		self::assertSame( '', $lines[0]['url'], 'Without the devices capability the line is text.' );
		self::assertSame( array( 'Reports' ), array_column( OverviewPage::links(), 'title' ) );
	}

	public function test_a_quiet_day_needs_nothing_and_the_setup_steps_still_show(): void {
		self::assertSame( array(), OverviewPage::attention( OverviewPage::locations( time() ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'Setup:', $html, 'No device is paired, so setup is not done.' );
		self::assertStringContainsString( 'waitcast-documentation#waitcast-doc-start', $html );
		self::assertStringContainsString( 'Reception', $html );
		self::assertSame( array( 'Content', 'Locations', 'Devices', 'Reports' ), array_column( OverviewPage::links(), 'title' ) );
	}

	public function test_names_are_escaped_and_no_location_asks_for_one(): void {
		global $wpdb;
		$wpdb->update( Schema::table( Schema::LOCATIONS ), array( 'name' => 'Hall <b>"A"</b>' ), array( 'id' => $this->location ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a name the model would accept, set past its cache.
		wp_cache_flush();
		$html = $this->render();
		self::assertStringContainsString( 'Hall &lt;b&gt;&quot;A&quot;&lt;/b&gt;', $html );
		self::assertStringNotContainsString( '<b>"A"</b>', $html );

		Locations::delete( $this->location );
		self::assertStringContainsString( 'No active location yet.', $this->render() );
	}

	public function test_without_the_reports_capability_the_screen_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		ob_start();
		try {
			OverviewPage::render();
			self::fail( 'The screen printed for an operator.' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'permission', $e->getMessage() );
		} finally {
			self::assertSame( '', (string) ob_get_clean() );
		}
	}

	public function test_the_entry_comes_first_in_the_menu_and_its_assets_load_there_only(): void {
		global $submenu;
		$submenu = array( ContentPage::SLUG => array( array( 'Content', Roles::MANAGE_CONTENT, ContentPage::SLUG, 'Content' ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		OverviewPage::menu();
		$entries = array_values( $submenu[ ContentPage::SLUG ] );
		self::assertSame( OverviewPage::SLUG, $entries[0][2], 'First, so the menu opens on it.' );
		self::assertSame( Roles::VIEW_REPORTS, $entries[0][1] );

		wp_styles()->queue = array();
		OverviewPage::enqueue( 'toplevel_page_' . ContentPage::SLUG );
		self::assertFalse( wp_style_is( 'waitcast-admin' ) );
		OverviewPage::enqueue( get_plugin_page_hookname( OverviewPage::SLUG, ContentPage::SLUG ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
	}
}
