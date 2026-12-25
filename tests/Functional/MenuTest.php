<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Menu;
use WaitCast\Admin\SettingsPage;
use WaitCast\Content\Posts;
use WaitCast\Icons;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The WaitCast page (#125): one entry in WordPress's menu, its sections in a
 * menu of its own, each gated by its capability, and each section's assets
 * and forms on that section only.
 *
 * @covers \WaitCast\Admin\Menu
 */
final class MenuTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$_GET               = array();
		AssetQueues::reset();
		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the tests read the menu these calls build.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the tests read the menu these calls build.
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function user( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function page(): string {
		ob_start();
		Menu::render();
		return (string) ob_get_clean();
	}

	public function test_the_hooks_are_registered(): void {
		Menu::register();
		self::assertSame( 10, has_action( 'admin_menu', array( Menu::class, 'menu' ) ) );
		self::assertSame( 10, has_action( 'admin_enqueue_scripts', array( Menu::class, 'enqueue' ) ) );
		self::assertSame( 10, has_action( 'admin_enqueue_scripts', array( Menu::class, 'chrome' ) ) );
	}

	public function test_one_entry_with_no_submenu_opened_by_the_first_section_the_user_may_see(): void {
		global $menu, $submenu;
		$this->user( 'administrator' );
		Menu::menu();
		$entries = array_values( array_filter( $menu, static fn( array $item ): bool => Menu::SLUG === $item[2] ) );
		self::assertCount( 1, $entries );
		self::assertSame( Roles::VIEW_REPORTS, $entries[0][1], 'Overview comes first.' );
		self::assertSame( 'none', $entries[0][6], 'The mark is painted by admin-chrome.css.' );
		self::assertArrayNotHasKey( Menu::SLUG, $submenu );
		self::assertNotFalse( has_action( 'load-' . Menu::HOOK, array( Menu::class, 'load' ) ) );
	}

	public function test_an_operator_has_no_entry_and_a_manager_no_settings(): void {
		global $menu;
		$this->user( Roles::OPERATOR );
		self::assertSame( array(), Menu::allowed() );
		self::assertSame( '', Menu::current() );
		Menu::menu();
		self::assertSame( array(), $menu );

		$this->user( Roles::MANAGER );
		$allowed = Menu::allowed();
		foreach ( array( Menu::LOCATIONS, Menu::DEVICES, Menu::CONTENT, Menu::ALERTS, Menu::DOCS ) as $section ) {
			self::assertContains( $section, $allowed, $section );
		}
		foreach ( array( Menu::GENERAL, Menu::ISSUING, Menu::PANELS ) as $section ) {
			self::assertNotContains( $section, $allowed, $section );
		}
	}

	public function test_a_section_the_user_may_not_open_falls_back_to_the_first_one(): void {
		$this->user( Roles::MANAGER );
		$_GET['section'] = Menu::PANELS;
		self::assertSame( Menu::allowed()[0], Menu::current() );
		$_GET['section'] = 'nope';
		self::assertSame( Menu::allowed()[0], Menu::current() );
		$_GET['section'] = Menu::CONTENT;
		self::assertSame( Menu::CONTENT, Menu::current() );
	}

	public function test_a_section_address_names_the_page_and_the_section(): void {
		$url = Menu::url( Menu::DEVICES, array( 'panel' => 7 ) );
		self::assertStringContainsString( 'admin.php?page=' . Menu::SLUG . '&section=' . Menu::DEVICES . '&panel=7', $url );
	}

	public function test_the_menu_groups_the_sections_and_marks_the_open_one(): void {
		$this->user( 'administrator' );
		$_GET['section'] = Menu::PANELS;
		$html            = $this->page();

		foreach ( Menu::groups() as $title ) {
			self::assertStringContainsString( '<p class="wc-admin-menu-group">' . esc_html( $title ) . '</p>', $html );
		}
		// Every section, Access included: the site's administrators audit too (#571).
		foreach ( array_keys( Menu::sections() ) as $section ) {
			self::assertStringContainsString( 'href="' . esc_url( Menu::url( $section ) ) . '"', $html, $section );
		}
		// Panel defaults is a tab of Devices (#562): the menu lights Devices,
		// and the tab strip lights the tab.
		self::assertSame( 2, substr_count( $html, 'aria-current="page"' ) );
		self::assertMatchesRegularExpression( '/section=devices" class="is-current" aria-current="page">/', $html );
		self::assertMatchesRegularExpression( '/section=panels" class="is-current" aria-current="page">/', $html );
		self::assertStringContainsString( 'name="waitcast_settings[panel_names]"', $html, 'The open section prints beside the menu.' );
		self::assertStringContainsString( Icons::brand(), $html, 'The page title carries the mark.' );
	}

	public function test_every_section_scopes_the_wrap_to_itself(): void {
		$this->user( 'administrator' );
		foreach ( array_keys( Menu::sections() ) as $section ) {
			// The key becomes a class name as it is (#771).
			self::assertMatchesRegularExpression( '/^[a-z][a-z0-9-]*$/', $section );
			$_GET['section'] = $section;
			self::assertSame( 1, preg_match_all( '/<div class="wrap waitcast-admin wc-admin-page wc-page-([a-z0-9-]+)">/', $this->page(), $m ), $section );
			self::assertSame( array( $section ), $m[1], 'The open section, a tab included, names the wrap.' );
		}
	}

	public function test_panel_defaults_and_device_rules_are_tabs_of_devices(): void {
		$this->user( 'administrator' );
		self::assertSame( Menu::DEVICES, Menu::lit( Menu::PANELS ) );
		self::assertSame( Menu::DEVICES, Menu::lit( Menu::ISSUING ) );
		self::assertSame( Menu::GENERAL, Menu::lit( Menu::GENERAL ), 'A section that is no tab lights itself.' );
		self::assertSame( array( Menu::DEVICES, Menu::PANELS, Menu::ISSUING, Menu::SYNC_GROUPS ), array_keys( Menu::tabs( Menu::ISSUING ) ) );
		self::assertSame( array(), Menu::tabs( Menu::GENERAL ), 'A section with no tabs prints no strip.' );

		$_GET['section'] = Menu::DEVICES;
		$html            = $this->page();
		$menu            = substr( $html, 0, (int) strpos( $html, 'wc-admin-section' ) );
		self::assertStringNotContainsString( 'section=' . Menu::PANELS . '"', $menu, 'The menu does not list a tab.' );
		self::assertStringNotContainsString( 'section=' . Menu::ISSUING . '"', $menu );
		self::assertStringContainsString( '<nav class="wc-admin-subtabs"', $html, 'Devices prints the tab strip.' );
		self::assertMatchesRegularExpression( '/wc-admin-subtabs.*section=devices" class="is-current".*section=panels" class="".*section=issuing" class=""/s', $html );

		$_GET['section'] = Menu::ISSUING;
		$html            = $this->page();
		self::assertMatchesRegularExpression( '/wc-admin-subtabs.*section=issuing" class="is-current"/s', $html );
		self::assertStringContainsString( 'name="waitcast_settings[revoke_idle]"', $html, 'The tab prints its settings.' );
	}

	public function test_a_manager_sees_devices_without_the_settings_tabs(): void {
		$this->user( Roles::MANAGER );
		self::assertSame( array( Menu::DEVICES, Menu::SYNC_GROUPS ), array_keys( Menu::tabs( Menu::DEVICES ) ), 'A manager of devices keeps the sync groups (#651).' );
		self::assertFalse( Menu::can( Menu::PANELS ) );
		$_GET['section'] = Menu::PANELS;
		self::assertSame( Menu::allowed()[0], Menu::current(), 'The tab falls back like any section the user may not open.' );
		$_GET['section'] = Menu::DEVICES;
		$html            = $this->page();
		self::assertStringContainsString( 'section=' . Menu::SYNC_GROUPS . '"', $html );
		self::assertStringNotContainsString( 'section=' . Menu::PANELS . '"', $html );
	}

	public function test_a_manager_sees_only_the_groups_with_sections(): void {
		$this->user( Roles::MANAGER );
		$html = $this->page();
		self::assertStringNotContainsString( 'section=' . Menu::GENERAL . '"', $html );
		self::assertStringContainsString( 'section=' . Menu::DOCS . '"', $html, 'Documentation keeps the Settings group.' );
	}

	public function test_the_old_key_address_lands_on_the_card_in_general(): void {
		self::assertArrayNotHasKey( 'key', Menu::sections(), 'The key is no longer a section of its own.' );

		$this->user( 'administrator' );
		self::assertSame( Menu::url( Menu::GENERAL ) . '#waitcast-key', Menu::moved( 'key' ) );
		self::assertNull( Menu::moved( Menu::GENERAL ), 'A section that did not move is not redirected.' );
		self::assertNull( Menu::moved( '' ) );
		$_GET['section'] = 'key';
		self::assertSame( Menu::GENERAL, Menu::current() );

		$this->user( Roles::MANAGER );
		self::assertNull( Menu::moved( 'key' ), 'A user who cannot open General is not sent there.' );
	}

	public function test_nobody_with_no_section_is_refused(): void {
		$this->user( Roles::OPERATOR );
		$this->expectException( \WPDieException::class );
		Menu::render();
	}

	public function test_the_assets_load_on_the_page_only_with_the_open_sections_own(): void {
		$this->user( 'administrator' );
		Menu::enqueue( 'index.php' );
		self::assertFalse( wp_style_is( 'waitcast-admin' ) );

		$_GET['section'] = Menu::OVERVIEW;
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
		self::assertFalse( wp_script_is( 'waitcast-admin-content' ) );
		self::assertFalse( wp_script_is( \WaitCast\Admin\ContentPage::KINDS_SCRIPT, 'registered' ) );
		self::assertFalse( wp_script_is( 'waitcast-admin-devices' ) );
		self::assertFalse( wp_script_is( SettingsPage::IMAGE_FIELD ), 'The image field loads where its card is.' );

		$_GET['section'] = Menu::CONTENT;
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_script_is( 'waitcast-admin-content' ) );
		// The kinds' editors (#762) load as the screen script's dependency.
		self::assertContains( \WaitCast\Admin\ContentPage::KINDS_SCRIPT, wp_scripts()->registered['waitcast-admin-content']->deps );
		self::assertSame( array( \WaitCast\Format::SCRIPT ), wp_scripts()->registered[ \WaitCast\Admin\ContentPage::KINDS_SCRIPT ]->deps );
		self::assertTrue( wp_script_is( 'media-editor' ), 'The Media Library picker loads with it.' );
		self::assertStringContainsString( 'var waitcastContent = ', (string) wp_scripts()->get_data( 'waitcast-admin-content', 'data' ) );

		$_GET['section'] = Menu::DEVICES;
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_script_is( 'waitcast-admin-devices' ) );

		$_GET['section'] = Menu::ISSUING;
		Menu::enqueue( Menu::HOOK );
		self::assertFalse( wp_script_is( 'waitcast-admin-key' ), 'The key script loads where the card is.' );

		$_GET['section'] = Menu::GENERAL;
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_script_is( 'waitcast-admin-key' ) );
		self::assertStringContainsString( '"constant":"WAITCAST_ENCRYPTION_KEY"', (string) wp_scripts()->get_data( 'waitcast-admin-key', 'data' ) );

		// The logo on General, the default post image on Content (#566).
		foreach ( array( Menu::PANELS => false, Menu::GENERAL => true, Menu::CONTENT => true ) as $section => $loads ) {
			wp_dequeue_script( SettingsPage::IMAGE_FIELD );
			$_GET['section'] = $section;
			Menu::enqueue( Menu::HOOK );
			self::assertSame( $loads, wp_script_is( SettingsPage::IMAGE_FIELD ), $section );
		}
		// The floor WordPress escapes the slashes and the latest does not, so read the value.
		self::assertSame( 1, preg_match( '/waitcastImageFields = (\{.*\});/', (string) wp_scripts()->get_data( SettingsPage::IMAGE_FIELD, 'data' ), $config ) );
		self::assertSame(
			array( 'post_image' => Posts::builtInUrl() ),
			json_decode( $config[1], true )
		);
	}

	public function test_the_menu_mark_loads_on_every_admin_screen(): void {
		Menu::chrome();
		self::assertTrue( wp_style_is( 'waitcast-admin-chrome' ) );
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin-chrome.css' );
		self::assertStringContainsString( '#toplevel_page_' . Menu::SLUG . ' div.wp-menu-image::before', $css );
		self::assertStringContainsString( 'mask: url("' . Icons::brandMask() . '")', $css, 'The menu paints the mark Icons holds.' );
		self::assertTrue( is_file( dirname( __DIR__, 2 ) . '/assets/css/admin-chrome.min.css' ) );
	}

	public function test_load_runs_the_open_sections_forms_only(): void {
		$this->user( 'administrator' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array( 'waitcast_action' => 'pair' );

		// Overview has no forms, so a post there runs nothing.
		$_GET['section'] = Menu::OVERVIEW;
		Menu::load();

		// Devices checks its nonce first, which this post lacks.
		$_GET['section'] = Menu::DEVICES;
		try {
			Menu::load();
			self::fail( 'The devices section did not check its nonce.' );
		} catch ( \WPDieException $e ) {
			self::assertNotSame( '', $e->getMessage() );
		} finally {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_POST                     = array();
		}
	}
}
