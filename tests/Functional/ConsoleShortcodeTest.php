<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Console\AppScreen;
use WaitCast\Console\Session;
use WaitCast\Console\Shortcode;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The console's shortcode: what a visitor, a user without the role and an
 * operator get, and that its assets load only for the operator.
 *
 * @covers \WaitCast\Console\Shortcode
 * @covers \WaitCast\Console\AppScreen
 */
final class ConsoleShortcodeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		AssetQueues::reset( false );
		Shortcode::add();
		remove_all_filters( 'ffc_identity_api' );
	}

	public function test_a_visitor_gets_a_sign_in_link_and_no_assets(): void {
		wp_set_current_user( 0 );
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'Sign in to open the console.', $html );
		self::assertStringContainsString( 'wp-login.php', $html );
		self::assertStringNotContainsString( 'data-wc-console="root"', $html );
		self::assertFalse( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );
		self::assertFalse( wp_style_is( Shortcode::HANDLE, 'enqueued' ) );
		self::assertFalse( wp_script_is( Shortcode::CLOSE_HANDLE, 'registered' ), 'The day close loads only with the console (#761).' );
	}

	public function test_a_user_without_the_role_is_told_and_gets_no_assets(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'Ask a manager for the operator role.', $html );
		self::assertStringNotContainsString( 'data-wc-console="root"', $html );
		self::assertFalse( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );
	}

	public function test_an_operator_gets_the_console_and_what_its_script_needs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'data-wc-console="root"', $html );
		self::assertStringContainsString( 'data-wc-action="call"', $html );
		self::assertTrue( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );
		self::assertTrue( wp_style_is( Shortcode::HANDLE, 'enqueued' ) );
		// The day close (#761) is a dependency of the console's script, and loads only with it.
		self::assertContains( Shortcode::CLOSE_HANDLE, wp_scripts()->registered[ Shortcode::HANDLE ]->deps );
		self::assertSame( array( \WaitCast\Format::SCRIPT ), wp_scripts()->registered[ Shortcode::CLOSE_HANDLE ]->deps );

		$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
		self::assertSame( 1, preg_match( '/var waitcastConsole = (\{.*\});/s', $data, $match ) );
		$config = json_decode( $match[1], true );
		self::assertIsArray( $config );
		self::assertStringEndsWith( '/waitcast/v1/console', $config['root'] );
		self::assertSame( wp_create_nonce( 'wp_rest' ), $config['nonce'] );
		self::assertStringContainsString( 'action=logout', $config['logout'] );
		self::assertSame( Shortcode::strings(), $config['strings'] );
		self::assertSame( (string) Shortcode::HOLD_MS, (string) $config['hold'] );

		// Close the day (#349): the entry beside End shift, its dialog with
		// both modes and the hold, the Undo notice and the closed day.
		self::assertStringContainsString( 'data-wc-action="close-open"', $html );
		self::assertStringContainsString( 'data-wc-console="close-dialog"', $html );
		self::assertStringContainsString( 'value="discard" data-wc-close-mode', $html );
		self::assertStringContainsString( 'value="carry" data-wc-close-mode', $html );
		self::assertStringContainsString( 'data-wc-hold', $html );
		self::assertStringContainsString( 'data-wc-action="close-undo"', $html );
		self::assertStringContainsString( 'data-wc-state="closed"', $html );
		self::assertStringContainsString( 'For 15 seconds you can undo it.', $html );
		self::assertStringContainsString( 'Press and hold for 4 seconds', $html );
	}

	public function test_in_the_app_end_shift_keeps_the_sign_in(): void {
		$user = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		wp_set_current_user( $user );
		// Each enqueue adds its configuration; the last one is what the page gets.
		$config = static function (): array {
			$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
			self::assertGreaterThan( 0, preg_match_all( '/var waitcastConsole = (\{.*?\});\n/s', $data . "\n", $match ) );
			$values = json_decode( (string) end( $match[1] ), true );
			self::assertIsArray( $values );
			return $values;
		};

		Shortcode::enqueue( home_url( '/console/' ) );
		self::assertSame( '', $config()['app'], 'and a false as empty.' );

		$uri                    = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/app/?p=12';
		try {
			self::assertTrue( AppScreen::inApp() );
			Shortcode::enqueue( home_url( '/console/' ) );
			self::assertSame( '', $config()['logout'], 'A page the app shows.' );
			self::assertSame( '1', $config()['app'] );
			$_SERVER['REQUEST_URI'] = '/application/';
			self::assertFalse( AppScreen::inApp() );
		} finally {
			$_SERVER['REQUEST_URI'] = $uri;
		}

		$token                       = \WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		$manager                     = \WP_Session_Tokens::get_instance( $user );
		$session                     = (array) $manager->get( $token );
		$session[ Session::APP_MARK ] = true;
		$manager->update( $token, $session );
		try {
			Shortcode::enqueue( home_url( '/console/' ) );
			self::assertSame( '', $config()['logout'], 'A session the app opened.' );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	public function test_the_entry_form_loads_only_for_who_may_register_while_ffc_offers_it(): void {
		$config = static function (): array {
			$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
			self::assertGreaterThan( 0, preg_match_all( '/var waitcastConsole = (\{.*?\});\n/s', $data . "\n", $match ) );
			$decoded = json_decode( (string) end( $match[1] ), true );
			self::assertIsArray( $decoded );
			return $decoded;
		};
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		wp_set_current_user( $operator );

		// Without Free Form Certificate: the markup is there, hidden, and no script asks for stations.
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'data-wc-access="root" hidden', $html );
		self::assertFalse( wp_script_is( Shortcode::ACCESS_HANDLE, 'enqueued' ) );
		self::assertEmpty( $config()['access'] );

		add_filter( 'ffc_identity_api', static fn(): int => Identity::API );
		do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertTrue( wp_script_is( Shortcode::ACCESS_HANDLE, 'enqueued' ) );
		self::assertNotEmpty( $config()['access'] );

		// An account that may call tickets but not register entries.
		AssetQueues::reset();
		$caller = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $caller )->add_cap( Roles::CALL );
		wp_set_current_user( $caller );
		do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertFalse( wp_script_is( Shortcode::ACCESS_HANDLE, 'enqueued' ) );
		self::assertEmpty( $config()['access'] );
	}

	public function test_a_manage_options_holder_gets_the_console(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertStringContainsString( 'data-wc-console="root"', do_shortcode( '[' . Shortcode::TAG . ']' ) );
	}

	public function test_the_hooks_are_registered(): void {
		Shortcode::register();
		self::assertSame( 10, has_action( 'init', array( Shortcode::class, 'add' ) ) );
		self::assertTrue( shortcode_exists( Shortcode::TAG ) );
	}
}
