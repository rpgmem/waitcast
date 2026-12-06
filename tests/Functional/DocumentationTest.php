<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\Documentation;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\OverviewPage;
use WaitCast\Admin\ReportsPage;
use WaitCast\Admin\SettingsPage;
use WaitCast\Admin\TicketsPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WP_UnitTestCase;

/**
 * WaitCast → Documentation (#54): every WaitCast screen has a topic, every
 * listed topic has its file and every file is listed; the Getting started
 * steps follow the site. It proves a topic exists, never that it says the
 * right thing: a PR that changes what a manager sees updates its topic.
 *
 * @covers \WaitCast\Admin\Documentation
 */
final class DocumentationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
	}

	/**
	 * Print the screen.
	 */
	private function render(): string {
		ob_start();
		Documentation::render();
		return (string) ob_get_clean();
	}

	/**
	 * Whether a step's item is marked done.
	 *
	 * @param string $html The screen.
	 * @param string $step The step id.
	 */
	private static function done( string $html, string $step ): bool {
		self::assertMatchesRegularExpression( '/class="is-(done|todo)" data-waitcast-step="' . $step . '"/', $html, $step );
		return str_contains( $html, 'class="is-done" data-waitcast-step="' . $step . '"' );
	}

	public function test_every_waitcast_screen_has_a_topic_and_a_known_address(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu these calls build.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ContentPage::menu();
		ReportsPage::menu();
		TicketsPage::menu();
		OverviewPage::menu();
		LocationsPage::menu();
		DevicesPage::menu();
		SettingsPage::menu(); // Priority 12, before Documentation's 13.
		Documentation::menu();

		$screens = array_column( $submenu[ ContentPage::SLUG ] ?? array(), 2 );
		self::assertGreaterThanOrEqual( 5, count( $screens ), 'the scan read the WaitCast menu' );
		self::assertSame( Documentation::SLUG, end( $screens ), 'Documentation is the menu\'s last entry' );
		self::assertContains( SettingsPage::SLUG, $screens, 'Settings is in the WaitCast menu' );

		$documented = array_filter( array_column( Documentation::topics(), 'screen' ) );
		foreach ( $screens as $screen ) {
			if ( Documentation::SLUG === $screen ) {
				continue;
			}
			self::assertContains( $screen, $documented, "The {$screen} screen has no documentation topic." );
			self::assertArrayHasKey( $screen, Documentation::screens(), "The {$screen} screen has no address." );
		}
		foreach ( $documented as $screen ) {
			self::assertContains( $screen, $screens, "A topic documents {$screen}, which is not a screen." );
		}
		foreach ( Documentation::steps() as $id => $step ) {
			self::assertArrayHasKey( $step['screen'], Documentation::screens(), "The {$id} step names no screen." );
		}
	}

	public function test_every_topic_has_its_file_and_every_file_a_topic(): void {
		$listed = array_keys( Documentation::topics() );
		foreach ( $listed as $topic ) {
			self::assertFileExists( Documentation::file( $topic ) );
		}
		$files = array_map( static fn( string $file ): string => basename( $file, '.php' ), (array) glob( dirname( Documentation::file( 'x' ) ) . '/*.php' ) );
		self::assertNotEmpty( $files, 'the scan found the topics directory' );
		sort( $files );
		sort( $listed );
		self::assertSame( $listed, $files, 'a file in templates/docs/ that no topic lists is never shown' );
	}

	public function test_the_screen_draws_a_card_per_topic_and_the_topic_list(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$html = $this->render();
		self::assertSame( count( Documentation::topics() ), substr_count( $html, 'class="wc-admin-card wc-docs-topic"' ) );
		foreach ( array_keys( Documentation::topics() ) as $topic ) {
			self::assertStringContainsString( 'href="#waitcast-doc-' . $topic . '"', $html );
		}
		self::assertStringContainsString( '<code>[waitcast_console]</code>', $html );
		self::assertStringContainsString( '10 minutes', $html );
	}

	public function test_the_steps_follow_the_site(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$html = $this->render();
		foreach ( array( 'location', 'desk', 'issuer', 'panel', 'content' ) as $step ) {
			self::assertFalse( self::done( $html, $step ), $step );
		}
		self::assertSame( Encryption::hasOwnKey(), self::done( $html, 'key' ) );
		self::assertStringContainsString( 'steps to go', $html );

		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk 1',
			)
		);
		ContentItems::insert(
			array(
				'location_id' => $location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/news',
			)
		);
		$pairing = Pairing::create( Devices::KIND_ISSUER, $location, 'Kiosk', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		$panel = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $panel );
		$claim = Pairing::claim( $panel['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		Pairing::revoke( (int) $claim['device']['id'], 1, time() );

		$html = $this->render();
		foreach ( array( 'location', 'desk', 'issuer', 'content' ) as $step ) {
			self::assertTrue( self::done( $html, $step ), $step );
		}
		self::assertFalse( self::done( $html, 'panel' ), 'a revoked panel is not a paired one' );
	}

	public function test_a_step_links_only_to_a_screen_the_user_opens(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( '', Documentation::link( SettingsPage::SLUG ), 'a manager cannot open Settings' );
		self::assertSame( '', Documentation::link( 'unknown' ) );
		self::assertStringContainsString( 'page=' . DevicesPage::SLUG, Documentation::link( DevicesPage::SLUG ) );
		self::assertStringNotContainsString( 'page=' . SettingsPage::SLUG . '"', $this->render() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertStringContainsString( 'admin.php?page=' . SettingsPage::SLUG . '"', $this->render() );
	}

	public function test_an_operator_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$this->expectException( \WPDieException::class );
		Documentation::render();
	}

	public function test_the_style_loads_on_this_screen_only(): void {
		wp_styles()->queue = array();
		Documentation::enqueue( 'toplevel_page_' . ContentPage::SLUG );
		self::assertFalse( wp_style_is( 'waitcast-admin' ) );
		Documentation::enqueue( get_plugin_page_hookname( Documentation::SLUG, ContentPage::SLUG ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
		wp_styles()->queue = array();
	}
}
