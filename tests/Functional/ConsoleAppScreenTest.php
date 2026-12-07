<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\AppScreen;
use WaitCast\Console\Shortcode;
use WP_UnitTestCase;

/**
 * The console as a Site PWA app screen (#66): registered only for the
 * contract it is written for, gated on the operator's capability, and drawing
 * the shortcode's markup with End shift coming back to the screen.
 *
 * @covers \WaitCast\Console\AppScreen
 * @covers \WaitCast\Console\Shortcode
 */
final class ConsoleAppScreenTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_scripts()->registered = array();
		wp_scripts()->queue      = array();
		wp_styles()->registered  = array();
		wp_styles()->queue       = array();
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_register_screens' );
		remove_all_filters( 'site_pwa_app_prefix' );
		parent::tear_down();
	}

	/**
	 * A registry shaped like Site PWA's, recording what it was given.
	 */
	private static function registry(): object {
		return new class() {
			/**
			 * Screens added, by id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $added = array();

			/**
			 * Record a screen.
			 *
			 * @param string               $id   The screen's id.
			 * @param array<string, mixed> $args Its arguments.
			 */
			public function add( string $id, array $args ): bool {
				$this->added[ $id ] = $args;
				return true;
			}
		};
	}

	public function test_it_hooks_the_app_registration_with_both_arguments(): void {
		AppScreen::register();
		self::assertSame( 10, has_action( 'site_pwa_register_screens', array( AppScreen::class, 'add' ) ) );

		$registry = self::registry();
		do_action( 'site_pwa_register_screens', $registry, 1 );
		self::assertArrayHasKey( AppScreen::ID, $registry->added, 'the action hands over the registry and the version' );
	}

	public function test_it_registers_a_more_operator_screen_on_contract_1(): void {
		$registry = self::registry();
		AppScreen::add( $registry, 1 );
		$screen = $registry->added[ AppScreen::ID ] ?? null;
		self::assertIsArray( $screen );
		self::assertSame( 'WaitCast console', $screen['label'] );
		self::assertSame( 'megaphone', $screen['icon'] );
		self::assertSame( 'more', $screen['place'] );
		self::assertSame( 'operator', $screen['section'] );
		self::assertSame( 'Call tickets at your desk', $screen['subtitle'] );
		self::assertSame( Roles::CALL, $screen['capability'] );
		self::assertSame( array( AppScreen::class, 'render' ), $screen['render'] );
		self::assertTrue( is_callable( $screen['render'] ) );
	}

	/**
	 * Contract versions and registries the screen must not register on.
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function refused(): array {
		return array(
			'a newer contract'        => array( true, 2 ),
			'the version as a string' => array( true, '1' ),
			'no version'              => array( true, 0 ),
			'not a registry'          => array( false, 1 ),
		);
	}

	/**
	 * @dataProvider refused
	 *
	 * @param mixed $registry Whether to pass a registry; otherwise a plain object.
	 * @param mixed $api      The contract version.
	 */
	public function test_it_registers_nothing_on_another_contract_or_registry( $registry, $api ): void {
		$screens = $registry ? self::registry() : new \stdClass();
		AppScreen::add( $screens, $api );
		self::assertSame( array(), $registry ? $screens->added : array(), 'nothing registered' );
	}

	public function test_the_screen_draws_the_console_and_end_shift_keeps_the_sign_in(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$html = AppScreen::render();
		self::assertStringContainsString( 'data-wc-console="root"', $html );
		self::assertTrue( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );

		$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
		self::assertSame( 1, preg_match( '/var waitcastConsole = (\{.*\});/s', $data, $match ) );
		$config = json_decode( $match[1], true );
		self::assertIsArray( $config );
		self::assertSame( '', $config['logout'], 'End shift keeps the app\'s sign-in.' );
		self::assertSame( '1', $config['app'], 'wp_localize_script() writes a true as "1".' );
	}

	public function test_a_user_without_the_role_is_told_inside_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$html = AppScreen::render();
		self::assertStringContainsString( 'Ask a manager for the operator role.', $html );
		self::assertFalse( wp_script_is( Shortcode::HANDLE, 'enqueued' ) );
	}

	public function test_the_address_follows_the_app_prefix_as_site_pwa_reads_it(): void {
		self::assertSame( home_url( '/app/s/waitcast-console/' ), AppScreen::url() );
		add_filter( 'site_pwa_app_prefix', static fn(): string => '/My_App/' );
		self::assertSame( home_url( '/myapp/s/waitcast-console/' ), AppScreen::url() );
		remove_all_filters( 'site_pwa_app_prefix' );
		add_filter( 'site_pwa_app_prefix', static fn(): string => '///' );
		self::assertSame( home_url( '/app/s/waitcast-console/' ), AppScreen::url(), 'an empty prefix falls back' );
	}
}
