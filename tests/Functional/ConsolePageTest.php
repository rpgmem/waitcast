<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ConsolePage;
use WaitCast\Admin\Menu;
use WaitCast\Console\AppScreen;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * WaitCast → Operator console (#127): where operators open the console,
 * the shortcode to place it and the steps to set an operator up.
 *
 * @covers \WaitCast\Admin\ConsolePage
 */
final class ConsolePageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$_GET               = array();
		AssetQueues::reset();
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		ConsolePage::render();
		return (string) ob_get_clean();
	}

	private function page( string $content, array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Reception desk',
				'post_content' => $content,
			)
		);
	}

	public function test_it_is_a_section_of_the_service_group_for_location_managers(): void {
		$section = Menu::sections()[ Menu::CONSOLE ];
		self::assertSame( 'service', $section['group'] );
		self::assertSame( ConsolePage::class, $section['page'] );
		self::assertSame( Roles::MANAGE_LOCATIONS, ConsolePage::CAPABILITY );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertTrue( Menu::can( Menu::CONSOLE ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertFalse( Menu::can( Menu::CONSOLE ) );
	}

	public function test_only_published_public_pages_holding_the_shortcode_are_listed(): void {
		$page = $this->page( '<!-- wp:shortcode -->[waitcast_console]<!-- /wp:shortcode -->' );
		$this->page( 'Talk about [waitcast_console_other] here.', array( 'post_title' => 'Lookalike' ) );
		$this->page( '[waitcast_console]', array( 'post_status' => 'draft', 'post_title' => 'Draft' ) );
		$this->page( '[waitcast_console]', array( 'post_password' => 'fake-secret', 'post_title' => 'Locked' ) );
		$this->page( 'No console.', array( 'post_title' => 'Other' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = ConsolePage::pages();
		self::assertCount( 1, $pages );
		self::assertSame( 'Reception desk', $pages[0]['title'] );
		self::assertSame( get_permalink( $page ), $pages[0]['url'] );
		self::assertSame( get_edit_post_link( $page, 'raw' ), $pages[0]['edit'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( '', ConsolePage::pages()[0]['edit'], 'No edit link for someone who may not edit the page.' );
	}

	public function test_a_page_with_no_title_is_still_named(): void {
		$this->page( '[waitcast_console]', array( 'post_title' => '' ) );
		self::assertSame( '(no title)', ConsolePage::pages()[0]['title'] );
	}

	public function test_the_screen_lists_each_address_with_copy_and_qr(): void {
		$page = $this->page( '[waitcast_console]' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->render();
		$url  = (string) get_permalink( $page );

		self::assertStringContainsString( 'data-wc-copy="' . esc_attr( $url ) . '"', $html );
		self::assertStringContainsString( 'data-wc-qr="' . esc_attr( $url ) . '"', $html );
		self::assertStringContainsString( 'data-wc-copy="[waitcast_console]"', $html, 'The shortcode has its own Copy.' );
		self::assertStringContainsString( esc_url( admin_url( 'users.php' ) ), $html );
		self::assertStringContainsString( esc_url( Menu::url( Menu::LOCATIONS ) ), $html );
		self::assertStringContainsString( '#waitcast-doc-console', $html );
		self::assertStringNotContainsString( 'No published page holds the console yet.', $html );
		self::assertStringNotContainsString( 'In the Site PWA app', $html, 'Without Site PWA there is no app address.' );
	}

	public function test_with_no_page_the_screen_says_so_and_hides_what_the_user_may_not_open(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'No published page holds the console yet.', $html );
		self::assertStringNotContainsString( 'users.php', $html, 'A manager may not list users.' );
		self::assertStringContainsString( esc_url( Menu::url( Menu::LOCATIONS ) ), $html );
	}

	public function test_the_app_address_is_the_site_pwa_screen_only_where_that_plugin_runs(): void {
		self::assertSame( '', ConsolePage::app() );
		add_filter( 'site_pwa_device_api', static fn(): int => 1 );
		self::assertSame( AppScreen::url(), ConsolePage::app() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->render();
		self::assertStringContainsString( 'In the Site PWA app', $html );
		self::assertStringContainsString( 'data-wc-qr="' . esc_attr( AppScreen::url() ) . '"', $html );
	}

	public function test_someone_without_the_capability_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$this->expectException( \WPDieException::class );
		ConsolePage::render();
	}

	public function test_the_screen_loads_the_encoder_and_its_script(): void {
		ConsolePage::enqueue();
		self::assertTrue( wp_script_is( 'waitcast-admin-console' ) );
		self::assertContains( 'waitcast-qr', wp_scripts()->registered['waitcast-admin-console']->deps );
	}
}
