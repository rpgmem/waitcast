<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\OverviewPage;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * WaitCast → Overview (#84): today per location, what needs a look, and who
 * reaches it.
 *
 * @covers \WaitCast\Admin\OverviewPage
 * @covers \WaitCast\Rest\OverviewController
 * @covers \WaitCast\Admin\Documentation
 * @covers \WaitCast\Queue\TicketFigures
 */
final class OverviewPageTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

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

	public function test_operators_on_a_pause_are_counted_beside_the_open_desks(): void {
		$now = time();
		self::assertSame( 0, OverviewPage::locations( $now )[0]['paused'] );
		self::assertIsArray( Shift::choose( get_current_user_id(), $this->desk, $now ) );
		self::assertIsArray( Shift::pause( get_current_user_id(), $now, 'break' ) );
		$row = OverviewPage::locations( $now )[0];
		self::assertSame( array( 0, 1 ), array( $row['desks'], $row['paused'] ) );
		self::assertStringContainsString( '1 operator on a pause', $this->render() );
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
		self::assertStringContainsString( 'section=' . Menu::DEVICES, $lines[1]['url'] );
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

	public function test_needs_a_look_names_a_panel_with_nothing_to_show_today(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		self::assertIsArray( Pairing::claim( $pairing['code'], '203.0.113.7', time() ) );
		$idle  = static fn(): array => array_values(
			array_filter(
				array_column( OverviewPage::attention( OverviewPage::locations( time() ) ), 'text' ),
				static fn( string $text ): bool => str_contains( $text, 'nothing to show today' )
			)
		);
		$found = array_values( array_filter( OverviewPage::attention( OverviewPage::locations( time() ) ), static fn( array $line ): bool => str_contains( $line['text'], 'nothing to show today' ) ) );
		self::assertCount( 1, $found, 'A panel with no item sits on its idle screen (#1042).' );
		self::assertSame( 'Reception, Hall: nothing to show today, so the panel stays on its idle screen.', $found[0]['text'] );
		self::assertStringContainsString( 'section=' . Menu::CONTENT, $found[0]['url'] );

		$item = ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/',
			)
		);
		self::assertIsInt( $item );
		self::assertSame( array(), $idle(), 'An item that plays today clears the line.' );

		self::assertTrue( ContentItems::update( $item, array( 'paused' => true ) ) );
		self::assertCount( 1, $idle(), 'A paused item plays nowhere, so the line is back.' );

		self::assertTrue(
			ContentItems::update(
				$item,
				array(
					'paused'     => false,
					'time_from' => '00:00:00',
					'time_to'   => '00:01:00',
				)
			)
		);
		self::assertSame( array(), $idle(), 'The day, not the hour: an item whose window is not open now still counts.' );

		self::assertTrue( ContentItems::update( $item, array( 'paused' => true ) ) );
		self::assertCount( 1, $idle() );
		$manager = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array(), $idle(), 'Only who manages content is told.' );

		wp_set_current_user( $manager );
		$panel = Devices::where( array( 'location_id' => $this->location ) )[0];
		self::assertTrue( Devices::update( (int) $panel['id'], array( 'revoked_at' => time() ) ) );
		self::assertSame( array(), $idle(), 'A revoked panel shows nothing anywhere.' );
	}

	public function test_a_quiet_day_needs_nothing_and_the_setup_steps_still_show(): void {
		self::assertSame( array(), OverviewPage::attention( OverviewPage::locations( time() ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'waitcast-setup-title', $html, 'No device is paired, so the Getting started card shows.' );
		self::assertStringContainsString( 'data-waitcast-step="panel"', $html );
		self::assertStringContainsString( 'Nothing right now.', $html, 'What is left to set up is no longer a line of Needs a look.' );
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

	public function test_now_shows_each_queue_s_longest_wait_and_what_each_desk_does(): void {
		// The tickets ten minutes back never fall on the day before: render()
		// reads the real clock, so the offset moves instead of $now.
		$this->siteClockAtNoon();
		$now   = time();
		$other = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
			)
		);
		$third = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 3',
			)
		);
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Lima', TicketService::SOURCE_CONSOLE, array(), $now - 600 ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Bia Souza', TicketService::SOURCE_CONSOLE, array(), $now - 300 ) );
		self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Caio Dias', TicketService::SOURCE_CONSOLE, array(), $now - 120 ) );

		$ana = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Operator Ana',
			)
		);
		$bia = self::factory()->user->create(
			array(
				'role'         => Roles::OPERATOR,
				'display_name' => 'Operator Bia',
			)
		);
		self::assertIsArray( Shift::choose( $ana, $this->desk, $now - 60 ) );
		$called = TicketService::callNext( $this->desk, $ana, $now - 60 );
		self::assertIsArray( $called );
		self::assertIsArray( Shift::choose( $bia, $other, $now - 30 ) );
		self::assertIsArray( Shift::pause( $bia, $now - 30, 'break' ) );

		$row = OverviewPage::locations( $now )[0];
		self::assertSame(
			array(
				array(
					'name'     => 'Main',
					'waiting'  => 2,
					'priority' => 0,
					'longest'  => 600,
					'over'     => 0,
					'near'     => 0,
				),
			),
			$row['queues'],
			'The priority ticket went first; the oldest left waits since 600 seconds ago.'
		);
		self::assertSame( array( 'Desk 1', 'Desk 2', 'Desk 3' ), array_column( $row['desk_list'], 'label' ) );
		self::assertSame( array( OverviewPage::DESK_OPEN, 'Operator Ana', $called['code'], $now - 60 ), array( $row['desk_list'][0]['state'], $row['desk_list'][0]['operator'], $row['desk_list'][0]['serving'], $row['desk_list'][0]['serving_since'] ) );
		self::assertSame( array( OverviewPage::DESK_PAUSED, 'Operator Bia', $now - 30, '' ), array( $row['desk_list'][1]['state'], $row['desk_list'][1]['operator'], $row['desk_list'][1]['since'], $row['desk_list'][1]['serving'] ) );
		self::assertSame( OverviewPage::DESK_CLOSED, $row['desk_list'][2]['state'] );

		$html = $this->render();
		self::assertStringContainsString( 'Now at Reception', $html );
		self::assertMatchesRegularExpression( '~<td class="wc-reports-number">\s*10:0[01]\s*</td>~', $html, 'render() reads the clock again, so a second may pass since $now.' );
		self::assertStringContainsString( '<strong>' . $called['code'] . '</strong>', $html );
		self::assertStringContainsString( 'On a pause', $html );
		self::assertStringNotContainsString( 'Caio Dias', $html, 'A ticket shows by its code, never a name.' );
		self::assertStringContainsString( 'data-waitcast-live-url="' . esc_url( rest_url( 'waitcast/v1/overview' ) ) . '"', $html );
	}

	public function test_a_queue_with_nobody_waiting_has_no_longest_wait(): void {
		self::assertSame( array( 0, 0, null, 0, 0 ), array_values( array_diff_key( OverviewPage::locations( time() )[0]['queues'][0], array( 'name' => 0 ) ) ) );
	}

	/**
	 * A queue serving two services: one with a 10-minute target, one with
	 * none, held to the general 30 minutes. Each ticket is issued the given
	 * seconds before `$now`.
	 *
	 * @param int                   $now   Unix UTC timestamp.
	 * @param array<int, list<int>> $waits Service => seconds waited, per ticket.
	 * @return array{0: int, 1: int} The two services.
	 */
	private function targets( int $now, array $waits ): array {
		Settings::update( array( 'wait_target' => 30 ) );
		$queue = (int) Services::find( $this->service )['queue_id'];
		Services::update( $this->service, array( 'wait_target' => 10 ) );
		$other    = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Documents',
				'prefix_general' => 'D',
			)
		);
		$services = array( $this->service, $other );
		foreach ( $waits as $index => $seconds ) {
			foreach ( $seconds as $waited ) {
				self::assertIsArray( TicketService::issue( $services[ $index ], TicketService::TYPE_GENERAL, '', TicketService::SOURCE_CONSOLE, array(), $now - $waited ) );
			}
		}
		return array( $this->service, $other );
	}

	public function test_each_ticket_is_held_to_its_own_service_s_target_or_the_general_one(): void {
		$this->siteClockAtNoon();
		$now = time();
		// 10 min = 600 s, near from 480 s; 30 min = 1800 s, near from 1440 s.
		$this->targets(
			$now,
			array(
				0 => array( 700, 500, 100 ),
				1 => array( 1500, 700 ),
			)
		);
		$queue = OverviewPage::locations( $now )[0]['queues'][0];
		self::assertSame( array( 5, 1, 2 ), array( $queue['waiting'], $queue['over'], $queue['near'] ), '700 s passes 10 min; 500 s nears it; 1500 s nears the general 30 min; 700 s is far from it.' );
	}

	public function test_the_boundaries_of_near_and_past(): void {
		$this->siteClockAtNoon();
		$now = time();
		$this->targets( $now, array( 0 => array( 600, 480, 479, 601 ) ) );
		$queue = OverviewPage::locations( $now )[0]['queues'][0];
		self::assertSame( array( 1, 2 ), array( $queue['over'], $queue['near'] ), 'The target itself is near, a second more is past; 80% is near, a second less is not.' );
	}

	public function test_a_quiet_queue_carries_no_mark(): void {
		$this->siteClockAtNoon();
		$now = time();
		$this->targets( $now, array( 0 => array( 60 ) ) );
		$queue = OverviewPage::locations( $now )[0]['queues'][0];
		self::assertSame( array( 0, 0 ), array( $queue['over'], $queue['near'] ) );
		self::assertStringNotContainsString( 'wc-overview-target', $this->render() );
		self::assertStringNotContainsString( 'past its target', $this->render() );
	}

	public function test_the_screen_and_the_refresh_say_it_in_words_and_needs_a_look_links_to_the_queue(): void {
		$this->siteClockAtNoon();
		// render() reads the clock again, so the waits keep a margin from the edges.
		$now = time();
		$this->targets( $now, array( 0 => array( 900, 540 ) ) );
		foreach ( array( $this->render(), rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/waitcast/v1/overview' ) )->get_data()['today'] ?? '' ) as $html ) {
			self::assertStringContainsString( 'wc-overview-target is-over', $html );
			self::assertStringContainsString( '1 past the target', $html );
			self::assertStringContainsString( '1 near the target', $html, 'Colour is never the only signal.' );
		}
		$attention = OverviewPage::attention( OverviewPage::locations( $now ) );
		self::assertContains(
			array(
				'text' => 'Reception, Main: 1 ticket waits past its target.',
				'url'  => '#waitcast-now-' . $this->location,
			),
			$attention
		);
		self::assertStringContainsString( 'href="#waitcast-now-' . $this->location . '"', OverviewPage::attentionHtml( $attention ) );

		Services::update( $this->service, array( 'wait_target' => 0 ) );
		self::assertSame( 0, OverviewPage::locations( $now )[0]['queues'][0]['over'], 'Back to the general 30 minutes, 900 s is not past it.' );
	}

	public function test_the_refresh_route_prints_both_cards_for_a_reader_of_reports_only(): void {
		$request  = new WP_REST_Request( 'GET', '/waitcast/v1/overview' );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		self::assertIsArray( $data );
		self::assertStringContainsString( 'Now at Reception', $data['today'] );
		self::assertStringContainsString( 'waitcast-setup-title', $data['setup'] );
		self::assertStringNotContainsString( 'Setup:', $data['attention'] );
		self::assertIsInt( $data['at'] );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? '' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_the_getting_started_card_comes_first_while_a_step_is_left(): void {
		$html  = $this->render();
		$setup = strpos( $html, 'waitcast-setup-title' );
		self::assertIsInt( $setup );
		self::assertLessThan( (int) strpos( $html, 'waitcast-today-title' ), $setup, 'The card opens the main column.' );
		self::assertStringContainsString( '<li class="is-done" data-waitcast-step="location">', $html, 'A location exists, so its step reads as done.' );
		self::assertStringContainsString( '<li class="is-todo" data-waitcast-step="panel">', $html );
		self::assertStringContainsString( esc_url( Menu::url( Menu::DEVICES ) ), $html, 'A manager of devices gets the link to their screen.' );
	}

	public function test_a_step_links_only_to_a_screen_the_user_opens(): void {
		$user = self::factory()->user->create();
		get_user_by( 'id', $user )->add_cap( Roles::VIEW_REPORTS );
		wp_set_current_user( $user );
		$html = OverviewPage::setupHtml( \WaitCast\Admin\Documentation::steps() );
		self::assertStringContainsString( 'data-waitcast-step="panel"', $html, 'The steps still show.' );
		self::assertStringNotContainsString( 'Open the screen', $html, 'No step links to a screen the reader cannot open.' );
	}

	public function test_the_card_leaves_once_every_step_is_done(): void {
		$done = array(
			'a' => array(
				'title'  => 'A',
				'help'   => '',
				'done'   => true,
				'screen' => Menu::DEVICES,
			),
		);
		self::assertSame( '', OverviewPage::setupHtml( $done ) );
		$done['b'] = array(
			'title'  => 'B',
			'help'   => '',
			'done'   => false,
			'screen' => Menu::DEVICES,
		);
		$html      = OverviewPage::setupHtml( $done );
		self::assertStringContainsString( '1 step to go.', $html );
	}

	public function test_the_steps_are_read_on_each_view(): void {
		self::assertFalse( \WaitCast\Admin\Documentation::steps()['panel']['done'] );
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		self::assertIsArray( Pairing::claim( $pairing['code'], '203.0.113.7', time() ) );
		self::assertTrue( \WaitCast\Admin\Documentation::steps()['panel']['done'], 'Nothing is stored: the next read sees the paired panel.' );
		self::assertStringContainsString( '<li class="is-done" data-waitcast-step="panel">', $this->render() );
	}
}
