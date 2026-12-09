<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\EmergencyForm;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The emergency notice (#215): who may send it, where it reaches, what a
 * panel is told and the section that sends and ends it.
 *
 * @covers \WaitCast\Panel\Emergency
 * @covers \WaitCast\Admin\EmergencyForm
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Rest\PanelController
 */
final class EmergencyTest extends WP_UnitTestCase {

	private int $location;

	private int $annex;

	private int $panel;

	private string $token;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( Emergency::OPTION );
		delete_option( Messages::OPTION );
		$this->location               = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->annex                  = (int) Locations::insert( array( 'name' => 'Annex' ) );
		[ $this->panel, $this->token ] = $this->pair( $this->location, 'Hall' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * Pair a panel at a location.
	 *
	 * @return array{0: int, 1: string} Id and token.
	 */
	private function pair( int $location, string $label ): array {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return array( (int) $claim['device']['id'], $claim['token'] );
	}

	/**
	 * Ask the panel route.
	 */
	private function poll( string $etag = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/panel' );
		$request->set_header( DeviceAuth::HEADER, $this->token );
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The code of a refusal, or '' when there is none.
	 *
	 * @param mixed $answer What a send answered.
	 */
	private function code( mixed $answer ): string {
		return $answer instanceof WP_Error ? (string) $answer->get_error_code() : '';
	}

	public function test_a_notice_reaches_its_location_as_plain_text_until_its_time(): void {
		$now    = time();
		$notice = Emergency::send( $this->location, 'red', " <b>Leave</b>\n now ", "By the\tstairs <script>x</script>", 10, $now );
		self::assertIsArray( $notice );
		self::assertSame( 'Leave now', $notice['title'] );
		self::assertSame( 'By the stairs', $notice['body'] );
		self::assertSame( get_current_user_id(), $notice['sent_by'] );

		self::assertSame(
			array(
				'id'      => $notice['id'],
				'level'   => 'red',
				'label'   => 'Emergency',
				'repeat'  => true,
				'every'   => 60,
				'speak'   => true,
				'quiet'   => true,
				'title'   => 'Leave now',
				'body'    => 'By the stairs',
				'seconds' => 600,
			),
			Emergency::current( $this->location, $now )
		);
		self::assertNull( Emergency::current( $this->annex, $now ), 'Another location is not told.' );
		self::assertNull( Emergency::current( $this->location, $now + 600 ), 'It leaves when its time is up.' );
		self::assertArrayNotHasKey( Emergency::OPTION, wp_load_alloptions(), 'Not autoloaded.' );
	}

	public function test_every_location_and_the_newer_one_wins(): void {
		$now   = time();
		$local = Emergency::send( $this->location, 'red', 'Local', '', 30, $now );
		$all   = Emergency::send( Emergency::EVERYWHERE, 'red', 'Everyone', '', 5, $now + 1 );
		self::assertIsArray( $local );
		self::assertIsArray( $all );
		self::assertSame( 'Everyone', Emergency::current( $this->location, $now + 1 )['title'] ?? '' );
		self::assertSame( 'Everyone', Emergency::current( $this->annex, $now + 1 )['title'] ?? '' );

		self::assertSame( 'Local', Emergency::current( $this->location, $now + 400 )['title'] ?? '', 'The older one shows again once the newer leaves.' );
		self::assertNull( Emergency::current( $this->annex, $now + 400 ) );

		self::assertTrue( Emergency::end( $this->location, $now + 2 ) );
		self::assertFalse( Emergency::end( $this->location, $now + 2 ), 'Nothing left to end.' );
		self::assertSame( 'Everyone', Emergency::current( $this->location, $now + 2 )['title'] ?? '' );
	}

	public function test_a_new_notice_replaces_its_scope_and_an_expired_one_is_dropped(): void {
		$now = time();
		self::assertIsArray( Emergency::send( $this->location, 'red', 'First', '', 1, $now ) );
		self::assertIsArray( Emergency::send( $this->annex, 'red', 'Annex', '', 5, $now ) );
		self::assertIsArray( Emergency::send( $this->location, 'red', 'Second', '', 5, $now ) );
		self::assertSame( 'Second', Emergency::current( $this->location, $now )['title'] ?? '' );

		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, 'red', 'All', '', 5, $now + 400 ) );
		self::assertSame( array( Emergency::EVERYWHERE ), array_keys( (array) get_option( Emergency::OPTION ) ), 'The expired ones went with the write.' );
	}

	public function test_a_notice_to_chosen_panels_reaches_those_panels_only(): void {
		$now          = time();
		[ $lobby ]    = $this->pair( $this->location, 'Lobby' );
		[ $far ]      = $this->pair( $this->annex, 'Far' );
		$sent         = Emergency::sendToPanels( array( $this->panel, $far, $far, 999999 ), 'orange', 'Smoke', '', 10, $now );
		self::assertIsArray( $sent );
		self::assertSame( 'Smoke', Emergency::current( $this->location, $now, $this->panel )['title'] ?? '' );
		self::assertSame( 'Smoke', Emergency::current( $this->annex, $now, $far )['title'] ?? '', 'A panel of another location may be chosen.' );
		self::assertNull( Emergency::current( $this->location, $now, $lobby ), 'A panel not chosen is not told, though its location is.' );
		self::assertNull( Emergency::current( $this->location, $now ), 'The location itself holds no notice.' );
		self::assertSame(
			array( Emergency::panelScope( $this->panel ), Emergency::panelScope( $far ) ),
			array_keys( Emergency::live( $now ) ),
			'One entry per panel, an unknown panel and a repeat left out.'
		);
		self::assertSame( array( $sent['id'] ), array_values( array_unique( array_column( Emergency::live( $now ), 'id' ) ) ), 'One notice, one id.' );

		// A newer notice of the location wins on its panels, and the older shows again after it.
		Emergency::send( $this->location, 'red', 'Leave', '', 1, $now + 5 );
		self::assertSame( 'Leave', Emergency::current( $this->location, $now + 6, $this->panel )['title'] ?? '' );
		self::assertSame( 'Smoke', Emergency::current( $this->location, $now + 70, $this->panel )['title'] ?? '' );

		self::assertTrue( Emergency::endNotice( $sent['id'], $now + 70 ) );
		self::assertNull( Emergency::current( $this->annex, $now + 70, $far ), 'Ending it ends it on every panel.' );
		self::assertFalse( Emergency::endNotice( $sent['id'], $now + 70 ), 'Nothing left to end.' );
	}

	public function test_a_notice_to_panels_needs_an_active_panel_and_the_capability(): void {
		$now = time();
		self::assertSame( 'waitcast_emergency_panels', $this->code( Emergency::sendToPanels( array(), 'red', 'T', '', 5, $now ) ) );
		self::assertSame( 'waitcast_emergency_panels', $this->code( Emergency::sendToPanels( array( 999999 ), 'red', 'T', '', 5, $now ) ) );
		[ $gone ] = $this->pair( $this->location, 'Gone' );
		self::assertTrue( Pairing::revoke( $gone, get_current_user_id(), $now ) );
		self::assertSame( 'waitcast_emergency_panels', $this->code( Emergency::sendToPanels( array( $gone ), 'red', 'T', '', 5, $now ) ), 'A revoked panel is refused.' );
		self::assertSame( 'waitcast_emergency_level', $this->code( Emergency::sendToPanels( array( $this->panel ), 'blue', 'T', '', 5, $now ) ) );
		self::assertSame( 'waitcast_emergency_title', $this->code( Emergency::sendToPanels( array( $this->panel ), 'red', ' ', '', 5, $now ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 'waitcast_emergency_forbidden', $this->code( Emergency::sendToPanels( array( $this->panel ), 'red', 'T', '', 5, $now ) ) );
		self::assertSame( array(), Emergency::live( $now ) );
	}

	public function test_a_panel_scope_is_read_back_and_only_its_shape_counts(): void {
		self::assertSame( 12, Emergency::panelOf( Emergency::panelScope( 12 ) ) );
		self::assertNull( Emergency::panelOf( 12 ) );
		self::assertNull( Emergency::panelOf( 'panel:x' ) );
		self::assertNull( Emergency::panelOf( 'other:3' ) );
		$now = time();
		update_option(
			Emergency::OPTION,
			array(
				'panel:x'                            => array( 'id' => 'a', 'title' => 'Bad', 'body' => '', 'until' => $now + 60 ),
				Emergency::panelScope( $this->panel ) => array( 'id' => 'b', 'title' => 'Good', 'body' => '', 'until' => $now + 60 ),
			),
			false
		);
		self::assertSame( array( Emergency::panelScope( $this->panel ) ), array_keys( Emergency::live( $now ) ) );
		self::assertTrue( Emergency::end( Emergency::panelScope( $this->panel ), $now ) );
	}

	public function test_what_is_refused(): void {
		$now = time();
		self::assertSame( 'waitcast_emergency_title', $this->code( Emergency::send( $this->location, 'red', '  <b></b> ', '', 5, $now ) ) );
		self::assertSame( 'waitcast_emergency_minutes', $this->code( Emergency::send( $this->location, 'red', 'T', '', 0, $now ) ) );
		self::assertSame( 'waitcast_emergency_minutes', $this->code( Emergency::send( $this->location, 'red', 'T', '', Messages::MINUTES_MAX + 1, $now ) ) );
		self::assertSame( 'waitcast_emergency_location', $this->code( Emergency::send( 9999, 'red', 'T', '', 5, $now ) ) );
		self::assertSame( 'waitcast_emergency_location', $this->code( Emergency::send( -1, 'red', 'T', '', 5, $now ) ) );
		Locations::update( $this->annex, array( 'active' => false ) );
		self::assertSame( 'waitcast_emergency_location', $this->code( Emergency::send( $this->annex, 'red', 'T', '', 5, $now ) ), 'An inactive location is not offered.' );

		$long = Emergency::send( $this->location, 'red', str_repeat( 'a', 200 ), str_repeat( 'b', 400 ), 5, $now );
		self::assertIsArray( $long );
		self::assertSame( Messages::TITLE_MAX, mb_strlen( $long['title'] ) );
		self::assertSame( Messages::BODY_MAX, mb_strlen( $long['body'] ) );
	}

	public function test_each_level_sets_its_name_its_tone_and_the_calls(): void {
		$now      = time();
		$expected = array(
			'green'  => array( false, false, 0, false ),
			'yellow' => array( false, false, 0, false ),
			'orange' => array( true, false, 60, true ),
			'red'    => array( true, true, 60, true ),
			'purple' => array( true, true, 30, true ),
		);
		self::assertSame( array_keys( $expected ), array_keys( Emergency::levels() ), 'Mildest first.' );
		foreach ( $expected as $level => [ $repeat, $quiet, $every, $speak ] ) {
			self::assertIsArray( Emergency::send( $this->location, $level, 'T', '', 5, $now ) );
			$view = Emergency::current( $this->location, $now );
			self::assertIsArray( $view );
			self::assertSame( $level, $view['level'] );
			self::assertSame( Emergency::levels()[ $level ]['label'], $view['label'] );
			self::assertSame( $repeat, $view['repeat'], $level . ' repeat' );
			self::assertSame( $quiet, $view['quiet'], $level . ' quiet' );
			self::assertSame( $every, $view['every'], $level . ' every' );
			self::assertSame( $speak, $view['speak'], $level . ' speak' );
			self::assertNotSame( '', Emergency::levels()[ $level ]['meaning'] );
		}
		self::assertSame( 'waitcast_emergency_level', $this->code( Emergency::send( $this->location, 'blue', 'T', '', 5, $now ) ) );
		self::assertSame( 'waitcast_emergency_level', $this->code( Emergency::send( $this->location, '', 'T', '', 5, $now ) ) );
	}

	public function test_only_who_holds_the_capability_sends_it(): void {
		self::assertTrue( get_role( Roles::MANAGER )->has_cap( Roles::SEND_EMERGENCY ) );
		self::assertFalse( get_role( Roles::OPERATOR )->has_cap( Roles::SEND_EMERGENCY ) );

		$content = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $content )->add_cap( Roles::MANAGE_CONTENT );
		wp_set_current_user( $content );
		$refused = Emergency::send( $this->location, 'red', 'T', '', 5, time() );
		self::assertSame( 'waitcast_emergency_forbidden', $this->code( $refused ), 'Managing content is not enough.' );
		self::assertSame( 403, $refused instanceof WP_Error ? $refused->get_error_data()['status'] : 0 );
		self::assertFalse( get_option( Emergency::OPTION, false ) );
	}

	public function test_a_stored_entry_out_of_shape_is_ignored(): void {
		$now = time();
		update_option(
			Emergency::OPTION,
			array(
				'x'             => array(),
				$this->annex    => 'text',
				$this->location => array(
					'id'    => 'a',
					'title' => 'T',
					'body'  => '',
					'until' => (string) ( $now + 60 ),
				),
				0               => array(
					'id'    => 'b',
					'title' => 'All',
					'body'  => '',
					'until' => $now + 60,
				),
			),
			false
		);
		self::assertSame( array( 0 ), array_keys( Emergency::live( $now ) ) );
		self::assertSame( 'All', Emergency::current( $this->location, $now )['title'] ?? '' );
		self::assertSame( Emergency::DEFAULT_LEVEL, Emergency::current( $this->location, $now )['level'] ?? '', 'A notice stored before levels reads as red.' );
	}

	public function test_the_board_carries_it_and_the_tag_follows_it(): void {
		$device = Devices::find( $this->panel );
		self::assertIsArray( $device );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['emergency'] );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		self::assertSame( 304, $this->poll( $etag )->get_status() );

		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, 'red', 'Leave', 'Now', 5, time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'A notice changes the tag.' );
		self::assertSame( 'Leave', $moved->get_data()['emergency']['title'] );
		self::assertGreaterThan( 0, $moved->get_data()['emergency']['seconds'] );

		[ $later ] = $this->pair( $this->location, 'Later' );
		$device    = Devices::find( $later );
		self::assertIsArray( $device );
		self::assertSame( 'Leave', Board::view( $device, (string) wp_date( 'Y-m-d' ) )['emergency']['title'] ?? '', 'A panel paired while it lasts shows it.' );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		Emergency::end( Emergency::EVERYWHERE, time() );
		self::assertSame( 200, $this->poll( $etag )->get_status(), 'Ending it changes the tag.' );

		$etag = (string) $this->poll()->get_headers()['ETag'];
		self::assertIsArray( Emergency::sendToPanels( array( $this->panel ), 'yellow', 'Here', '', 5, time() ) );
		$moved = $this->poll( $etag );
		self::assertSame( 200, $moved->get_status(), 'A notice to this panel changes its tag.' );
		self::assertSame( 'Here', $moved->get_data()['emergency']['title'] );
		self::assertNull( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['emergency'], 'Another panel of the location is not told.' );
	}

	public function test_the_section_sends_ends_and_says_why(): void {
		$now = time();
		self::assertSame(
			array( 'wc_emergency' => 'sent' ),
			EmergencyForm::process(
				array(
					'location' => (string) $this->annex,
					'level'    => 'yellow',
					'title'    => 'Fire drill',
					'body'     => "Line one\nline two",
					'minutes'  => '15',
				),
				$now
			)
		);
		self::assertSame( 'Line one line two', Emergency::current( $this->annex, $now )['body'] ?? '' );
		self::assertSame( array( 'wc_emergency' => 'sent' ), EmergencyForm::process( array( 'location' => '0', 'level' => 'purple', 'title' => 'All', 'minutes' => '5' ), $now ) );
		self::assertSame( array( 'wc_emergency_error' => 'waitcast_emergency_level' ), EmergencyForm::process( array( 'location' => '0', 'title' => 'All', 'minutes' => '5' ), $now ), 'The level must be chosen.' );
		self::assertSame( array( 'wc_emergency_error' => 'waitcast_emergency_location' ), EmergencyForm::process( array( 'location' => '', 'level' => 'red', 'title' => 'T', 'minutes' => '5' ), $now ), 'Where must be chosen.' );
		self::assertSame( array( 'wc_emergency_error' => 'waitcast_emergency_title' ), EmergencyForm::process( array( 'location' => '0', 'level' => 'red', 'minutes' => '5' ), $now ) );

		$rows = EmergencyForm::rows( $now );
		self::assertSame( array( 'Every location', 'Annex' ), array_column( $rows, 'where' ), 'Every location first.' );
		self::assertSame( array( Emergency::EVERYWHERE, $this->annex ), array_column( $rows, 'scope' ) );

		Locations::delete( $this->annex );
		self::assertSame( array( 'Every location' ), array_column( EmergencyForm::rows( $now ), 'where' ), 'A deleted location is not listed.' );

		self::assertSame(
			array(
				'notice' => 'The notice left the panels.',
				'error'  => '',
			),
			EmergencyForm::feedback( array( 'wc_emergency' => 'ended' ) )
		);
		self::assertSame( 'Give the notice a title.', EmergencyForm::feedback( array( 'wc_emergency_error' => 'waitcast_emergency_title' ) )['error'] );
		self::assertSame(
			array(
				'notice' => '',
				'error'  => '',
			),
			EmergencyForm::feedback( array( 'wc_emergency' => '<x>', 'wc_emergency_error' => array() ) ),
			'An unknown key prints nothing.'
		);
	}

	public function test_the_section_prints_escaped(): void {
		self::assertIsArray( Emergency::send( $this->location, 'red', 'Say "hi" & <go>', '', 5, time() ) );
		$_GET = array( 'wc_emergency_error' => 'waitcast_emergency_title' );
		ob_start();
		EmergencyForm::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		self::assertStringContainsString( 'name="action" value="' . EmergencyForm::SEND_ACTION . '"', $html );
		self::assertStringContainsString( 'name="action" value="' . EmergencyForm::END_ACTION . '"', $html );
		self::assertStringContainsString( 'name="scope" value="' . $this->location . '"', $html );
		self::assertStringContainsString( '<option value="0">Every location</option>', $html );
		self::assertSame( 5, substr_count( $html, 'name="level"' ), 'Every level is offered.' );
		self::assertStringContainsString( 'is-level-purple">Extreme risk</span>', $html );
		self::assertStringContainsString( 'is-level-red">Emergency</span>', $html, 'Showing now names the level.' );
		self::assertStringContainsString( '>Annex</option>', $html );
		self::assertStringContainsString( 'Give the notice a title.', $html );
		self::assertStringContainsString( 'Say &quot;hi&quot; &amp;', $html );
		self::assertStringNotContainsString( '<go>', $html );
		self::assertSame( 1, substr_count( $html, 'End now' ) );
		self::assertSame( 5, substr_count( $html, 'data-wc-listen="' ), 'Each level can be heard (#253).' );
		self::assertStringContainsString( 'data-wc-listen="purple" aria-label="Listen to the Extreme risk tone"', $html );
	}

	public function test_the_section_loads_the_alert_tones(): void {
		EmergencyForm::enqueue();
		self::assertTrue( wp_script_is( 'waitcast-alert-tones' ) );
	}

	public function test_the_actions_and_the_section_check_the_capability_first(): void {
		$content = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $content )->add_cap( Roles::MANAGE_CONTENT );
		wp_set_current_user( $content );
		foreach ( array( 'send', 'end', 'render' ) as $method ) {
			try {
				call_user_func( array( EmergencyForm::class, $method ) );
				self::fail( $method . ' ran without the capability.' );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
	}

	public function test_the_hooks_are_registered(): void {
		EmergencyForm::register();
		self::assertSame( 10, has_action( 'admin_post_' . EmergencyForm::SEND_ACTION, array( EmergencyForm::class, 'send' ) ) );
		self::assertSame( 10, has_action( 'admin_post_' . EmergencyForm::END_ACTION, array( EmergencyForm::class, 'end' ) ) );
	}
}
