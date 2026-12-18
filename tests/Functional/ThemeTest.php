<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\SettingsPage;
use WaitCast\Admin\Theme;
use WaitCast\Settings;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The admin's dark mode: the plugin's own setting, Free Form Certificate's
 * when that plugin decides, and the script that carries it.
 *
 * @covers \WaitCast\Admin\Theme
 * @covers \WaitCast\Settings
 * @covers \WaitCast\Admin\SettingsPage
 */
final class ThemeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( 'ffc_settings' );
		remove_all_filters( 'script_loader_tag' );
		// Free Form Certificate is absent unless a test says otherwise.
		remove_all_filters( 'waitcast_ffc_active' );
		add_filter( 'waitcast_ffc_active', '__return_false' );
		AssetQueues::reset();
		wp_deregister_script( Theme::HANDLE );
		unset( $_GET['section'] );
	}

	public function test_the_setting_takes_one_of_the_three_modes_and_keeps_it_when_a_post_leaves_it_out(): void {
		self::assertSame( 'off', Settings::darkMode(), 'Off until chosen.' );
		self::assertSame( 'auto', Settings::sanitize( array( 'dark_mode' => 'auto' ) )['dark_mode'] );

		Settings::update( array( 'dark_mode' => 'on' ) );
		self::assertSame( 'on', Settings::darkMode() );
		self::assertSame( 'off', Settings::sanitize( array( 'dark_mode' => 'night' ) )['dark_mode'], 'An unknown mode is the default.' );
		self::assertSame( 'off', Settings::sanitize( array( 'dark_mode' => array( 'on' ) ) )['dark_mode'] );
		self::assertSame( 'on', SettingsPage::sanitize( array( 'seen_interval' => '120' ) )['dark_mode'], 'A post without it, another tab\'s, keeps it.' );
	}

	public function test_the_own_setting_decides_without_free_form_certificate(): void {
		update_option( 'ffc_settings', array( 'dark_mode' => 'on' ) );
		Settings::update( array( 'dark_mode' => 'auto' ) );
		self::assertSame( 'auto', Theme::mode( false ) );
	}

	public function test_free_form_certificate_decides_when_it_is_active(): void {
		Settings::update( array( 'dark_mode' => 'on' ) );
		self::assertSame( 'off', Theme::mode( true ), 'FFC never saved: its default, off.' );

		update_option( 'ffc_settings', array( 'dark_mode' => 'auto' ) );
		self::assertSame( 'auto', Theme::mode( true ) );

		update_option( 'ffc_settings', array( 'dark_mode' => 'midnight' ) );
		self::assertSame( 'off', Theme::mode( true ), 'An unreadable value reads as off.' );

		update_option( 'ffc_settings', 'broken' );
		self::assertSame( 'off', Theme::mode( true ) );

		self::assertFalse( Theme::ffcControls() );
		self::assertSame( 'on', Theme::mode(), 'Without FFC, the own setting.' );
		add_filter( 'waitcast_ffc_active', '__return_true', 20 );
		self::assertTrue( Theme::ffcControls() );
		self::assertSame( 'off', Theme::mode(), 'With FFC, its setting, unreadable here.' );
	}

	public function test_off_enqueues_nothing(): void {
		Theme::enqueue();
		self::assertFalse( wp_script_is( Theme::HANDLE, 'enqueued' ) );
		self::assertFalse( has_filter( 'script_loader_tag', array( Theme::class, 'tag' ) ) );
	}

	public function test_a_mode_enqueues_the_script_in_the_head_with_the_mode_on_its_tag(): void {
		Settings::update( array( 'dark_mode' => 'auto' ) );
		Theme::enqueue();
		self::assertTrue( wp_script_is( Theme::HANDLE, 'enqueued' ) );
		self::assertSame( 10, has_filter( 'script_loader_tag', array( Theme::class, 'tag' ) ) );
		self::assertNotSame( 1, wp_scripts()->get_data( Theme::HANDLE, 'group' ), 'In the head, so the page never paints light first.' );

		$tag = '<script src="x.js" id="waitcast-admin-dark-js"></script>';
		self::assertSame( '<script data-mode="auto" src="x.js" id="waitcast-admin-dark-js"></script>', Theme::tag( $tag, Theme::HANDLE ) );
		self::assertSame( $tag, Theme::tag( $tag, 'other' ), 'Another handle is left alone.' );
	}

	public function test_the_general_section_prints_the_three_modes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Settings::update( array( 'dark_mode' => 'auto' ) );
		$_GET['section'] = SettingsPage::TAB_GENERAL;
		ob_start();
		SettingsPage::render();
		$html = (string) ob_get_clean();

		foreach ( Settings::DARK_MODES as $mode ) {
			self::assertMatchesRegularExpression( '/<input type="radio" name="waitcast_settings\[dark_mode\]" value="' . $mode . '"/', $html );
		}
		self::assertMatchesRegularExpression( '/value="auto"\s+checked/', $html );
		self::assertStringNotContainsString( "disabled='disabled'", $html, 'Only Free Form Certificate locks it.' );
		self::assertStringNotContainsString( 'Controlled by Free Form Certificate', $html );
		self::assertStringContainsString( 'form="waitcast-settings"', $html, 'Saved by the side column.' );

		add_filter( 'waitcast_ffc_active', '__return_true', 20 );
		ob_start();
		SettingsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Controlled by Free Form Certificate', $html );
		self::assertStringContainsString( "disabled='disabled'", $html );
	}
}
