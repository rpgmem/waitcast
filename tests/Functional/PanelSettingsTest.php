<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\PanelSettings;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Panel\Config;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * WaitCast → Devices → a panel's configuration (#50).
 *
 * @covers \WaitCast\Admin\PanelSettings
 * @covers \WaitCast\Admin\DevicesPage
 * @covers \WaitCast\Panel\Config
 */
final class PanelSettingsTest extends WP_UnitTestCase {

	private int $location;

	private int $queue;

	private int $panel;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->panel    = $this->device( Devices::KIND_PANEL, $this->location );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$this->resetState();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		$this->resetState();
		parent::tear_down();
	}

	/**
	 * No test sees another's refused form.
	 */
	private function resetState(): void {
		foreach ( array(
			'errors' => array(),
			'old'    => array(),
			'code'   => null,
		) as $name => $value ) {
			$property = new \ReflectionProperty( DevicesPage::class, $name );
			$property->setValue( null, $value );
		}
	}

	/**
	 * A paired device.
	 *
	 * @param string $kind     The kind.
	 * @param int    $location Its location.
	 */
	private function device( string $kind, int $location ): int {
		$pairing = Pairing::create( $kind, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * Print the screen for a query.
	 *
	 * @param array<string, string> $query The GET arguments.
	 */
	private function render( array $query ): string {
		$_GET = $query + array( 'page' => Menu::SLUG, 'section' => Menu::DEVICES );
		ob_start();
		DevicesPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * A full post of the form.
	 *
	 * @param array<string, mixed> $fields Fields to change.
	 * @return array<string, mixed>
	 */
	private function post( array $fields = array() ): array {
		return array_merge(
			array(
				'waitcast_action' => 'save_panel',
				'device'          => (string) $this->panel,
				'layout'          => 'c',
				'orientation'     => 'portrait',
				'accent'          => '#FFFFFF',
				'background'      => '#1d4f9c',
				'next_count'      => '5',
				'repeat'          => '2',
				'highlight'       => '20',
				'names'           => 'show',
				'logo'            => '1',
				'track_title'     => '1',
				'dots_media'      => '1',
				'wake'            => '1',
				'wake_idle'       => '10',
				'queues'          => array( (string) $this->queue ),
			),
			$fields
		);
	}

	/**
	 * The stored configuration.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$device = Devices::find( $this->panel );
		self::assertNotNull( $device );
		return Config::of( $device );
	}

	public function test_only_a_manager_of_devices_saves_with_the_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		try {
			DevicesPage::process( $this->post() );
			self::fail( 'process ran for an operator' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'permission', $e->getMessage() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST = array();
		try {
			DevicesPage::process( $this->post() );
			self::fail( 'process ran without a nonce' );
		} catch ( \WPDieException $e ) {
			self::assertSame( Config::defaults(), $this->stored() );
		}
	}

	public function test_every_setting_saves_and_redirects_to_the_panel(): void {
		$redirect = (string) DevicesPage::process( $this->post() );
		self::assertStringContainsString( 'panel=' . $this->panel, $redirect );
		self::assertStringContainsString( 'done=panel', $redirect );
		$stored = $this->stored();
		self::assertSame( 'c', $stored['layout'] );
		self::assertSame( 'portrait', $stored['orientation'] );
		self::assertSame( '#ffffff', $stored['accent'] );
		self::assertSame( 5, $stored['next_count'] );
		self::assertSame( 2, $stored['repeat'] );
		self::assertSame( 'show', $stored['names'] );
		self::assertTrue( $stored['logo'] );
		self::assertFalse( $stored['clock'], 'an unticked box saves off' );
		self::assertTrue( $stored['dots_media'] );
		self::assertFalse( $stored['dots_posts'] );
		self::assertSame( array( $this->queue ), $stored['queues'] );

		$html = $this->render(
			array(
				'panel' => (string) $this->panel,
				'done'  => 'panel',
			)
		);
		self::assertStringContainsString( 'configuration was saved', $html );
		self::assertMatchesRegularExpression( '/name="layout" value="c"\s+checked/', $html );
		self::assertStringContainsString( 'value="#ffffff"', $html );
		self::assertMatchesRegularExpression( '/name="dots_media" value="1"\s+checked/', $html );
		self::assertDoesNotMatchRegularExpression( '/name="dots_posts" value="1"\s+checked/', $html );
		self::assertStringContainsString( 'Reception', $html );
	}

	public function test_the_queues_are_two_columns_and_none_on_the_right_is_every_queue(): void {
		$other = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Side',
			)
		);
		self::assertNotNull( DevicesPage::process( $this->post() ) );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'This panel', $html, 'the same two columns as an issuer\'s queues (#801)' );
		self::assertStringNotContainsString( 'type="checkbox" name="queues[]"', $html );
		self::assertStringContainsString( '<input type="hidden" name="queues[]" value="' . $this->queue . '">', $html, 'the chosen queue starts on the right' );
		self::assertStringContainsString( '<input type="hidden" name="queues[]" value="' . $other . '" disabled>', $html, 'the other waits on the left, posting nothing' );

		// Nothing on the right posts no queue: every queue.
		$post = $this->post();
		unset( $post['queues'] );
		self::assertNotNull( DevicesPage::process( $post ) );
		$row = Devices::find( $this->panel );
		self::assertIsArray( $row );
		self::assertSame( array(), Config::of( $row )['queues'] );
	}

	public function test_every_setting_sits_in_the_main_column_and_the_side_holds_save_alone(): void {
		$html  = $this->render( array( 'panel' => (string) $this->panel ) );
		$parts = explode( '<aside class="wc-admin-side">', $html );
		self::assertCount( 2, $parts );
		self::assertStringContainsString( 'waitcast-panel-shows-title', $parts[0], 'On the screen is a card of the main column.' );
		$side = explode( '</aside>', $parts[1] )[0];
		self::assertStringNotContainsString( 'name="', $side, 'The side column holds no field.' );
		self::assertStringContainsString( 'type="submit"', $side );
	}

	public function test_turning_off_outside_the_hours_is_on_by_default_and_saves_both_ways(): void {
		self::assertTrue( Config::defaults()['dark_closed'], 'Burn-in protection is on for a new panel (#239).' );
		self::assertTrue( $this->stored()['dark_closed'], 'A panel saved before the setting existed reads it on.' );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'waitcast-panel-protection-title', $html );
		self::assertMatchesRegularExpression( '/name="dark_closed" value="1" aria-describedby="waitcast-panel-dark-closed-help"\s+checked/', $html );
		self::assertStringContainsString( 'can mark the screen', $html, 'The description says what turning it off risks.' );

		self::assertNotNull( DevicesPage::process( $this->post() ) );
		self::assertFalse( $this->stored()['dark_closed'], 'Unticked, it saves off.' );
		self::assertNotNull( DevicesPage::process( $this->post( array( 'dark_closed' => '1' ) ) ) );
		self::assertTrue( $this->stored()['dark_closed'] );

		$refused = Config::save( $this->panel, array( 'dark_closed' => 'yes' ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'dark_closed', $refused->get_error_data()['key'] ?? null );
		self::assertSame( 'Choose one of the options.', PanelSettings::reason( 'dark_closed', $refused ) );
	}

	public function test_the_priority_badge_is_on_by_default_and_saves_both_ways(): void {
		self::assertTrue( Config::defaults()['priority_badge'], 'On for a new panel (#428).' );
		self::assertTrue( $this->stored()['priority_badge'], 'A panel saved before the setting existed reads it on.' );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="priority_badge" value="1" aria-describedby="waitcast-panel-priority-badge-help"\s+checked/', $html );

		self::assertNotNull( DevicesPage::process( $this->post() ) );
		self::assertFalse( $this->stored()['priority_badge'], 'Unticked, it saves off.' );
		self::assertNotNull( DevicesPage::process( $this->post( array( 'priority_badge' => '1' ) ) ) );
		self::assertTrue( $this->stored()['priority_badge'] );

		$refused = Config::save( $this->panel, array( 'priority_badge' => 'yes' ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'priority_badge', $refused->get_error_data()['key'] ?? null );
	}

	public function test_the_service_starts_off_where_it_is_starts_on_and_both_save_both_ways(): void {
		self::assertFalse( Config::defaults()['show_service'], 'A new panel leaves the service out (#589).' );
		self::assertTrue( Config::defaults()['show_place'], 'Where it is shows by default (#589).' );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="show_service" value="1" aria-describedby="waitcast-panel-show-service-help"\s+>/', $html, 'Unticked for a panel that never chose.' );
		self::assertMatchesRegularExpression( '/name="show_place" value="1" aria-describedby="waitcast-panel-show-place-help"\s+checked/', $html );

		self::assertNotNull( DevicesPage::process( $this->post( array( 'show_service' => '1' ) ) ) );
		self::assertTrue( $this->stored()['show_service'] );
		self::assertFalse( $this->stored()['show_place'], 'Unticked, it saves off.' );
		self::assertNotNull( DevicesPage::process( $this->post( array( 'show_place' => '1' ) ) ) );
		self::assertFalse( $this->stored()['show_service'] );
		self::assertTrue( $this->stored()['show_place'] );

		foreach ( array( 'show_service', 'show_place' ) as $key ) {
			$refused = Config::save( $this->panel, array( $key => 'yes' ) );
			self::assertInstanceOf( \WP_Error::class, $refused );
			self::assertSame( $key, $refused->get_error_data()['key'] ?? null );
			self::assertSame( 'Choose one of the options.', PanelSettings::reason( $key, $refused ) );
		}
	}

	public function test_the_highlight_time_saves_and_says_its_range(): void {
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="highlight" min="10" max="120" required value="20"/', $html, 'A new panel highlights a call for 20 seconds (#239).' );
		self::assertNotNull( DevicesPage::process( $this->post( array( 'highlight' => '45' ) ) ) );
		self::assertSame( 45, $this->stored()['highlight'] );

		self::assertNull( DevicesPage::process( $this->post( array( 'highlight' => '5' ) ) ) );
		self::assertSame( 45, $this->stored()['highlight'], 'A refused value changes nothing.' );
		$refused = Config::save( $this->panel, array( 'highlight' => 200 ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'highlight', $refused->get_error_data()['key'] ?? null );
		self::assertSame( 'Use a whole number of seconds from 10 to 120.', PanelSettings::reason( 'highlight', $refused ) );
	}

	public function test_the_new_ticket_alert_saves_both_ways_and_says_its_range(): void {
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="wake_idle" min="10" max="120" step="5" required value="10"/', $html, 'A new panel alerts after 10 idle minutes (#545).' );
		self::assertMatchesRegularExpression( '/name="wake" value="1"\s+checked/', $html, 'The alert is on by default.' );
		self::assertDoesNotMatchRegularExpression( '/name="wake_first" value="1"\s+checked/', $html, 'The day\'s first ticket is off by default.' );

		self::assertNotNull( DevicesPage::process( $this->post( array( 'wake_idle' => '45', 'wake_first' => '1' ) ) ) );
		self::assertSame( 45, $this->stored()['wake_idle'] );
		self::assertTrue( $this->stored()['wake_first'] );
		$post = $this->post();
		unset( $post['wake'] );
		self::assertNotNull( DevicesPage::process( $post ) );
		self::assertFalse( $this->stored()['wake'], 'Unticked is off.' );
		self::assertFalse( $this->stored()['wake_first'] );

		$refused = Config::save( $this->panel, array( 'wake_idle' => 47 ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'Use whole minutes from 10 to 120, in steps of 5.', PanelSettings::reason( 'wake_idle', $refused ) );
	}

	public function test_the_texts_when_nobody_waits_save_plain_and_keep_the_default_when_empty(): void {
		self::assertSame( '', Config::defaults()['idle_title'] );
		self::assertSame( '', Config::defaults()['idle_text'] );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="idle_title" maxlength="40" placeholder="Take a ticket" value=""/', $html, 'Empty, the default shows as the placeholder (#560).' );
		self::assertMatchesRegularExpression( '/name="idle_text" maxlength="80" placeholder="at the issuer nearby to be served" value=""/', $html );

		$title = str_repeat( 'é', 40 );
		self::assertNotNull( DevicesPage::process( $this->post( array( 'idle_title' => $title, 'idle_text' => '  <b>Issuer</b> in room 2  ' ) ) ) );
		self::assertSame( $title, $this->stored()['idle_title'], 'Forty characters fit, counted as characters, not bytes.' );
		self::assertSame( 'Issuer in room 2', $this->stored()['idle_text'], 'Plain text, trimmed.' );

		self::assertSame( 'Room 2', Config::save( $this->panel, array( 'idle_title' => " <i>Room</i> 2\n" ) )['idle_title'] ?? null, 'Saved directly, as the REST route does, it is plain too.' );
		$refused = Config::save( $this->panel, array( 'idle_title' => str_repeat( 'x', 41 ) ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'idle_title', $refused->get_error_data()['key'] ?? null );
		self::assertSame( 'Use at most 40 characters.', PanelSettings::reason( 'idle_title', $refused ) );
		$refused = Config::save( $this->panel, array( 'idle_text' => array( 'x' ) ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'Use at most 80 characters.', PanelSettings::reason( 'idle_text', $refused ) );

		Devices::update( $this->panel, array( 'settings' => (string) wp_json_encode( array( 'idle_text' => str_repeat( 'y', 90 ) ) ) ) );
		self::assertSame( str_repeat( 'y', 80 ), Config::of( (array) Devices::find( $this->panel ) )['idle_text'], 'A stored text too long reads cut.' );

		$this->resetState();
		self::assertNull( DevicesPage::process( $this->post( array( 'idle_title' => str_repeat( 'z', 41 ) ) ) ) );
		self::assertStringContainsString( 'value="' . str_repeat( 'z', 41 ) . '"', $this->render( array( 'panel' => (string) $this->panel ) ), 'A refused text keeps what was typed.' );
	}

	public function test_the_volumes_are_drawn_as_the_sound_card_follow_the_site_when_off_and_save_their_own(): void {
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/<section class="wc-admin-card" aria-labelledby="waitcast-panel-volumes-title" data-wc-sound data-wc-sound-gap="20">/', $html, 'The card is wired as the Sound card (#1021).' );
		self::assertStringContainsString( 'data-wc-sound-target value="' . $this->panel . '"', $html, 'Its tests play on this panel.' );
		self::assertMatchesRegularExpression( '/name="chime_volume_own" value="1" data-wc-sound-own="chime_volume"\s*>/', $html, 'A new panel follows the site: the toggle is off.' );
		self::assertMatchesRegularExpression( '/class="wc-sound-range" type="range" name="chime_volume" data-wc-sound-chime value="90" min="50" max="100" step="1" data-wc-sound-site="90"[^>]*disabled/', $html, 'Off, the slider shows the site\'s value, locked.' );
		self::assertMatchesRegularExpression( '/name="content_volume" data-wc-sound-content value="70" min="30" max="80"/', $html );
		self::assertMatchesRegularExpression( '/name="stream_volume" data-wc-sound-stream value="45" min="15" max="80"/', $html );
		self::assertSame( 2, substr_count( $html, 'class="wc-btn wc-btn-neutral wc-btn-inline wc-sound-test"' ), 'Test for the chime and the content; a stream has none, as on the Sound card.' );
		self::assertStringNotContainsString( 'type="number" name="chime_volume"', $html );

		self::assertNotNull( DevicesPage::process( $this->post( array( 'chime_volume_own' => '1', 'chime_volume' => '60', 'content_volume_own' => '1', 'content_volume' => '40', 'stream_volume' => '60' ) ) ) );
		self::assertSame( 60, $this->stored()['chime_volume'] );
		self::assertSame( 40, $this->stored()['content_volume'] );
		self::assertNull( $this->stored()['stream_volume'], 'A slider whose toggle is off follows the site, whatever it posted.' );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertMatchesRegularExpression( '/name="chime_volume_own" value="1" data-wc-sound-own="chime_volume"\s+checked/', $html );
		self::assertMatchesRegularExpression( '/name="chime_volume" data-wc-sound-chime value="60"/', $html );
		self::assertDoesNotMatchRegularExpression( '/name="chime_volume" data-wc-sound-chime value="60"[^>]*disabled/', $html, 'On, the slider is free.' );
		self::assertMatchesRegularExpression( '/name="stream_volume" data-wc-sound-stream value="40"[^>]*data-wc-sound-site="45"/', $html, 'The site\'s 45, shown at the panel chime\'s cap of 40, as the panel plays it.' );
		self::assertStringContainsString( '<span data-wc-sound-show="cap">40</span>', $html, 'The cap the panel\'s chime allows.' );

		self::assertNull( DevicesPage::process( $this->post( array( 'chime_volume_own' => '1', 'chime_volume' => '60', 'content_volume_own' => '1', 'content_volume' => '50' ) ) ), 'The content stays 20 points below the chime.' );
		self::assertSame( 40, $this->stored()['content_volume'], 'A refused value changes nothing.' );
		$refused = Config::save( $this->panel, array( 'stream_volume' => 10 ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'Use a whole number from 15 to 80, or leave it empty. The content and the streams stay below the chime.', PanelSettings::reason( 'stream_volume', $refused ) );
		self::assertSame( 'Use a whole number from 50 to 100, or leave it empty. The content and the streams stay below the chime.', PanelSettings::reason( 'chime_volume', $refused ) );
		self::assertSame( 'Use a whole number from 30 to 80, or leave it empty. The content and the streams stay below the chime.', PanelSettings::reason( 'content_volume', $refused ) );

		self::assertNotNull( DevicesPage::process( $this->post() ) );
		self::assertNull( $this->stored()['chime_volume'], 'Every toggle off: the panel follows the site again.' );
	}

	public function test_no_queue_ticked_means_every_queue(): void {
		$post = $this->post();
		unset( $post['queues'] );
		self::assertNotNull( DevicesPage::process( $post ) );
		self::assertSame( array(), $this->stored()['queues'] );
	}

	public function test_a_refused_value_names_its_field_and_keeps_the_form(): void {
		$other  = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue  = (int) Queues::insert(
			array(
				'location_id' => $other,
				'name'        => 'Elsewhere',
			)
		);
		$cases  = array(
			'accent'     => array( 'accent' => '#1d4f9d' ),
			'background' => array( 'background' => 'blue' ),
			'next_count' => array( 'next_count' => '11' ),
			'repeat'     => array( 'repeat' => '-1' ),
			'highlight'  => array( 'highlight' => '121' ),
			'queues'     => array( 'queues' => array( (string) $queue ) ),
			'layout'     => array( 'layout' => 'zz' ),
			'names'      => array( 'names' => 'loud' ),
			'wake_idle'  => array( 'wake_idle' => '12' ),
			'idle_title' => array( 'idle_title' => str_repeat( 'x', 41 ) ),
			'idle_text'  => array( 'idle_text' => str_repeat( 'x', 81 ) ),
		);
		foreach ( $cases as $field => $change ) {
			$this->resetState();
			self::assertNull( DevicesPage::process( $this->post( $change ) ), $field );
			$html = $this->render( array( 'panel' => (string) $this->panel ) );
			self::assertStringContainsString( 'id="waitcast-panel-' . $field . '-error"', $html, $field );
			self::assertSame( Config::defaults(), $this->stored(), $field );
		}
		$this->resetState();
		DevicesPage::process( $this->post( array( 'accent' => '#1d4f9d' ) ) );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'contrast at least', $html );
		self::assertStringContainsString( 'value="#1d4f9d"', $html, 'the typed colour is kept' );
		self::assertMatchesRegularExpression( '/name="layout" value="c"\s+checked/', $html );
	}

	public function test_an_issuer_a_revoked_panel_or_an_unknown_id_is_refused(): void {
		$issuer  = $this->device( Devices::KIND_ISSUER, $this->location );
		$revoked = $this->device( Devices::KIND_PANEL, $this->location );
		Pairing::revoke( $revoked, 1, time() );
		foreach ( array( $issuer, $revoked, 999999 ) as $id ) {
			$this->resetState();
			self::assertNull( DevicesPage::process( $this->post( array( 'device' => (string) $id ) ) ) );
			self::assertStringContainsString( 'not an active panel', $this->render( array() ) );
			$html = $this->render( array( 'panel' => (string) $id ) );
			self::assertStringContainsString( 'not an active panel', $html );
			self::assertStringNotContainsString( 'name="waitcast_action" value="save_panel"', $html );
		}
	}

	public function test_the_list_links_active_panels_only(): void {
		$issuer = $this->device( Devices::KIND_ISSUER, $this->location );
		$html   = $this->render( array() );
		self::assertStringContainsString( 'panel=' . $this->panel, $html );
		self::assertStringNotContainsString( 'panel=' . $issuer . '"', $html );
	}

	public function test_a_filtered_layout_is_offered_by_its_id(): void {
		$file = get_temp_dir() . 'waitcast-layout-e.php';
		file_put_contents( $file, '<div></div>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture layout.
		$add = static fn( array $layouts ): array => $layouts + array( 'e' => $file );
		add_filter( 'waitcast_panel_layouts', $add );
		try {
			self::assertSame( 'Layout "e"', PanelSettings::layouts()['e'] );
			self::assertNotNull( DevicesPage::process( $this->post( array( 'layout' => 'e' ) ) ) );
			self::assertSame( 'e', $this->stored()['layout'] );
		} finally {
			remove_filter( 'waitcast_panel_layouts', $add );
			wp_delete_file( $file );
		}
	}

	public function test_names_are_escaped(): void {
		Queues::update( $this->queue, array( 'name' => 'Main "A" & B' ) );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'Main &quot;A&quot; &amp; B', $html );
	}

	public function test_the_names_default_and_the_logo_say_where_they_are_set(): void {
		update_option( Settings::OPTION, array( 'panel_names' => true ) + Settings::all() );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'Default (now always, abbreviated)', $html );
		self::assertStringContainsString( 'The logo (Settings → General)', $html );
		self::assertStringContainsString( 'The default is set in Devices → Panel defaults.', $html );

		update_option( Settings::OPTION, array( 'panel_names' => false ) + Settings::all() );
		$html = $this->render( array( 'panel' => (string) $this->panel ) );
		self::assertStringContainsString( 'Default (now never)', $html );
		self::assertStringNotContainsString( 'now always', $html );
	}
}
