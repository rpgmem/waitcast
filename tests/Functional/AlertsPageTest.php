<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\AlertsPage;
use WaitCast\Admin\Menu;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WP_UnitTestCase;

/**
 * The Alerts section (#286): one form for a message and an emergency
 * notice, what is on the air, the recent alerts, who sees what, and the
 * redirects of the old sections.
 *
 * @covers \WaitCast\Admin\AlertsPage
 * @covers \WaitCast\Admin\Menu
 */
final class AlertsPageTest extends WP_UnitTestCase {

	private int $reception;

	private int $annex;

	private int $hall;

	private int $side;

	private int $door;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Messages::OPTION );
		delete_option( Emergency::OPTION );
		delete_option( AlertsPage::RECENT_OPTION );
		$_GET            = array();
		$this->reception = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->annex     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->hall      = $this->pair( $this->reception, 'Hall' );
		$this->side      = $this->pair( $this->reception, 'Side' );
		$this->door      = $this->pair( $this->annex, 'Door' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function pair( int $location, string $label ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * A user who holds one capability only.
	 */
	private function holder( string $cap ): void {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $user )->add_cap( $cap );
		wp_set_current_user( $user );
	}

	private function render(): string {
		ob_start();
		AlertsPage::render();
		return (string) ob_get_clean();
	}

	public function test_a_message_goes_to_a_location_and_single_panels(): void {
		$now = time();
		self::assertSame(
			array( 'wc_alert' => 'message' ),
			AlertsPage::process(
				array(
					'kind'    => 'message',
					'where'   => array( 'location:' . $this->reception, 'panel:' . $this->door, 'panel:x', array() ),
					'level'   => 'red',
					'title'   => 'Water',
					'body'    => "Line one\nline two",
					'minutes' => '15',
				),
				$now
			)
		);
		foreach ( array( $this->hall, $this->side, $this->door ) as $panel ) {
			self::assertSame( 'Water', Messages::current( $panel, $now )['title'] ?? '', 'Panel ' . $panel );
		}
		self::assertSame( 15 * MINUTE_IN_SECONDS, Messages::current( $this->hall, $now )['seconds'] ?? 0 );
		self::assertSame( array(), Emergency::live( $now ), 'A message is never a notice, whatever level was posted.' );

		self::assertSame( array( 'wc_alert' => 'message' ), AlertsPage::process( array( 'kind' => 'nope', 'where' => array( 'all' ), 'title' => 'Every', 'minutes' => 'other', 'minutes_custom' => '7' ), $now ) );
		self::assertSame( 7 * MINUTE_IN_SECONDS, Messages::current( $this->door, $now )['seconds'] ?? 0, 'Other takes the typed minutes; an unknown kind is a message.' );
	}

	public function test_an_emergency_goes_to_a_mix_of_places_as_one_notice(): void {
		$now = time();
		self::assertSame(
			array( 'wc_alert' => 'emergency' ),
			AlertsPage::process(
				array(
					'kind'    => 'emergency',
					'where'   => array( 'location:' . $this->reception, 'panel:' . $this->hall, 'panel:' . $this->door ),
					'level'   => 'orange',
					'title'   => 'Storm',
					'minutes' => '30',
				),
				$now
			)
		);
		self::assertSame( array( $this->reception, Emergency::panelScope( $this->door ) ), array_keys( Emergency::live( $now ) ) );
		$rows = AlertsPage::live( $now );
		self::assertCount( 1, $rows, 'One notice, one row.' );
		self::assertSame( array( 'Reception', 'Annex · Door' ), $rows[0]['where'] );
		self::assertSame( 'Alert', $rows[0]['label'] );
	}

	public function test_a_send_says_why_it_was_refused(): void {
		$now = time();
		self::assertSame( array( 'wc_alert_error' => 'waitcast_alert_where' ), AlertsPage::process( array( 'kind' => 'message', 'title' => 'T', 'minutes' => '5' ), $now ) );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_alert_where' ), AlertsPage::process( array( 'kind' => 'message', 'where' => 'all', 'title' => 'T', 'minutes' => '5' ), $now ) );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_message_title' ), AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'minutes' => '5' ), $now ) );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_message_minutes' ), AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'T', 'minutes' => 'other', 'minutes_custom' => '241' ), $now ) );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_emergency_level' ), AlertsPage::process( array( 'kind' => 'emergency', 'where' => array( 'all' ), 'title' => 'T', 'minutes' => '15' ), $now ), 'The level must be chosen.' );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_emergency_where' ), AlertsPage::process( array( 'kind' => 'emergency', 'where' => array( 'location:999' ), 'level' => 'red', 'title' => 'T', 'minutes' => '15' ), $now ) );

		$this->holder( Roles::MANAGE_CONTENT );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_emergency_forbidden' ), AlertsPage::process( array( 'kind' => 'emergency', 'where' => array( 'all' ), 'level' => 'red', 'title' => 'T', 'minutes' => '15' ), $now ), 'Managing content is not enough for an emergency.' );
		self::assertSame( array(), Emergency::live( $now ) );
		self::assertSame( array(), AlertsPage::recent( time() ), 'A refused alert is not remembered.' );

		self::assertSame( 'Choose where the alert shows.', AlertsPage::feedback( array( 'wc_alert_error' => 'waitcast_alert_where' ) )['error'] );
		self::assertSame( 'Give the notice a title.', AlertsPage::feedback( array( 'wc_alert_error' => 'waitcast_emergency_title' ) )['error'] );
		self::assertSame( 'The alert left the panels.', AlertsPage::feedback( array( 'wc_alert' => 'ended' ) )['notice'] );
		self::assertSame(
			array(
				'notice' => '',
				'error'  => '',
			),
			AlertsPage::feedback( array( 'wc_alert' => '<x>', 'wc_alert_error' => array() ) ),
			'An unknown key prints nothing.'
		);
	}

	public function test_on_the_air_lists_each_alert_once_emergencies_first(): void {
		$now = time();
		self::assertIsArray( Messages::send( array( $this->hall, $this->side ), 'Lunch', '', 60, 'waitcast', $now ) );
		self::assertIsArray( Messages::send( array( $this->door ), 'Door', '', 5, 'waitcast', $now ) );
		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, 'purple', 'Leave', '', 120, $now ) );

		$rows = AlertsPage::live( $now );
		self::assertSame( array( 'emergency', 'message', 'message' ), array_column( $rows, 'kind' ) );
		self::assertSame( array( 'Leave', 'Door', 'Lunch' ), array_column( $rows, 'title' ), 'Then by when each ends.' );
		self::assertSame( array( 'Every location' ), $rows[0]['where'] );
		self::assertSame( array( 'Annex · Door' ), $rows[1]['where'], 'A lone panel is named.' );
		self::assertSame( array( 'Reception, every panel' ), $rows[2]['where'], 'Every panel of a location reads as the location.' );
		self::assertSame( 3, AlertsPage::count( $now ) );

		$this->holder( Roles::MANAGE_CONTENT );
		self::assertSame( array( false, true, true ), array_column( AlertsPage::live( $now ), 'can_end' ), 'Each kind is ended by its own capability.' );
	}

	public function test_end_now_takes_an_alert_off_every_panel_it_reached(): void {
		$now = time();
		self::assertIsArray( Messages::send( array( $this->hall, $this->door ), 'Lunch', '', 60, 'waitcast', $now ) );
		$notice = Emergency::sendTo( false, array( $this->annex ), array( $this->hall ), 'red', 'Leave', '', 60, $now );
		self::assertIsArray( $notice );
		$message = Messages::current( $this->hall, $now )['id'] ?? '';

		self::assertSame( array( 'wc_alert' => 'ended' ), AlertsPage::stop( array( 'kind' => 'message', 'id' => $message ), $now ) );
		self::assertSame( array(), Messages::live( $now ) );

		$this->holder( Roles::MANAGE_CONTENT );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_emergency_forbidden' ), AlertsPage::stop( array( 'kind' => 'emergency', 'id' => $notice['id'] ), $now ) );
		self::assertCount( 2, Emergency::live( $now ) );
		$this->holder( Roles::SEND_EMERGENCY );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_message_forbidden' ), AlertsPage::stop( array( 'kind' => 'message', 'id' => 'x' ), $now ) );
		self::assertSame( array( 'wc_alert' => 'ended' ), AlertsPage::stop( array( 'kind' => 'emergency', 'id' => $notice['id'] ), $now ) );
		self::assertSame( array(), Emergency::live( $now ) );
	}

	public function test_the_recent_alerts_are_kept_once_newest_first(): void {
		$now = time();
		for ( $i = 1; $i <= AlertsPage::RECENT_MAX + 1; $i++ ) {
			AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'T' . $i, 'minutes' => '5' ), $now );
		}
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'T3', 'minutes' => '5' ), $now );
		AlertsPage::process( array( 'kind' => 'emergency', 'where' => array( 'all' ), 'level' => 'yellow', 'title' => ' <b>Drill</b> ', 'body' => 'x', 'minutes' => '15' ), $now );

		$recent = AlertsPage::recent( $now );
		self::assertSame( array( 'Drill', 'T3', 'T6', 'T5', 'T4' ), array_column( $recent, 'title' ) );
		self::assertSame(
			array(
				'kind'  => 'emergency',
				'level' => 'yellow',
				'title' => 'Drill',
				'body'  => 'x',
				'sent'  => $now,
			),
			$recent[0]
		);
		self::assertSame( '', $recent[1]['level'] );
		self::assertFalse( wp_load_alloptions()[ AlertsPage::RECENT_OPTION ] ?? false, 'Not autoloaded.' );

		update_option( AlertsPage::RECENT_OPTION, array( 'x', array( 'kind' => 'other', 'title' => 'T', 'sent' => $now ), array( 'kind' => 'emergency', 'title' => 'Old', 'sent' => $now ), array( 'kind' => 'message', 'title' => 'Undated' ) ) );
		self::assertSame( array( array( 'kind' => 'emergency', 'level' => Emergency::DEFAULT_LEVEL, 'title' => 'Old', 'body' => '', 'sent' => $now ) ), AlertsPage::recent( $now ), 'Read leniently; an undated one is past the window.' );
	}

	public function test_recent_keeps_an_alert_fifteen_days_from_its_last_send(): void {
		$sent = time() - 10 * DAY_IN_SECONDS;
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Lunch', 'minutes' => '5' ), $sent );
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Break', 'minutes' => '5' ), $sent );
		$limit = $sent + AlertsPage::RECENT_DAYS * DAY_IN_SECONDS;

		self::assertSame( array( 'Break', 'Lunch' ), array_column( AlertsPage::recent( $limit ), 'title' ), 'Still there on the fifteenth day.' );
		self::assertSame( array(), AlertsPage::recent( $limit + 1 ), 'Gone after it.' );

		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Lunch', 'minutes' => '5' ), $sent + DAY_IN_SECONDS );
		self::assertSame( array( 'Lunch' ), array_column( AlertsPage::recent( $limit + 1 ), 'title' ), 'Sending it again starts its fifteen days again.' );
	}

	public function test_delete_takes_one_alert_off_recent_by_its_kind(): void {
		$now = time();
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Lunch', 'minutes' => '5' ), $now );
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Break', 'minutes' => '5' ), $now );
		AlertsPage::process( array( 'kind' => 'emergency', 'where' => array( 'all' ), 'level' => 'yellow', 'title' => 'Drill', 'minutes' => '15' ), $now );

		self::assertSame(
			array( 'wc_alert' => 'forgotten' ),
			AlertsPage::drop(
				array(
					'kind'  => 'message',
					'level' => '',
					'title' => 'Lunch',
					'body'  => '',
				)
			)
		);
		self::assertSame( array( 'Drill', 'Break' ), array_column( AlertsPage::recent( time() ), 'title' ) );
		self::assertFalse( wp_load_alloptions()[ AlertsPage::RECENT_OPTION ] ?? false, 'Still not autoloaded.' );

		AlertsPage::drop( array( 'kind' => 'emergency', 'level' => 'red', 'title' => 'Drill', 'body' => '' ) );
		self::assertSame( array( 'Drill', 'Break' ), array_column( AlertsPage::recent( time() ), 'title' ), 'Another level is another alert.' );

		$content = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $content )->add_cap( Roles::MANAGE_CONTENT );
		wp_set_current_user( $content );
		self::assertSame( array( 'wc_alert_error' => 'waitcast_emergency_forbidden' ), AlertsPage::drop( array( 'kind' => 'emergency', 'level' => 'yellow', 'title' => 'Drill', 'body' => '' ) ) );
		self::assertSame( array( 'Drill', 'Break' ), array_column( AlertsPage::recent( time() ), 'title' ), 'A refused delete keeps the list.' );
	}

	public function test_the_tree_lists_every_active_location_with_its_panels(): void {
		$empty = (int) Locations::insert( array( 'name' => 'Basement' ) );
		$tree  = AlertsPage::tree();
		self::assertSame( array( 'Annex', 'Basement', 'Reception' ), array_column( $tree, 'name' ) );
		self::assertSame( $empty, $tree[1]['id'] );
		self::assertSame( array(), $tree[1]['panels'], 'A location without a panel stays: a notice reaches the panels paired later.' );
		self::assertSame( array( 'Hall', 'Side' ), array_column( $tree[2]['panels'], 'label' ) );
	}

	public function test_the_section_prints_escaped_with_both_kinds_for_a_manager(): void {
		self::assertIsArray( Emergency::send( $this->reception, 'red', 'Say "hi" & <go>', '', 5, time() ) );
		AlertsPage::process( array( 'kind' => 'message', 'where' => array( 'all' ), 'title' => 'Again', 'body' => 'B "q"', 'minutes' => '5' ), time() );
		$_GET = array( 'wc_alert_error' => 'waitcast_alert_where' );
		$html = $this->render();

		self::assertStringContainsString( 'name="action" value="' . AlertsPage::SEND_ACTION . '"', $html );
		self::assertStringContainsString( 'name="action" value="' . AlertsPage::END_ACTION . '"', $html );
		self::assertStringContainsString( 'name="kind" value="message"  checked=\'checked\'', $html );
		self::assertStringContainsString( 'name="kind" value="emergency"', $html );
		self::assertStringContainsString( 'value="all" data-wc-alerts-all', $html );
		self::assertStringContainsString( 'value="location:' . $this->reception . '"', $html );
		self::assertStringContainsString( 'value="panel:' . $this->door . '"', $html );
		self::assertStringContainsString( 'Reception, every panel (2)', $html );
		self::assertSame( 5, substr_count( $html, 'name="level"' ) - substr_count( $html, 'type="hidden" name="level"' ), 'Every level is offered.' );
		self::assertStringContainsString( 'name="action" value="' . AlertsPage::FORGET_ACTION . '"', $html, 'Recent offers Delete.' );
		self::assertStringContainsString( 'type="hidden" name="body" value="B &quot;q&quot;"', $html );
		self::assertSame( 5, substr_count( $html, 'data-wc-listen="' ), 'Each level can be heard (#253).' );
		self::assertStringContainsString( 'name="minutes" value="5"  checked', str_replace( "checked='checked'", 'checked', $html ) );
		self::assertSame( 1, substr_count( $html, 'name="minutes" value="120"' ), 'Each preset once, whichever kinds offer it.' );
		self::assertStringContainsString( 'Choose where the alert shows.', $html );
		self::assertStringContainsString( 'Say &quot;hi&quot; &amp;', $html );
		self::assertStringNotContainsString( '<go>', $html );
		self::assertSame( 2, substr_count( $html, 'End now' ) );
		self::assertStringContainsString( 'data-title="Again" data-body="B &quot;q&quot;"', $html, 'Recent offers Use again.' );
		self::assertStringContainsString( 'Use alerts sparingly', $html );
	}

	public function test_a_content_manager_sees_messages_only(): void {
		self::assertIsArray( Emergency::send( $this->reception, 'red', 'Live notice', '', 5, time() ) );
		$this->holder( Roles::MANAGE_CONTENT );
		self::assertSame( array( 'message' ), AlertsPage::kinds() );
		$html = $this->render();
		self::assertStringNotContainsString( 'name="kind" value="emergency"', $html );
		self::assertStringNotContainsString( 'name="level"', $html );
		self::assertStringNotContainsString( 'data-wc-alerts-all', $html );
		self::assertStringContainsString( 'Live notice', $html, 'What is on the air shows anyway.' );
		self::assertStringNotContainsString( 'End now', $html, 'Without its capability it cannot be ended.' );
		self::assertStringNotContainsString( 'name="minutes" value="120"', $html );

		$this->holder( Roles::SEND_EMERGENCY );
		self::assertSame( array( 'emergency' ), AlertsPage::kinds() );
		self::assertStringContainsString( 'name="kind" value="emergency"  checked=\'checked\'', $this->render() );
	}

	public function test_without_a_location_there_is_nothing_to_send_to(): void {
		Locations::delete( $this->reception );
		Locations::delete( $this->annex );
		self::assertStringContainsString( 'No location is active yet.', $this->render() );
	}

	public function test_the_actions_and_the_section_check_the_capability_first(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		foreach ( array( 'send', 'end', 'forget', 'render' ) as $method ) {
			try {
				call_user_func( array( AlertsPage::class, $method ) );
				self::fail( $method . ' ran without the capability.' );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
	}

	public function test_the_actions_need_their_nonce(): void {
		$_REQUEST = array();
		foreach ( array( 'send', 'end', 'forget' ) as $method ) {
			try {
				call_user_func( array( AlertsPage::class, $method ) );
				self::fail( $method . ' ran without its nonce.' );
			} catch ( \WPDieException $e ) {
				self::assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_the_hooks_and_the_assets(): void {
		AlertsPage::register();
		self::assertSame( 10, has_action( 'admin_post_' . AlertsPage::SEND_ACTION, array( AlertsPage::class, 'send' ) ) );
		self::assertSame( 10, has_action( 'admin_post_' . AlertsPage::END_ACTION, array( AlertsPage::class, 'end' ) ) );
		self::assertSame( 10, has_action( 'admin_post_' . AlertsPage::FORGET_ACTION, array( AlertsPage::class, 'forget' ) ) );
		AlertsPage::enqueue();
		self::assertTrue( wp_script_is( 'waitcast-alert-tones' ) );
		self::assertTrue( wp_script_is( 'waitcast-admin-alerts' ) );
	}

	public function test_the_old_sections_open_alerts(): void {
		foreach ( array( 'messages', 'emergency', Menu::ALERTS ) as $section ) {
			$_GET['section'] = $section;
			self::assertSame( Menu::ALERTS, Menu::current(), $section );
		}
		$this->holder( Roles::SEND_EMERGENCY );
		self::assertSame( array( Menu::ALERTS ), Menu::allowed(), 'Either capability opens it.' );
		self::assertSame( Roles::SEND_EMERGENCY, Menu::held( Menu::sections()[ Menu::ALERTS ]['cap'] ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertNull( Menu::held( Menu::sections()[ Menu::ALERTS ]['cap'] ) );
	}

	public function test_the_menu_counts_what_is_on_the_air(): void {
		$_GET['section'] = Menu::ALERTS;
		ob_start();
		Menu::render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'wc-admin-menu-badge', $html );

		self::assertIsArray( Messages::send( array( $this->hall ), 'Lunch', '', 60, 'waitcast', time() ) );
		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, 'green', 'Watch', '', 60, time() ) );
		ob_start();
		Menu::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( '<span class="wc-admin-menu-badge" title="2 on the air"><span aria-hidden="true">2</span>', $html );
	}
}
