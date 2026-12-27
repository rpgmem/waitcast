<?php
/**
 * The settings screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\AdminRest;
use WaitCast\Admin\SettingsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Voice;
use WaitCast\Settings;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What the settings screen (#929) answers at its edges: the option is an
 * object; a phrase of spaces only is no phrase and no refusal; the refusals
 * are read from outside; each tab enqueues its own scripts and no other
 * tab's; the Sound card's panels are grouped by location, case aside, with
 * a revoked panel left out; and the screen finds its template by the
 * plugin's path.
 *
 * @covers \WaitCast\Admin\SettingsPage
 */
final class SettingsPageRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts with no notice.
		AssetQueues::reset( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $_GET['section'] );
		parent::tear_down();
	}

	/**
	 * Enqueue the scripts of a tab.
	 *
	 * @param string $tab The tab.
	 */
	private function enqueue( string $tab ): void {
		$_GET['section'] = $tab;
		SettingsPage::enqueue();
	}

	/**
	 * A paired panel.
	 *
	 * @param int    $location Location id.
	 * @param string $label    The panel's label.
	 * @return int The device id.
	 */
	private function panel( int $location, string $label ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, get_current_user_id(), time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	public function test_the_option_is_registered_as_an_object(): void {
		SettingsPage::registerSetting();
		self::assertSame( 'object', get_registered_settings()[ Settings::OPTION ]['type'] );
		unregister_setting( SettingsPage::GROUP, Settings::OPTION );
	}

	public function test_a_phrase_of_spaces_only_is_no_phrase_and_no_refusal(): void {
		$clean = SettingsPage::sanitize( array( 'call_desk' => '   ' ) );
		self::assertSame( '', $clean['call_desk'] );
		self::assertSame( array(), get_settings_errors( Settings::OPTION ) );
	}

	public function test_the_refusals_are_read_by_key(): void {
		self::assertSame( array( 'call_desk', 'call_alone', 'chime' ), array_keys( SettingsPage::refusals() ) );
	}

	public function test_general_enqueues_the_key_and_the_image_field_and_no_sound(): void {
		$this->enqueue( SettingsPage::TAB_GENERAL );
		self::assertTrue( wp_script_is( 'waitcast-admin-key', 'enqueued' ) );
		self::assertGreaterThan( 0, did_action( 'wp_enqueue_media' ) );
		self::assertFalse( wp_script_is( 'waitcast-admin-sound', 'enqueued' ) );
	}

	public function test_panels_enqueues_the_sound_card_and_no_key(): void {
		$device = did_action( 'site_pwa_device' );
		$this->enqueue( SettingsPage::TAB_PANELS );
		self::assertSame( $device + 1, did_action( 'site_pwa_device' ) );
		self::assertTrue( wp_script_is( Voice::SCRIPT, 'enqueued' ) );
		self::assertTrue( wp_script_is( AdminRest::SCRIPT, 'registered' ) );
		self::assertTrue( wp_script_is( 'waitcast-admin-sound', 'enqueued' ) );
		self::assertSame( array( Voice::SCRIPT, AdminRest::SCRIPT ), wp_scripts()->registered['waitcast-admin-sound']->deps );
		$data = (string) wp_scripts()->get_data( 'waitcast-admin-sound', 'data' );
		self::assertStringContainsString( 'waitcastSound', $data );
		self::assertStringContainsString( 'devices', $data );
		self::assertFalse( wp_script_is( 'waitcast-admin-key', 'enqueued' ) );
		self::assertSame( 0, did_action( 'wp_enqueue_media' ) );
	}

	public function test_issuing_enqueues_nothing(): void {
		$this->enqueue( SettingsPage::TAB_DEVICES );
		self::assertFalse( wp_script_is( 'waitcast-admin-key', 'enqueued' ) );
		self::assertFalse( wp_script_is( 'waitcast-admin-sound', 'enqueued' ) );
	}

	public function test_the_sound_card_groups_panels_by_location_case_aside(): void {
		$beta  = (int) Locations::insert( array( 'name' => 'Beta' ) );
		$alpha = (int) Locations::insert( array( 'name' => 'alpha' ) );
		$door  = $this->panel( $beta, 'A door' );
		$hall  = $this->panel( $alpha, 'B hall' );
		$side  = $this->panel( $alpha, 'C side' );
		Pairing::revoke( $this->panel( $alpha, 'D gone' ), get_current_user_id(), time() );
		self::assertSame(
			array(
				array(
					'location' => 'alpha',
					'panels'   => array(
						$hall => 'B hall',
						$side => 'C side',
					),
				),
				array(
					'location' => 'Beta',
					'panels'   => array( $door => 'A door' ),
				),
			),
			SettingsPage::soundPanels()
		);
	}

	public function test_the_sound_card_sorts_a_capital_after_a_lower_case_letter_that_comes_before_it(): void {
		$alpha = (int) Locations::insert( array( 'name' => 'alpha' ) );
		$beta  = (int) Locations::insert( array( 'name' => 'Beta' ) );
		$this->panel( $alpha, 'A door' );
		$this->panel( $beta, 'B hall' );
		self::assertSame( array( 'alpha', 'Beta' ), array_column( SettingsPage::soundPanels(), 'location' ) );
	}

	public function test_the_screen_finds_its_template_by_the_plugins_path(): void {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			SettingsPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertStringContainsString( 'waitcast_settings', $html );
	}
}
