<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ConsolePage;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\Menu;
use WaitCast\Admin\SettingsPage;
use WaitCast\Privacy\Encryption;
use WaitCast\Panel\Voice;
use WaitCast\Content\Posts;
use WaitCast\Devices\DevicePage;
use WaitCast\Settings;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * WaitCast → Settings: who reaches it, what it saves, and what the key card
 * says without ever printing a secret.
 *
 * @covers \WaitCast\Admin\SettingsPage
 * @covers \WaitCast\Settings
 */
final class SettingsPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		// The Settings API keeps its notices in a global that outlives a test,
		// so a refusal one test provokes would be read by the next one.
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with no notice.
		// Drop what an earlier test registered, too: WordPress keeps the first
		// registration of a handle, so a screen's enqueue must not be answered
		// by another test's (#643); since #774 each shared script is declared
		// once, in its owner.
		AssetQueues::reset( false );
	}

	public function tear_down(): void {
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	/**
	 * The screen as an administrator sees one tab of it.
	 *
	 * @param string|null $tab The `tab` query argument, or none.
	 */
	private function content(): string {
		ob_start();
		ContentPage::render();
		return (string) ob_get_clean();
	}

	private function screen( ?string $tab = null ): string {
		if ( null === $tab ) {
			unset( $_GET['section'] );
		} else {
			$_GET['section'] = $tab;
		}
		ob_start();
		SettingsPage::render();
		return (string) ob_get_clean();
	}

	public function test_the_sound_card_test_call_normalises_a_chime_file_like_a_panel(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['section'] = SettingsPage::TAB_PANELS;
		SettingsPage::enqueue();

		self::assertTrue( wp_script_is( 'waitcast-panel-voice' ) );
		self::assertSame( array( Voice::TONES, Voice::LOUDNESS ), wp_scripts()->registered[ Voice::SCRIPT ]->deps, 'The test plays a chime file as a panel does (#318), and the red tone (#321).' );
	}

	public function test_the_setting_is_registered_for_options_php_with_its_sanitizer(): void {
		SettingsPage::registerSetting();
		$registered = get_registered_settings();
		self::assertArrayHasKey( Settings::OPTION, $registered );
		self::assertSame( SettingsPage::GROUP, $registered[ Settings::OPTION ]['group'] );
		self::assertFalse( $registered[ Settings::OPTION ]['show_in_rest'] );

		// The save options.php performs once its nonce and capability pass.
		update_option( Settings::OPTION, array( 'seen_interval' => '30', 'issue_rate' => '999', 'panel_names' => 'on', 'wait_target' => '999', 'survey' => '1', 'other' => 'x' ) );
		self::assertSame(
			array(
				'seen_interval' => Settings::SEEN_INTERVAL_MIN,
				'issue_rate'    => Settings::ISSUE_RATE_MAX,
				'book_rate'     => Settings::BOOK_RATE_DEFAULT,
				'revoke_idle'   => Settings::REVOKE_IDLE_DEFAULT,
				'panel_names'   => true,
				'call_desk'     => '',
				'call_alone'    => '',
				'wake_text'     => '',
				'chime'         => '',
				'post_image'    => 0,
				'dark_mode'     => 'off',
				'logo'          => 0,
				'logo_source'   => Settings::LOGO_SITE,
				'pause_reasons' => Settings::defaultPauseReasons(),
				'forward_reasons' => array(),
				'wait_target'   => Settings::WAIT_TARGET_MAX,
				'survey'          => true,
				'weather_minutes' => Settings::WEATHER_MINUTES_DEFAULT,
				'call_volume'     => Settings::CHIME_VOLUME_DEFAULT,
				'content_volume'  => Settings::CONTENT_VOLUME_DEFAULT,
				'stream_volume'   => Settings::STREAM_VOLUME_DEFAULT,
				'loading_logo'    => false,
				'follow_accent'   => Settings::FOLLOW_ACCENT_DEFAULT,
				'console_wake'    => false,
			),
			get_option( Settings::OPTION )
		);
		unregister_setting( SettingsPage::GROUP, Settings::OPTION );
	}

	public function test_a_post_without_the_values_keeps_what_is_stored(): void {
		Settings::update( array( 'issue_rate' => 12 ) );
		self::assertSame( 12, SettingsPage::sanitize( 'not an array' )['issue_rate'] );
		self::assertSame( 12, SettingsPage::sanitize( array( 'seen_interval' => 120 ) )['issue_rate'] );
		self::assertSame( 120, SettingsPage::sanitize( array( 'seen_interval' => 120 ) )['seen_interval'] );
	}

	public function test_the_names_checkbox_posts_a_hidden_zero_so_unticking_saves(): void {
		Settings::update( array( 'panel_names' => true ) );
		self::assertTrue( Settings::panelNames() );
		self::assertFalse( SettingsPage::sanitize( array( 'panel_names' => '0' ) )['panel_names'] );
		self::assertTrue( SettingsPage::sanitize( array( 'panel_names' => '1' ) )['panel_names'] );
		self::assertTrue( SettingsPage::sanitize( array( 'seen_interval' => 120 ) )['panel_names'], 'Absent keeps what is stored.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->screen( SettingsPage::TAB_PANELS );
		self::assertMatchesRegularExpression( '/name="waitcast_settings\[panel_names\]" value="0">\s*<label[^>]*>\s*<input[^>]*name="waitcast_settings\[panel_names\]" value="1"\s+checked/', $html );
	}

	public function test_the_screen_prints_the_form_the_card_and_no_secret(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'seen_interval' => 300, 'issue_rate' => 9 ) );
		$form = $this->screen( SettingsPage::TAB_DEVICES );

		self::assertStringContainsString( 'action="' . admin_url( 'options.php' ) . '"', $form );
		self::assertStringContainsString( "name='option_page' value='waitcast'", $form );
		self::assertStringContainsString( 'name="_wpnonce"', $form );
		self::assertStringContainsString( 'name="waitcast_settings[seen_interval]" value="300"', $form );
		self::assertStringContainsString( 'name="waitcast_settings[issue_rate]" value="9"', $form );
		self::assertStringContainsString( 'form="waitcast-settings"', $form, 'Save in the side column posts the settings form.' );

		$html = $this->screen( SettingsPage::TAB_GENERAL );
		self::assertStringContainsString( 'id="waitcast-privacy"', $html, 'The key sits under a Privacy heading.' );
		self::assertStringContainsString( '<section class="wc-admin-card" id="waitcast-key"', $html, 'The old address lands on the card.' );
		self::assertLessThan( strpos( $html, 'id="waitcast-privacy"' ), strpos( $html, '</form>' ), 'The card is outside the settings form, so Save never posts it.' );
		self::assertMatchesRegularExpression( '/<textarea[^>]*data-wc-key-line[^>]*>/', $html );
		$state = SettingsPage::keyState( Encryption::keyStatus() );
		self::assertMatchesRegularExpression( '/<span class="wc-admin-badge is-' . ( $state['configured'] ? 'success' : 'warning' ) . '" data-wc-key-badge>' . preg_quote( esc_html( $state['badge'] ), '/' ) . '<\/span>/', $html, 'The card\'s title says whether a key is configured.' );
		self::assertStringContainsString( '<p class="wc-admin-state-title">' . esc_html( $state['title'] ) . '</p>', $html );
		self::assertDoesNotMatchRegularExpression( '/<textarea[^>]*data-wc-key-line[^>]*name=/', $html, 'The suggested key is never a form field.' );
		self::assertDoesNotMatchRegularExpression( '/<textarea[^>]*name=[^>]*data-wc-key-line/', $html );
		self::assertStringNotContainsString( wp_salt( 'secure_auth' ), $html );
		if ( defined( Encryption::KEY_CONSTANT ) ) {
			self::assertStringNotContainsString( (string) constant( Encryption::KEY_CONSTANT ), $html );
		}
		self::assertStringContainsString( Encryption::PREVIOUS_CONSTANT, $html, 'The rotation steps name both constants.' );
	}

	public function test_the_screen_prints_the_settings_notices_itself(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_settings_error( Settings::OPTION, 'waitcast_test', 'A refused value.' );
		$html = $this->screen();
		self::assertStringContainsString( 'A refused value.', $html, 'outside Settings, WordPress does not print them' );
		self::assertLessThan( strpos( $html, 'wc-admin-layout' ), strpos( $html, 'A refused value.' ), 'above the cards' );
	}

	public function test_the_card_says_where_the_key_comes_from(): void {
		$salt = SettingsPage::keyState( array( 'own' => false, 'previous' => false, 'ignored' => array() ) );
		self::assertSame( 'warning', $salt['level'] );
		self::assertFalse( $salt['configured'] );
		self::assertSame( 'Not configured', $salt['badge'] );
		self::assertSame( 'No own key is configured.', $salt['title'] );
		self::assertCount( 1, $salt['lines'] );
		self::assertStringContainsString( 'secure_auth', $salt['lines'][0] );

		$own = SettingsPage::keyState( array( 'own' => true, 'previous' => false, 'ignored' => array() ) );
		self::assertSame( 'success', $own['level'] );
		self::assertTrue( $own['configured'] );
		self::assertSame( 'Configured', $own['badge'] );
		self::assertSame( 'The plugin\'s own key is configured.', $own['title'] );
		self::assertStringContainsString( Encryption::KEY_CONSTANT, $own['lines'][0] );

		$rotating = SettingsPage::keyState( array( 'own' => true, 'previous' => true, 'ignored' => array() ) );
		self::assertSame( 'success', $rotating['level'] );
		self::assertCount( 2, $rotating['lines'] );
		self::assertStringContainsString( '30 days', $rotating['lines'][1] );

		$short = SettingsPage::keyState( array( 'own' => false, 'previous' => false, 'ignored' => array( Encryption::KEY_CONSTANT ) ) );
		self::assertSame( 'warning', $short['level'] );
		self::assertSame( 'Not configured', $short['badge'], 'A key too short is not a key.' );
		self::assertSame( 'The key in wp-config.php is too short to be used.', $short['title'] );
		self::assertStringContainsString( 'at least 32 characters', $short['lines'][1] );

		$short_previous = SettingsPage::keyState( array( 'own' => true, 'previous' => false, 'ignored' => array( Encryption::PREVIOUS_CONSTANT ) ) );
		self::assertSame( 'warning', $short_previous['level'], 'An ignored constant is always worth a look.' );
		self::assertSame( 'Configured', $short_previous['badge'], 'The own key is still in use.' );
	}

	public function test_the_hooks_are_registered(): void {
		SettingsPage::register();
		self::assertSame( 10, has_action( 'admin_init', array( SettingsPage::class, 'registerSetting' ) ) );
		self::assertFalse( has_action( 'admin_menu', array( SettingsPage::class, 'menu' ) ), 'Admin\\Menu prints the page.' );
	}

	public function test_the_call_phrases_and_the_chime_save_and_empty_means_the_default(): void {
		$chime = home_url( '/wp-content/uploads/bell.mp3' );
		$clean = SettingsPage::sanitize(
			array(
				'call_desk'  => ' Senha <b>{{ticket}}</b>, {{counter}} ',
				'call_alone' => 'Senha {{ticket}}',
				'wake_text'  => ' Fila <b>aberta</b> ' . str_repeat( 'a', Voice::PHRASE_MAX ),
				'chime'      => $chime,
			)
		);
		self::assertSame( mb_substr( 'Fila aberta ' . str_repeat( 'a', Voice::PHRASE_MAX ), 0, Voice::PHRASE_MAX ), $clean['wake_text'], 'The alert text is plain and cut, never refused: it needs no token (#545).' );
		self::assertSame( 'Senha {{ticket}}, {{counter}}', $clean['call_desk'] );
		self::assertSame( 'Senha {{ticket}}', $clean['call_alone'] );
		self::assertSame( $chime, $clean['chime'] );
		self::assertSame( array(), get_settings_errors( Settings::OPTION ) );

		Settings::update( $clean );
		$cleared = SettingsPage::sanitize(
			array(
				'call_desk' => '',
				'chime'     => '',
			)
		);
		self::assertSame( '', $cleared['call_desk'] );
		self::assertSame( '', $cleared['chime'] );
		self::assertSame( 'Senha {{ticket}}', $cleared['call_alone'], 'An absent field keeps what is stored.' );
	}

	public function test_a_refused_phrase_or_chime_keeps_the_stored_one_and_says_why(): void {
		$chime = home_url( '/bell.mp3' );
		Settings::update(
			array(
				'call_desk'  => 'Senha {{ticket}}, {{counter}}',
				'call_alone' => 'Senha {{ticket}}',
				'chime'      => $chime,
			)
		);
		$clean = SettingsPage::sanitize(
			array(
				'call_desk'  => 'No token, {{counter}}',
				'call_alone' => '{{ticket}} ' . str_repeat( 'a', Voice::PHRASE_MAX ),
				'chime'      => 'https://elsewhere.example/bell.mp3',
			)
		);
		self::assertSame( 'Senha {{ticket}}, {{counter}}', $clean['call_desk'] );
		self::assertSame( 'Senha {{ticket}}', $clean['call_alone'] );
		self::assertSame( $chime, $clean['chime'] );
		$codes = array_column( get_settings_errors( Settings::OPTION ), 'code' );
		self::assertSame( array( 'waitcast_call_desk', 'waitcast_call_alone', 'waitcast_chime' ), $codes );
	}

	public function test_the_screen_prints_the_voice_fields_with_the_defaults_as_placeholders(): void {
		Settings::update( array( 'call_alone' => 'Senha "{{ticket}}"' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( 'name="waitcast_settings[call_desk]" value="" placeholder="Ticket {{ticket}}, {{counter}}"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[call_alone]" value="Senha &quot;{{ticket}}&quot;"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[chime]"', $html );
	}

	public function test_the_volumes_keep_their_ranges_and_the_content_twenty_points_below_the_chime(): void {
		$defaults = Settings::sanitize( array() );
		self::assertSame( 90, $defaults['call_volume'], 'The stored key keeps its name; it holds the chime alone (#320).' );
		self::assertSame( 70, $defaults['content_volume'], 'The content defaults to 20 points below the chime (#320).' );

		$cases = array(
			// chime, content posted => chime, content kept.
			array( 90, 70, 90, 70 ),
			array( 90, 80, 90, 70 ),
			array( 100, 80, 100, 80 ),
			array( 100, 90, 100, 80 ),
			array( 70, 60, 70, 50 ),
			array( 50, 50, 50, 30 ),
			array( 30, 20, 50, 30 ),
			array( 120, 10, 100, 30 ),
			array( 'loud', 'x', 90, 70 ),
			array( 55, 'x', 55, 35 ),
		);
		foreach ( $cases as [ $call, $content, $call_kept, $content_kept ] ) {
			$clean = Settings::sanitize(
				array(
					'call_volume'    => $call,
					'content_volume' => $content,
				)
			);
			self::assertSame( array( $call_kept, $content_kept ), array( $clean['call_volume'], $clean['content_volume'] ), var_export( array( $call, $content ), true ) );
			self::assertLessThanOrEqual( $clean['call_volume'] - Settings::CONTENT_GAP, $clean['content_volume'] );
		}

		// Lowering the call alone lowers the stored content with it.
		Settings::update( array( 'call_volume' => 90, 'content_volume' => 70 ) );
		self::assertSame( 55, SettingsPage::sanitize( array( 'call_volume' => '75' ) )['content_volume'] );
		self::assertSame( 70, Settings::contentVolume(), 'Nothing is stored by a sanitize alone.' );
		Settings::update( array( 'call_volume' => 60 ) );
		self::assertSame( array( 60, 40 ), array( Settings::chimeVolume(), Settings::contentVolume() ) );
		self::assertSame( array( 30, 30, 75, 80 ), array( Settings::contentCap( 40 ), Settings::contentCap( 50 ), Settings::contentCap( 95 ), Settings::contentCap( 110 ) ) );
	}

	public function test_the_streams_volume_keeps_its_range_and_the_content_s_distance_from_the_chime(): void {
		self::assertSame( 45, Settings::sanitize( array() )['stream_volume'], 'About 4 dB under the content\'s default (#1015).' );
		$cases = array(
			// chime, streams posted => streams kept.
			array( 90, 45, 45 ),
			array( 90, 15, 15 ),
			array( 90, 14, 15 ),
			array( 90, 70, 70 ),
			array( 90, 71, 70 ),
			array( 100, 80, 80 ),
			array( 100, 81, 80 ),
			array( 60, 60, 40 ),
			array( 50, 80, 30 ),
			array( 90, 'loud', 45 ),
		);
		foreach ( $cases as [ $call, $stream, $kept ] ) {
			$clean = Settings::sanitize(
				array(
					'call_volume'   => $call,
					'stream_volume' => $stream,
				)
			);
			self::assertSame( $kept, $clean['stream_volume'], var_export( array( $call, $stream ), true ) );
		}
		Settings::update( array( 'stream_volume' => 30 ) );
		self::assertSame( 30, Settings::streamVolume() );
	}

	public function test_the_panels_tab_prints_the_sound_card(): void {
		Settings::update( array( 'call_volume' => 80, 'content_volume' => 45, 'stream_volume' => 35 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( 'data-wc-sound data-wc-sound-gap="20"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[call_volume]" value="80" min="50" max="100"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[content_volume]" value="45" min="30" max="80"', $html );
		self::assertStringContainsString( 'data-wc-sound-stream name="waitcast_settings[stream_volume]" value="35" min="15" max="80"', $html );
		self::assertStringContainsString( 'Streams and embedded videos volume', $html );
		self::assertStringContainsString( 'Chime volume', $html );
		self::assertMatchesRegularExpression( '#<span class="wc-sound-label">Voice</span>\s*<strong class="wc-sound-value">100%</strong>#', $html, 'The voice shows as the fixed reference (#320).' );
		self::assertStringContainsString( '<span data-wc-sound-show="cap">60</span>', $html );
		self::assertStringContainsString( 'data-wc-sound-test', $html );
		self::assertStringContainsString( '100%', $html );
	}

	public function test_the_default_post_image_takes_an_image_attachment_only(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$text  = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		$gif   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/gif', 'file' => 'a.gif' ) );
		$post  = self::factory()->post->create();

		self::assertSame( $image, SettingsPage::sanitize( array( 'post_image' => (string) $image ) )['post_image'] );
		self::assertSame( 0, Settings::postImage(), 'Nothing is stored by a sanitize alone.' );
		foreach ( array( $text, $gif, $post, -3, 'abc', '', null, 999999 ) as $refused ) {
			self::assertSame( 0, Settings::sanitize( array( 'post_image' => $refused ) )['post_image'], var_export( $refused, true ) );
		}

		Settings::update( array( 'post_image' => $image ) );
		self::assertSame( $image, Settings::postImage() );
		wp_delete_attachment( $image, true );
		self::assertSame( 0, Settings::postImage(), 'A deleted image reads as the built-in one.' );
	}

	public function test_the_default_post_image_left_the_settings_tabs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( SettingsPage::TAB_GENERAL, SettingsPage::TAB_PANELS, SettingsPage::TAB_DEVICES ) as $tab ) {
			self::assertStringNotContainsString( '[post_image]', $this->screen( $tab ), $tab );
			self::assertStringNotContainsString( '[pause_reasons]', $this->screen( $tab ), $tab );
		}
	}

	public function test_the_content_screen_prints_the_default_post_image_field(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$builtin = $this->content();
		self::assertStringContainsString( 'name="waitcast_settings[post_image]" value="0"', $builtin );
		self::assertStringContainsString( '<img src="' . esc_url( Posts::builtInUrl() ) . '"', $builtin );
		self::assertMatchesRegularExpression( '/data-wc-image-reset\s+hidden>/', $builtin );
		self::assertStringContainsString( "name='option_page' value='" . SettingsPage::GROUP . "'", $builtin, 'It saves through the Settings API.' );

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		Settings::update( array( 'post_image' => $image ) );
		$chosen = $this->content();
		self::assertStringContainsString( 'name="waitcast_settings[post_image]" value="' . $image . '"', $chosen );
		self::assertStringContainsString( '<img src="' . esc_url( (string) wp_get_attachment_image_url( $image, 'medium' ) ) . '"', $chosen );
		self::assertMatchesRegularExpression( '/data-wc-image-reset\s+>/', $chosen );
	}

	public function test_the_logo_takes_an_image_attachment_only(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$gif   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/gif', 'file' => 'a.gif' ) );

		self::assertSame( $image, SettingsPage::sanitize( array( 'logo' => (string) $image ) )['logo'] );
		foreach ( array( $gif, -1, 'abc', '', null, 999999 ) as $refused ) {
			self::assertSame( 0, Settings::sanitize( array( 'logo' => $refused ) )['logo'], var_export( $refused, true ) );
		}
		Settings::update( array( 'logo' => $image ) );
		self::assertSame( $image, SettingsPage::sanitize( array( 'dark_mode' => 'on' ) )['logo'], 'A form without the field keeps the logo.' );
	}

	public function test_switching_to_the_site_s_logo_keeps_the_custom_image(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		Settings::update( array( 'logo' => $image ) );
		self::assertSame( 0, Settings::logo(), 'A custom image waits until the source is custom.' );
		Settings::update( array( 'logo_source' => Settings::LOGO_CUSTOM ) );
		self::assertSame( $image, Settings::logo() );

		Settings::update( array( 'logo_source' => Settings::LOGO_SITE ) );
		self::assertSame( 0, Settings::logo() );
		self::assertSame( $image, Settings::all()['logo'], 'The custom image stays stored.' );
		Settings::update( array( 'logo_source' => Settings::LOGO_CUSTOM ) );
		self::assertSame( $image, Settings::logo(), 'Switching back needs no new choice.' );

		foreach ( array( 'theme', '', null, 1 ) as $refused ) {
			self::assertSame( Settings::LOGO_SITE, Settings::sanitize( array( 'logo_source' => $refused ) )['logo_source'], var_export( $refused, true ) );
		}
	}

	public function test_the_general_tab_prints_the_logo_field(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$none = $this->screen( SettingsPage::TAB_GENERAL );
		self::assertStringContainsString( 'data-wc-image-field="logo"', $none );
		self::assertStringContainsString( 'name="waitcast_settings[logo]" value="0"', $none );
		self::assertMatchesRegularExpression( '/name="waitcast_settings\[logo_source\]" value="site"\s+checked=\'checked\'/', $none );
		self::assertMatchesRegularExpression( '/data-wc-pane="custom" data-wc-image-field="logo"\s+hidden>/', $none, 'The custom pane waits while the site\'s logo is chosen.' );
		self::assertMatchesRegularExpression( '/<img src="" alt="" data-wc-image-preview hidden>/', $none, 'No custom image, no preview.' );
		self::assertStringContainsString( 'The site has no logo or icon', $none );
		self::assertStringNotContainsString( '[logo]', $this->screen( SettingsPage::TAB_PANELS ) );

		$site = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		set_theme_mod( 'custom_logo', $site );
		$own = $this->screen( SettingsPage::TAB_GENERAL );
		self::assertStringContainsString( '<img src="' . esc_url( DevicePage::siteLogo() ) . '"', $own );
		self::assertStringContainsString( 'The theme&#039;s logo, or else the site icon.', $own );

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		Settings::update(
			array(
				'logo'        => $image,
				'logo_source' => Settings::LOGO_CUSTOM,
			)
		);
		$chosen = $this->screen( SettingsPage::TAB_GENERAL );
		self::assertMatchesRegularExpression( '/value="custom"\s+checked=\'checked\'/', $chosen );
		self::assertMatchesRegularExpression( '/data-wc-pane="site"\s+hidden>/', $chosen );
		self::assertStringContainsString( 'name="waitcast_settings[logo]" value="' . $image . '"', $chosen );
		self::assertStringContainsString( '<img src="' . esc_url( (string) wp_get_attachment_image_url( $image, 'medium' ) ) . '"', $chosen );
	}

	public function test_each_tab_prints_its_own_fields_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$devices = $this->screen( SettingsPage::TAB_DEVICES );
		self::assertStringContainsString( '[revoke_idle]', $devices );
		self::assertStringNotContainsString( '[panel_names]', $devices );
		self::assertStringNotContainsString( '[call_desk]', $devices );
		self::assertStringNotContainsString( 'data-wc-key-line', $devices );

		$general = $this->screen( SettingsPage::TAB_GENERAL );
		self::assertStringContainsString( '[wait_target]', $general, 'The wait target sits beside the pause reasons (#206).' );
		self::assertStringContainsString( 'max="' . Settings::WAIT_TARGET_MAX . '"', $general );
		self::assertStringNotContainsString( '[wait_target]', $devices );

		$panels = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( '[panel_names]', $panels );
		self::assertStringContainsString( '[chime]', $panels );
		self::assertStringNotContainsString( '[seen_interval]', $panels );
		self::assertStringContainsString( 'form="waitcast-settings"', $panels );

		self::assertStringNotContainsString( 'data-wc-key-line', $devices, 'The key card shows on General only.' );
		self::assertStringNotContainsString( 'data-wc-key-line', $panels );
	}

	public function test_a_tab_opens_with_its_own_icon(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array_keys( SettingsPage::tabs() ) as $tab ) {
			$main = (string) strstr( $this->screen( $tab ), 'class="wc-admin-main"' );
			self::assertSame( 1, preg_match( '/<h2[^>]*>\s*(<svg[^>]*>.*?<\/svg>)/s', $main, $first ), $tab );
			self::assertSame( \WaitCast\Icons::svg( Menu::sections()[ $tab ]['icon'] ), $first[1], $tab );
		}
	}

	public function test_an_unknown_tab_opens_the_first_one(): void {
		self::assertSame( SettingsPage::TAB_GENERAL, SettingsPage::tab( 'nope' ) );
		self::assertSame( SettingsPage::TAB_GENERAL, SettingsPage::tab( null ) );
		self::assertSame( SettingsPage::TAB_GENERAL, SettingsPage::tab( array( 'key' ) ) );
		self::assertSame( SettingsPage::TAB_PANELS, SettingsPage::tab( 'PANELS' ), 'sanitize_key lowers the case' );
		self::assertSame( SettingsPage::TAB_GENERAL, SettingsPage::tab( 'key' ), 'The old key tab opens General.' );
	}

	public function test_saving_one_tab_keeps_the_other_tabs_values(): void {
		Settings::update(
			array(
				'seen_interval' => 300,
				'panel_names'   => true,
				'call_desk'     => 'Senha {{ticket}}, {{counter}}',
			)
		);

		// What the Panels tab posts: its own fields, nothing of Devices and issuing.
		$panels = SettingsPage::sanitize(
			array(
				'panel_names' => '0',
				'call_desk'   => '',
				'call_alone'  => '',
				'chime'       => '',
			)
		);
		self::assertSame( 300, $panels['seen_interval'] );
		self::assertFalse( $panels['panel_names'] );

		// What Devices and issuing posts: the panel settings stay.
		$devices = SettingsPage::sanitize(
			array(
				'seen_interval' => '600',
				'issue_rate'    => '5',
				'revoke_idle'   => '3',
			)
		);
		self::assertSame( 600, $devices['seen_interval'] );
		self::assertTrue( $devices['panel_names'] );
		self::assertSame( 'Senha {{ticket}}, {{counter}}', $devices['call_desk'] );
	}

	public function test_pause_reasons_are_saved_one_per_line_keeping_their_ids(): void {
		$saved = SettingsPage::sanitize( array( 'pause_reasons' => "Lunch\r\n  Break \n\n<b>Doctor</b>\nLunch\n" . str_repeat( 'x', 60 ) ) );
		$ids   = array_column( $saved['pause_reasons'], 'id' );
		self::assertSame( array( 'Lunch', 'Break', 'Doctor', str_repeat( 'x', Settings::PAUSE_REASON_MAX ) ), array_column( $saved['pause_reasons'], 'label' ), 'Trimmed, plain, cut and without a repeat.' );
		self::assertSame( array( 'lunch', 'break' ), array_slice( $ids, 0, 2 ), 'An unchanged label keeps its id, so the reports keep counting it.' );
		self::assertMatchesRegularExpression( '/^[a-z0-9]{8}$/', $ids[2] );

		$many = SettingsPage::sanitize( array( 'pause_reasons' => implode( "\n", array_map( static fn( int $n ): string => 'Reason ' . $n, range( 1, 20 ) ) ) ) );
		self::assertCount( Settings::PAUSE_REASONS_MAX, $many['pause_reasons'] );
	}

	public function test_an_empty_list_of_pause_reasons_keeps_the_stored_one(): void {
		Settings::update( array( 'pause_reasons' => array( array( 'id' => 'mass', 'label' => 'Mass' ) ) ) );
		self::assertSame( array( array( 'id' => 'mass', 'label' => 'Mass' ) ), SettingsPage::sanitize( array( 'pause_reasons' => " \n " ) )['pause_reasons'] );
		self::assertSame( 'waitcast_pause_reasons', get_settings_errors( Settings::OPTION )[0]['code'] ?? '' );
		self::assertSame( 'Mass', Settings::pauseReasons()[0]['label'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		ConsolePage::render();
		self::assertStringContainsString( '>Mass</textarea>', (string) ob_get_clean() );
	}

	public function test_forward_reasons_save_one_per_line_and_may_be_none(): void {
		self::assertSame( array(), Settings::forwardReasons(), 'None until a manager lists some (#741).' );
		$saved = SettingsPage::sanitize( array( 'forward_reasons' => "Missing document\n<i>Signature</i>\n\nMissing document" ) );
		self::assertSame( array( 'Missing document', 'Signature' ), array_column( $saved['forward_reasons'], 'label' ), 'Plain and without a repeat.' );
		update_option( Settings::OPTION, $saved );
		$kept = SettingsPage::sanitize( array( 'forward_reasons' => "Signature\nOther sector" ) );
		self::assertSame( $saved['forward_reasons'][1]['id'], $kept['forward_reasons'][0]['id'], 'An unchanged label keeps its id, so the reports keep counting it.' );

		self::assertSame( array(), SettingsPage::sanitize( array( 'forward_reasons' => " \n " ) )['forward_reasons'], 'An empty list turns the choice off, unlike the pause reasons.' );
		self::assertSame( array(), get_settings_errors( Settings::OPTION ) );

		$many = SettingsPage::sanitize( array( 'forward_reasons' => implode( "\n", array_map( static fn( int $n ): string => 'Reason ' . $n, range( 1, 20 ) ) ) ) );
		self::assertCount( Settings::FORWARD_REASONS_MAX, $many['forward_reasons'] );
		self::assertSame( Settings::defaultPauseReasons(), $many['pause_reasons'], 'The pause reasons are left alone.' );
	}

	public function test_the_console_screen_prints_the_forward_reasons(): void {
		Settings::update( array( 'forward_reasons' => array( array( 'id' => 'doc', 'label' => 'Records & files' ) ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		ConsolePage::render();
		$screen = (string) ob_get_clean();
		self::assertStringContainsString( '[forward_reasons]', $screen );
		self::assertStringContainsString( '>Records &amp; files</textarea>', $screen );
	}

	public function test_a_stored_list_out_of_shape_reads_as_the_defaults(): void {
		Settings::update( array( 'pause_reasons' => array( array( 'id' => 'Bad Id', 'label' => 'x' ), 'loose' ) ) );
		self::assertSame( Settings::defaultPauseReasons(), Settings::pauseReasons() );
	}

	public function test_a_manager_reads_the_default_post_image_and_the_console_settings_without_saving(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );

		$content = $this->content();
		self::assertStringContainsString( 'id="waitcast-post-image"', $content );
		self::assertStringNotContainsString( "name='option_page'", $content, 'options.php would refuse a Manager.' );
		self::assertMatchesRegularExpression( '/disabled=[\'"]disabled[\'"]\s+data-wc-image-choose/', $content );
		self::assertStringContainsString( 'Only an administrator can change this.', $content );

		ob_start();
		ConsolePage::render();
		$console = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/name="waitcast_settings\[pause_reasons\]"\s+disabled=/', $console );
		self::assertStringNotContainsString( "name='option_page'", $console );
		self::assertStringContainsString( 'Only an administrator can change these settings.', $console );
	}

	public function test_an_administrator_saves_the_pause_reasons_and_the_alert_with_one_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		ConsolePage::render();
		$console = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $console, "name='option_page' value='" . SettingsPage::GROUP . "'" ), 'One form for both cards.' );
		self::assertMatchesRegularExpression( '/name="waitcast_settings\[pause_reasons\]"\s*>/', $console );
		self::assertLessThan( strpos( $console, '[console_wake]' ), strpos( $console, '[pause_reasons]' ) );

		$kept = SettingsPage::sanitize( array( 'console_wake' => '1', 'pause_reasons' => "Lunch\nBreak" ) );
		self::assertTrue( $kept['console_wake'] );
		self::assertSame( array( 'Lunch', 'Break' ), array_column( $kept['pause_reasons'], 'label' ) );
	}
}
