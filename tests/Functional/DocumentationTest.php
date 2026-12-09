<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\Documentation;
use WaitCast\Admin\Menu;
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

	public function test_every_waitcast_section_has_a_topic_and_a_known_address(): void {
		$sections = array_keys( Menu::sections() );
		self::assertGreaterThanOrEqual( 10, count( $sections ), 'the scan read the WaitCast menu' );
		self::assertSame( Menu::DOCS, end( $sections ), 'Documentation is the menu\'s last entry' );

		$documented = array();
		foreach ( Documentation::topics() as $topic ) {
			$documented = array_merge( $documented, array( $topic['screen'] ), $topic['also'] ?? array() );
		}
		$documented = array_values( array_filter( $documented ) );
		foreach ( $sections as $section ) {
			if ( Menu::DOCS === $section ) {
				continue;
			}
			self::assertContains( $section, $documented, "The {$section} section has no documentation topic." );
		}
		foreach ( $documented as $section ) {
			self::assertContains( $section, $sections, "A topic documents {$section}, which is not a section." );
		}
		foreach ( Documentation::steps() as $id => $step ) {
			self::assertContains( $step['screen'], $sections, "The {$id} step names no section." );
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

	public function test_the_screen_opens_with_the_author_and_the_repository_from_the_header(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$credits = Documentation::credits();
		self::assertSame( 'https://github.com/rpgmem/waitcast', $credits['plugin_uri'] );
		self::assertNotSame( '', $credits['author'] );
		self::assertNotSame( '', $credits['author_uri'] );

		$html  = $this->render();
		$about = strpos( $html, 'id="waitcast-doc-about"' );
		self::assertIsInt( $about );
		self::assertLessThan( strpos( $html, 'id="waitcast-doc-start"' ), $about, 'The card opens the screen.' );
		self::assertStringContainsString( 'Complete Plugin Documentation', $html );
		// wp_kses_post() may reorder the attributes (WordPress 7.0 does), so each is read on its own.
		self::assertSame( 1, preg_match( '#<a ([^>]*)>' . preg_quote( esc_html( $credits['author'] ), '#' ) . '</a>#', $html, $link ), 'The author is linked.' );
		self::assertStringContainsString( 'href="' . esc_url( $credits['author_uri'] ) . '"', $link[1] );
		self::assertStringContainsString( 'target="_blank"', $link[1] );
		self::assertStringContainsString( 'rel="noopener noreferrer"', $link[1] );
		self::assertStringContainsString( '>github.com/rpgmem/waitcast</a>', $html );
		self::assertStringContainsString( 'AGPLv3', $html );
	}

	public function test_the_quick_navigation_follows_the_menu_groups(): void {
		$tree   = Documentation::tree();
		$topics = array_merge( ...array_column( $tree, 'topics' ) );
		self::assertSame( array_keys( Documentation::topics() ), $topics, 'Every topic once, in the page\'s order.' );
		foreach ( $tree as $node ) {
			foreach ( $node['topics'] as $topic ) {
				$screen = Documentation::topics()[ $topic ]['screen'];
				self::assertSame( '' === $screen ? '' : Menu::sections()[ $screen ]['group'], $node['group'], $topic );
			}
			self::assertSame( '' === $node['group'] ? '' : Menu::groups()[ $node['group'] ], $node['title'] );
			if ( '' === $node['group'] ) {
				self::assertCount( 1, $node['topics'], 'A topic of its own is a leaf.' );
			}
		}
		self::assertSame( array( 'operation', 'service', 'screens', 'settings' ), array_values( array_filter( array_column( $tree, 'group' ) ) ), 'Each group once, in the menu\'s order.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->render();
		self::assertSame( 4, substr_count( $html, '<li class="wc-docs-branch">' ) );
		self::assertStringContainsString( 'data-wc-docs-search', $html );
	}

	public function test_the_search_script_loads_with_the_screen(): void {
		Documentation::enqueue();
		self::assertTrue( wp_script_is( 'waitcast-admin-docs' ) );
	}

	public function test_a_section_topic_wears_the_icon_of_its_menu_entry(): void {
		foreach ( Documentation::topics() as $topic => $info ) {
			if ( '' !== $info['screen'] && ! isset( $info['also'] ) ) {
				self::assertSame( Menu::sections()[ $info['screen'] ]['icon'], $info['icon'], $topic );
			}
		}
	}

	public function test_the_steps_follow_the_site(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$html = $this->render();
		foreach ( array( 'location', 'desk', 'issuer', 'panel', 'content' ) as $step ) {
			self::assertFalse( self::done( $html, $step ), $step );
		}
		self::assertSame( Encryption::hasOwnKey(), self::done( $html, 'key' ) );
		self::assertStringContainsString( 'steps to go', $html );
		self::assertTrue( self::done( $html, 'people' ), 'the manager signed in counts as staff' );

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

	public function test_an_administrator_alone_leaves_the_people_step_open(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertFalse( self::done( $this->render(), 'people' ) );
		self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertTrue( self::done( $this->render(), 'people' ) );
	}

	public function test_a_step_links_only_to_a_screen_the_user_opens(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( '', Documentation::link( Menu::GENERAL ), 'a manager cannot open Settings' );
		self::assertSame( '', Documentation::link( 'unknown' ) );
		self::assertSame( Menu::url( Menu::DEVICES ), Documentation::link( Menu::DEVICES ) );
		self::assertStringNotContainsString( 'section=' . Menu::GENERAL . '"', $this->render() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertStringContainsString( 'section=' . Menu::GENERAL . '"', $this->render() );
	}

	public function test_an_operator_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$this->expectException( \WPDieException::class );
		Documentation::render();
	}

}
