<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\SettingsPage;
use WaitCast\Privacy\Encryption;
use WaitCast\Settings;
use WP_UnitTestCase;

/**
 * Settings → WaitCast: who reaches it, what it saves, and what the key card
 * says without ever printing a secret.
 *
 * @covers \WaitCast\Admin\SettingsPage
 * @covers \WaitCast\Settings
 */
final class SettingsPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		wp_styles()->queue  = array();
		wp_scripts()->queue = array();
	}

	public function test_the_screen_is_under_settings_for_administrators_only(): void {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		SettingsPage::menu();
		$entries = array_column( $submenu['options-general.php'] ?? array(), 2 );
		self::assertContains( SettingsPage::SLUG, $entries );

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
		self::assertSame( array( 'seen_interval' => Settings::SEEN_INTERVAL_MIN, 'issue_rate' => Settings::ISSUE_RATE_MAX, 'panel_names' => true ), get_option( Settings::OPTION ) );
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
		ob_start();
		SettingsPage::render();
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/name="waitcast_settings\[panel_names\]" value="0">\s*<label[^>]*>\s*<input[^>]*name="waitcast_settings\[panel_names\]" value="1"\s+checked/', $html );
	}

	public function test_the_assets_load_on_this_screen_only(): void {
		SettingsPage::enqueue( 'options-general.php' );
		self::assertFalse( wp_script_is( 'waitcast-admin-key' ) );

		SettingsPage::enqueue( 'settings_page_waitcast' );
		self::assertTrue( wp_script_is( 'waitcast-admin-key' ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
		$data = (string) wp_scripts()->get_data( 'waitcast-admin-key', 'data' );
		self::assertStringContainsString( '"constant":"WAITCAST_ENCRYPTION_KEY"', $data );
	}

	public function test_the_screen_prints_the_form_the_card_and_no_secret(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'seen_interval' => 300, 'issue_rate' => 9 ) );
		ob_start();
		SettingsPage::render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'action="' . admin_url( 'options.php' ) . '"', $html );
		self::assertStringContainsString( "name='option_page' value='waitcast'", $html );
		self::assertStringContainsString( 'name="_wpnonce"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[seen_interval]" value="300"', $html );
		self::assertStringContainsString( 'name="waitcast_settings[issue_rate]" value="9"', $html );
		self::assertStringContainsString( 'form="waitcast-settings"', $html, 'Save in the side column posts the settings form.' );
		self::assertMatchesRegularExpression( '/<textarea[^>]*data-wc-key-line[^>]*>/', $html );
		self::assertDoesNotMatchRegularExpression( '/<textarea[^>]*name=/', $html, 'The suggested key is never a form field.' );
		self::assertStringNotContainsString( wp_salt( 'secure_auth' ), $html );
		if ( defined( Encryption::KEY_CONSTANT ) ) {
			self::assertStringNotContainsString( (string) constant( Encryption::KEY_CONSTANT ), $html );
		}
		self::assertStringContainsString( Encryption::PREVIOUS_CONSTANT, $html, 'The rotation steps name both constants.' );
	}

	public function test_the_card_says_where_the_key_comes_from(): void {
		$salt = SettingsPage::keyState( array( 'own' => false, 'previous' => false, 'ignored' => array() ) );
		self::assertSame( 'warning', $salt['level'] );
		self::assertCount( 1, $salt['lines'] );
		self::assertStringContainsString( 'secure_auth', $salt['lines'][0] );

		$own = SettingsPage::keyState( array( 'own' => true, 'previous' => false, 'ignored' => array() ) );
		self::assertSame( 'success', $own['level'] );
		self::assertStringContainsString( Encryption::KEY_CONSTANT, $own['lines'][0] );

		$rotating = SettingsPage::keyState( array( 'own' => true, 'previous' => true, 'ignored' => array() ) );
		self::assertSame( 'success', $rotating['level'] );
		self::assertCount( 2, $rotating['lines'] );
		self::assertStringContainsString( '30 days', $rotating['lines'][1] );

		$short = SettingsPage::keyState( array( 'own' => false, 'previous' => false, 'ignored' => array( Encryption::KEY_CONSTANT ) ) );
		self::assertSame( 'warning', $short['level'] );
		self::assertStringContainsString( 'at least 32 characters', $short['lines'][1] );

		$short_previous = SettingsPage::keyState( array( 'own' => true, 'previous' => false, 'ignored' => array( Encryption::PREVIOUS_CONSTANT ) ) );
		self::assertSame( 'warning', $short_previous['level'], 'An ignored constant is always worth a look.' );
	}

	public function test_the_hooks_are_registered(): void {
		SettingsPage::register();
		self::assertSame( 10, has_action( 'admin_menu', array( SettingsPage::class, 'menu' ) ) );
		self::assertSame( 10, has_action( 'admin_init', array( SettingsPage::class, 'registerSetting' ) ) );
		self::assertSame( 10, has_action( 'admin_enqueue_scripts', array( SettingsPage::class, 'enqueue' ) ) );
	}
}
