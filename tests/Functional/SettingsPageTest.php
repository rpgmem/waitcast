<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\ContentPage;
use WaitCast\Admin\Documentation;
use WaitCast\Admin\SettingsPage;
use WaitCast\Privacy\Encryption;
use WaitCast\Panel\Voice;
use WaitCast\Content\Posts;
use WaitCast\Settings;
use WP_UnitTestCase;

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
		wp_styles()->queue  = array();
		wp_scripts()->queue = array();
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
	private function screen( ?string $tab = null ): string {
		if ( null === $tab ) {
			unset( $_GET['tab'] );
		} else {
			$_GET['tab'] = $tab;
		}
		ob_start();
		SettingsPage::render();
		return (string) ob_get_clean();
	}

	public function test_the_screen_is_in_the_waitcast_menu_for_administrators_only(): void {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ContentPage::menu();
		SettingsPage::menu();
		$entries = array_column( $submenu[ ContentPage::SLUG ] ?? array(), 2 );
		self::assertContains( SettingsPage::SLUG, $entries );
		self::assertNotContains( SettingsPage::SLUG, array_column( $submenu['options-general.php'] ?? array(), 2 ), 'not under WordPress\'s Settings menu' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		SettingsPage::render();
	}

	public function test_the_setting_is_registered_for_options_php_with_its_sanitizer(): void {
		SettingsPage::registerSetting();
		$registered = get_registered_settings();
		self::assertArrayHasKey( Settings::OPTION, $registered );
		self::assertSame( SettingsPage::SLUG, $registered[ Settings::OPTION ]['group'] );
		self::assertFalse( $registered[ Settings::OPTION ]['show_in_rest'] );

		// The save options.php performs once its nonce and capability pass.
		update_option( Settings::OPTION, array( 'seen_interval' => '30', 'issue_rate' => '999', 'panel_names' => 'on', 'other' => 'x' ) );
		self::assertSame(
			array(
				'seen_interval' => Settings::SEEN_INTERVAL_MIN,
				'issue_rate'    => Settings::ISSUE_RATE_MAX,
				'revoke_idle'   => Settings::REVOKE_IDLE_DEFAULT,
				'panel_names'   => true,
				'call_desk'     => '',
				'call_alone'    => '',
				'chime'         => '',
				'post_image'    => 0,
			),
			get_option( Settings::OPTION )
		);
		unregister_setting( SettingsPage::SLUG, Settings::OPTION );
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

	public function test_the_assets_load_on_this_screen_only(): void {
		SettingsPage::enqueue( 'settings_page_waitcast' );
		self::assertFalse( wp_script_is( 'waitcast-admin-key' ), 'before the menu is added, no hook matches' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ContentPage::menu();
		SettingsPage::menu();
		SettingsPage::enqueue( 'settings_page_waitcast' );
		self::assertFalse( wp_script_is( 'waitcast-admin-key' ), 'the old hook under Settings' );

		SettingsPage::enqueue( 'waitcast_page_waitcast' );
		self::assertTrue( wp_script_is( 'waitcast-admin-key' ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
		$data = (string) wp_scripts()->get_data( 'waitcast-admin-key', 'data' );
		self::assertStringContainsString( '"constant":"WAITCAST_ENCRYPTION_KEY"', $data );
	}

	public function test_the_screen_prints_the_form_the_card_and_no_secret(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'seen_interval' => 300, 'issue_rate' => 9 ) );
		$form = $this->screen();

		self::assertStringContainsString( 'action="' . admin_url( 'options.php' ) . '"', $form );
		self::assertStringContainsString( "name='option_page' value='waitcast'", $form );
		self::assertStringContainsString( 'name="_wpnonce"', $form );
		self::assertStringContainsString( 'name="waitcast_settings[seen_interval]" value="300"', $form );
		self::assertStringContainsString( 'name="waitcast_settings[issue_rate]" value="9"', $form );
		self::assertStringContainsString( 'form="waitcast-settings"', $form, 'Save in the side column posts the settings form.' );

		$html = $this->screen( SettingsPage::TAB_KEY );
		self::assertMatchesRegularExpression( '/<textarea[^>]*data-wc-key-line[^>]*>/', $html );
		$state = SettingsPage::keyState( Encryption::keyStatus() );
		self::assertMatchesRegularExpression( '/<span class="wc-admin-badge is-' . ( $state['configured'] ? 'success' : 'warning' ) . '" data-wc-key-badge>' . preg_quote( esc_html( $state['badge'] ), '/' ) . '<\/span>/', $html, 'The card\'s title says whether a key is configured.' );
		self::assertStringContainsString( '<p class="wc-admin-state-title">' . esc_html( $state['title'] ) . '</p>', $html );
		self::assertDoesNotMatchRegularExpression( '/<textarea[^>]*name=/', $html, 'The suggested key is never a form field.' );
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
		self::assertLessThan( strpos( $html, 'wc-admin-tabbed' ), strpos( $html, 'A refused value.' ), 'above the cards' );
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
		self::assertSame( 12, has_action( 'admin_menu', array( SettingsPage::class, 'menu' ) ), 'after the screens at 11, before Documentation at 13' );
		Documentation::register();
		self::assertSame( 13, has_action( 'admin_menu', array( Documentation::class, 'menu' ) ), 'Documentation stays the menu\'s last entry' );
		self::assertSame( 10, has_action( 'admin_init', array( SettingsPage::class, 'registerSetting' ) ) );
		self::assertSame( 10, has_action( 'admin_enqueue_scripts', array( SettingsPage::class, 'enqueue' ) ) );
	}

	public function test_the_call_phrases_and_the_chime_save_and_empty_means_the_default(): void {
		$chime = home_url( '/wp-content/uploads/bell.mp3' );
		$clean = SettingsPage::sanitize(
			array(
				'call_desk'  => ' Senha <b>{{ticket}}</b>, {{counter}} ',
				'call_alone' => 'Senha {{ticket}}',
				'chime'      => $chime,
			)
		);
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

	public function test_the_panels_tab_prints_the_default_post_image_field(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$builtin = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( 'name="waitcast_settings[post_image]" value="0"', $builtin );
		self::assertStringContainsString( '<img src="' . esc_url( Posts::builtInUrl() ) . '"', $builtin );
		self::assertMatchesRegularExpression( '/data-wc-post-image-reset\s+hidden>/', $builtin );
		self::assertStringNotContainsString( '[post_image]', $this->screen( SettingsPage::TAB_DEVICES ) );

		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		Settings::update( array( 'post_image' => $image ) );
		$chosen = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( 'name="waitcast_settings[post_image]" value="' . $image . '"', $chosen );
		self::assertStringContainsString( '<img src="' . esc_url( (string) wp_get_attachment_image_url( $image, 'medium' ) ) . '"', $chosen );
		self::assertMatchesRegularExpression( '/data-wc-post-image-reset\s+>/', $chosen );
	}

	public function test_the_media_picker_loads_on_the_panels_tab_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ContentPage::menu();
		SettingsPage::menu();

		$_GET['tab'] = SettingsPage::TAB_DEVICES;
		SettingsPage::enqueue( 'waitcast_page_waitcast' );
		self::assertFalse( wp_script_is( 'waitcast-admin-post-image' ) );

		$_GET['tab'] = SettingsPage::TAB_PANELS;
		SettingsPage::enqueue( 'waitcast_page_waitcast' );
		self::assertTrue( wp_script_is( 'waitcast-admin-post-image' ) );
		self::assertTrue( wp_script_is( 'media-editor' ) );
		// The floor WordPress escapes the slashes and the latest does not, so read the value.
		self::assertSame( 1, preg_match( '/waitcastPostImage = (\{.*\});/', (string) wp_scripts()->get_data( 'waitcast-admin-post-image', 'data' ), $config ) );
		self::assertSame( array( 'builtin' => Posts::builtInUrl() ), json_decode( $config[1], true ) );
	}

	public function test_the_menu_lists_every_tab_and_marks_the_open_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->screen( SettingsPage::TAB_PANELS );

		self::assertSame( array( SettingsPage::TAB_DEVICES, SettingsPage::TAB_PANELS, SettingsPage::TAB_KEY ), array_keys( SettingsPage::tabs() ) );
		foreach ( array_keys( SettingsPage::tabs() ) as $tab ) {
			self::assertStringContainsString( 'href="' . esc_url( SettingsPage::url( $tab ) ) . '"', $html );
		}
		self::assertSame( 1, substr_count( $html, 'aria-current="page"' ) );
		self::assertMatchesRegularExpression( '/<a href="[^"]*tab=panels" class="is-current" aria-current="page">/', $html );
	}

	public function test_each_tab_prints_its_own_fields_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$devices = $this->screen( SettingsPage::TAB_DEVICES );
		self::assertStringContainsString( '[revoke_idle]', $devices );
		self::assertStringNotContainsString( '[panel_names]', $devices );
		self::assertStringNotContainsString( '[call_desk]', $devices );
		self::assertStringNotContainsString( 'data-wc-key-line', $devices );

		$panels = $this->screen( SettingsPage::TAB_PANELS );
		self::assertStringContainsString( '[panel_names]', $panels );
		self::assertStringContainsString( '[chime]', $panels );
		self::assertStringNotContainsString( '[seen_interval]', $panels );
		self::assertStringContainsString( 'form="waitcast-settings"', $panels );

		$key = $this->screen( SettingsPage::TAB_KEY );
		self::assertStringContainsString( 'data-wc-key-line', $key );
		self::assertStringNotContainsString( 'options.php', $key, 'The key tab has no form.' );
		self::assertStringNotContainsString( 'form="waitcast-settings"', $key, 'and so no Save.' );
		self::assertStringContainsString( '<aside class="wc-admin-side">', $key, 'The side column stays, so the panel keeps its width.' );
	}

	public function test_a_tab_opens_with_its_own_icon(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( SettingsPage::tabs() as $tab => $entry ) {
			$main = (string) strstr( $this->screen( $tab ), 'class="wc-admin-main"' );
			self::assertSame( 1, preg_match( '/<h2[^>]*>\s*(<svg[^>]*>.*?<\/svg>)/s', $main, $first ), $tab );
			self::assertSame( \WaitCast\Icons::svg( $entry['icon'] ), $first[1], $tab );
		}
	}

	public function test_an_unknown_tab_opens_the_first_one(): void {
		self::assertSame( SettingsPage::TAB_DEVICES, SettingsPage::tab( 'nope' ) );
		self::assertSame( SettingsPage::TAB_DEVICES, SettingsPage::tab( null ) );
		self::assertSame( SettingsPage::TAB_DEVICES, SettingsPage::tab( array( 'key' ) ) );
		self::assertSame( SettingsPage::TAB_KEY, SettingsPage::tab( 'KEY' ), 'sanitize_key lowers the case' );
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
}
