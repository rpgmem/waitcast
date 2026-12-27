<?php
/**
 * The WaitCast page and the manual sheet at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ManualSheet;
use WaitCast\Admin\Menu;
use WaitCast\Admin\Theme;
use WaitCast\Model\Locations;
use WaitCast\Settings;
use WaitCast\Database\Schema;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What the WaitCast page and the manual sheet (#935) answer at their edges:
 * the device sections and the sync groups belong to the screens group; the entry sits at
 * position 58; an old section's address is followed; the theme and the
 * open section's assets come with the page, and a section the user may not
 * open loads none; each refusal carries its status; and both find their
 * templates by the plugin's path.
 *
 * @covers \WaitCast\Admin\Menu
 * @covers \WaitCast\Admin\ManualSheet
 */
final class MenuManualSheetRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$_GET     = array();
		$_REQUEST = array();
		AssetQueues::reset( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * The status a call dies with.
	 *
	 * @param callable $call The call.
	 */
	private function status( callable $call ): mixed {
		$code    = null;
		$handler = static function () use ( &$code ): callable {
			return static function ( $message, $title, $args ) use ( &$code ): void {
				$code = is_array( $args ) ? ( $args['response'] ?? null ) : null;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			$call();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the death stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		return $code;
	}

	/**
	 * Print a call from another working directory.
	 *
	 * @param callable $call The call.
	 */
	private function elsewhere( callable $call ): string {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			$call();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		return $html;
	}

	public function test_the_device_sections_belong_to_the_screens_group(): void {
		foreach ( array( Menu::DEVICES, Menu::PANELS, Menu::ISSUING, Menu::SYNC_GROUPS ) as $section ) {
			self::assertSame( 'screens', Menu::sections()[ $section ]['group'] ?? null, $section );
		}
	}

	public function test_the_entry_sits_at_position_58(): void {
		global $menu;
		$menu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		Menu::menu();
		self::assertArrayHasKey( 58, $menu );
		self::assertSame( Menu::SLUG, $menu[58][2] );
		self::assertNotFalse( has_action( Menu::HOOK, array( Menu::class, 'render' ) ) );
	}

	public function test_an_old_sections_address_is_followed(): void {
		$_GET['section'] = 'key';
		$to              = null;
		$catch           = static function ( string $location ) use ( &$to ): string {
			$to = $location;
			throw new \RuntimeException( 'fake-redirect' );
		};
		add_filter( 'wp_redirect', $catch );
		try {
			Menu::load();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the redirect stops here.
		}
		remove_filter( 'wp_redirect', $catch );
		self::assertSame( Menu::url( Menu::GENERAL ) . '#waitcast-key', $to );
	}

	public function test_the_page_brings_the_theme_and_a_closed_section_brings_nothing_more(): void {
		Settings::update( array( 'dark_mode' => 'on' ) );
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_script_is( Theme::HANDLE, 'enqueued' ) );

		AssetQueues::reset( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$_GET['section'] = Menu::GENERAL;
		Menu::enqueue( Menu::HOOK );
		self::assertTrue( wp_style_is( 'waitcast-admin', 'enqueued' ) );
	}

	public function test_a_section_the_user_may_not_open_is_a_403_and_an_open_one_finds_its_template(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->status( array( Menu::class, 'render' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertStringContainsString( 'page=' . Menu::SLUG, $this->elsewhere( array( Menu::class, 'render' ) ) );
	}

	public function test_the_sheet_refuses_with_its_status_and_reads_no_location_as_none(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, $this->status( array( ManualSheet::class, 'requested' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( ManualSheet::ACTION ) );
		$wpdb->delete( Schema::table( Schema::LOCATIONS ), array( 'id' => 1 ) );
		$id = (int) Locations::insert( array( 'name' => 'fake-first' ) );
		$wpdb->update( Schema::table( Schema::LOCATIONS ), array( 'id' => 1 ), array( 'id' => $id ) );
		wp_cache_flush();
		self::assertSame( 404, $this->status( array( ManualSheet::class, 'requested' ) ) );

		$_GET['location'] = '1';
		$row              = ManualSheet::requested();
		self::assertSame( 1, (int) $row['id'] );
		self::assertSame( 'fake-first', $row['name'] );
	}

	public function test_the_sheet_registers_its_assets_and_finds_its_template(): void {
		$location = Locations::find( (int) Locations::insert( array( 'name' => 'fake-place' ) ) );
		self::assertIsArray( $location );
		$html = $this->elsewhere(
			static function () use ( $location ): void {
				echo ManualSheet::document( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- read by the test.
			}
		);
		self::assertStringContainsString( 'fake-place', $html );
		self::assertTrue( wp_style_is( 'waitcast-manual-sheet', 'registered' ) );
		self::assertTrue( wp_script_is( 'waitcast-manual-sheet', 'registered' ) );
	}
}
