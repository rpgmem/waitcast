<?php
/**
 * The app screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Console\AppScreen;
use WP_UnitTestCase;

/**
 * What the console's app screen (#969) answers at its edges: the
 * registration hooked for the two arguments the app passes; a registry
 * that names no contract version left alone; the screen's place among
 * the others; and an app path a filter gives as a number.
 *
 * @covers \WaitCast\Console\AppScreen
 */
final class AppScreenRulesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_register_screens' );
		remove_all_filters( 'site_pwa_app_prefix' );
		parent::tear_down();
	}

	/**
	 * A registry that keeps what it is given.
	 */
	private static function registry(): object {
		return new class() {
			/**
			 * The screens added, by id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $screens = array();

			/**
			 * Add a screen.
			 *
			 * @param string               $id   Its id.
			 * @param array<string, mixed> $args Its settings.
			 */
			public function add( string $id, array $args ): void {
				$this->screens[ $id ] = $args;
			}
		};
	}

	public function test_the_registration_takes_the_two_arguments_the_app_passes(): void {
		global $wp_filter;
		AppScreen::register();
		$callbacks = $wp_filter['site_pwa_register_screens']->callbacks[10];
		self::assertSame( 2, current( $callbacks )['accepted_args'] );
	}

	public function test_a_registry_that_names_no_version_is_left_alone(): void {
		$registry = self::registry();
		AppScreen::add( $registry );
		self::assertSame( array(), $registry->screens );
	}

	public function test_the_screen_takes_its_place(): void {
		$registry = self::registry();
		AppScreen::add( $registry, AppScreen::API );
		self::assertSame( 20, $registry->screens[ AppScreen::ID ]['position'] );
	}

	public function test_an_app_path_given_as_a_number_is_read_as_text(): void {
		add_filter( 'site_pwa_app_prefix', static fn(): int => 7 );
		self::assertSame( home_url( '/7/s/' . AppScreen::ID . '/' ), AppScreen::url() );
	}
}
