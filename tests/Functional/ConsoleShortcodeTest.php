<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shortcode;
use WP_UnitTestCase;

/**
 * The console's shortcode: what a visitor, a user without the role and an
 * operator get, and that its assets load only for the operator.
 *
 * @covers \WaitCast\Console\Shortcode
 */
final class ConsoleShortcodeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_scripts()->registered = array();
		wp_scripts()->queue      = array();
		wp_styles()->registered  = array();
		wp_styles()->queue       = array();
		Shortcode::add();
	}

	public function test_a_visitor_gets_a_sign_in_link_and_no_assets(): void {
		wp_set_current_user( 0 );
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'Sign in to open the console.', $html );
		self::assertStringContainsString( 'wp-login.php', $html );
		self::assertStringNotContainsString( 'data-wc-console="root"', $html );
		self::assertFalse( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );
		self::assertFalse( wp_style_is( Shortcode::HANDLE, 'enqueued' ) );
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

		$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
		self::assertSame( 1, preg_match( '/var waitcastConsole = (\{.*\});/s', $data, $match ) );
		$config = json_decode( $match[1], true );
		self::assertIsArray( $config );
		self::assertStringEndsWith( '/waitcast/v1/console', $config['root'] );
		self::assertSame( wp_create_nonce( 'wp_rest' ), $config['nonce'] );
		self::assertStringContainsString( 'action=logout', $config['logout'] );
		self::assertSame( Shortcode::strings(), $config['strings'] );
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
