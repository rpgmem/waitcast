<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Content\Media;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * WaitCast → Content (#36): who reaches it, what the script starts from, and
 * the strings and fields the template gives it.
 *
 * @covers \WaitCast\Admin\ContentPage
 */
final class ContentPageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_styles()->queue  = array();
		wp_scripts()->queue = array();
	}

	private function manager(): int {
		$id = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		wp_set_current_user( $id );
		return $id;
	}

	public function test_the_menu_opens_on_content_for_whoever_manages_content(): void {
		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test reads the menu this call builds.
		$this->manager();
		ContentPage::menu();
		self::assertContains( ContentPage::SLUG, array_column( $menu, 2 ) );
		$entry = array_values( array_filter( $menu, static fn( array $item ): bool => ContentPage::SLUG === $item[2] ) )[0];
		self::assertSame( Roles::MANAGE_CONTENT, $entry[1] );
		self::assertStringStartsWith( 'data:image/svg+xml;base64,', $entry[6] );
		self::assertStringContainsString( 'stroke="black"', (string) base64_decode( substr( $entry[6], 26 ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads back the menu's data URI.
		self::assertSame( array( ContentPage::SLUG ), array_column( $submenu[ ContentPage::SLUG ], 2 ) );
	}

	public function test_an_operator_or_an_editor_is_refused(): void {
		foreach ( array( Roles::OPERATOR, 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			self::assertFalse( current_user_can( ContentPage::CAPABILITY ), $role );
			try {
				ContentPage::render();
				self::fail( 'The screen rendered for ' . $role );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
	}

	public function test_the_assets_load_on_this_screen_only(): void {
		$this->manager();
		ContentPage::enqueue( 'settings_page_waitcast' );
		self::assertFalse( wp_script_is( 'waitcast-admin-content' ) );

		ContentPage::enqueue( 'toplevel_page_' . ContentPage::SLUG );
		self::assertTrue( wp_script_is( 'waitcast-admin-content' ) );
		self::assertTrue( wp_style_is( 'waitcast-admin' ) );
		self::assertTrue( wp_script_is( 'media-editor' ), 'The Media Library picker loads with it.' );
		$data = (string) wp_scripts()->get_data( 'waitcast-admin-content', 'data' );
		self::assertStringContainsString( 'var waitcastContent = ', $data );
	}

	public function test_the_script_starts_from_the_locations_their_panels_and_the_limits(): void {
		$this->manager();
		$first  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$second = (int) Locations::insert( array( 'name' => 'Library' ) );
		$panel  = Pairing::create( Devices::KIND_PANEL, $first, 'Hall screen', 1, time() );
		$issuer = Pairing::create( Devices::KIND_ISSUER, $first, 'Totem', 1, time() );
		self::assertIsArray( $panel );
		self::assertIsArray( $issuer );
		$claimed = Pairing::claim( $panel['code'], '', time() );
		self::assertIsArray( $claimed );
		self::assertIsArray( Pairing::claim( $issuer['code'], '', time() ) );
		$gone = Pairing::create( Devices::KIND_PANEL, $first, 'Old screen', 1, time() );
		self::assertIsArray( $gone );
		$revoked = Pairing::claim( $gone['code'], '', time() );
		self::assertIsArray( $revoked );
		self::assertTrue( Devices::update( (int) $revoked['device']['id'], array( 'revoked_at' => time() ) ) );

		$data = ContentPage::data();
		self::assertSame( rest_url( 'waitcast/v1/' ), $data['rest'] );
		self::assertSame( 1, wp_verify_nonce( $data['nonce'], 'wp_rest' ) );
		self::assertSame( Schedule::LIMIT_BYTES, $data['limit'] );
		self::assertSame(
			array(
				array(
					'id'     => $first,
					'name'   => 'Reception',
					'panels' => array(
						array(
							'id'    => (int) $claimed['device']['id'],
							'label' => 'Hall screen',
						),
					),
				),
				array(
					'id'     => $second,
					'name'   => 'Library',
					'panels' => array(),
				),
			),
			$data['locations'],
			'Only panels still paired are offered, never an issuer or a revoked panel (#117).'
		);
		self::assertSame( array( 'image/jpeg', 'image/png', 'image/webp', 'video/mp4' ), $data['types']['screen'] );
		self::assertSame( Media::TYPES['music'], $data['types']['music'] );
	}

	public function test_the_posts_form_offers_the_categories_and_what_the_card_shows(): void {
		$this->manager();
		Locations::insert( array( 'name' => 'Reception' ) );
		self::assertSame( rest_url( 'wp/v2/search' ), ContentPage::data()['search'] );
		$news   = self::factory()->category->create( array( 'name' => 'News & events' ) );
		$sports = self::factory()->category->create( array( 'name' => 'Arts' ) );
		$names  = array_column( ContentPage::categories(), 'name', 'id' );
		self::assertSame( 'News & events', $names[ $news ], 'A name is text, not markup.' );
		self::assertArrayHasKey( $sports, $names, 'An empty category is offered too.' );
		self::assertSame( array( 'Arts', 'News & events', 'Uncategorized' ), array_values( $names ), 'By name.' );

		ob_start();
		ContentPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( '<template data-wc-draft-template="post">', $html );
		self::assertStringContainsString( 'data-wc-post-select', $html );
		self::assertStringContainsString( 'data-wc-kind="post"', $html );
		self::assertSame( 2, substr_count( $html, 'name="post_categories" value="' . $news . '"' ), 'In the new item and in an item\'s rules.' );
		self::assertStringContainsString( 'News &amp; events', $html );
		self::assertSame( 6, substr_count( $html, 'name="post_show"' ) );
		self::assertSame( 1, substr_count( $html, 'name="post_show" value="' . ContentItems::SHOW_EXCERPT . '" checked' ), 'Only the new item starts with the excerpt on.' );
		self::assertStringNotContainsString( 'name="post_show" value="' . ContentItems::SHOW_DATE . '" checked', $html );
		self::assertStringContainsString( 'max="' . ContentItems::POST_COUNT_MAX . '"', $html );

		// The default category is never deleted while it is the default.
		update_option( 'default_category', 0 );
		foreach ( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids' ) ) as $id ) {
			wp_delete_term( (int) $id, 'category' );
		}
		ob_start();
		ContentPage::render();
		self::assertStringNotContainsString( 'name="post_categories"', (string) ob_get_clean(), 'No category, no box.' );
	}

	public function test_the_template_holds_the_strings_the_fields_and_no_item(): void {
		$this->manager();
		Locations::insert( array( 'name' => 'Reception' ) );
		ob_start();
		ContentPage::render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-wc-content', $html );
		self::assertStringContainsString( '<template data-wc-item>', $html );
		self::assertStringContainsString( 'data-wc-add="screen"', $html );
		self::assertStringContainsString( 'data-wc-add="music"', $html );
		self::assertStringContainsString( '<template data-wc-draft-template="page">', $html );
		self::assertSame( 1, substr_count( $html, 'data-wc-add-menu' ), 'One Add button on the screen list.' );
		foreach ( array( 'page', 'latest', 'one' ) as $type ) {
			self::assertStringContainsString( 'data-wc-draft="' . $type . '"', $html );
		}
		foreach ( array( 'duration', 'reload', 'starts_on', 'ends_on', 'time_from', 'time_to' ) as $field ) {
			self::assertStringContainsString( 'name="' . $field . '"', $html );
		}
		self::assertSame( 7, substr_count( $html, 'name="weekdays"' ) );
		self::assertStringContainsString( '{{used}} of {{limit}}', $html );
		self::assertStringContainsString( '{{seconds}} s', $html );
		self::assertStringContainsString( 'Removed. The file stays in the Media Library.', $html );
		self::assertStringNotContainsString( 'Reception', $html, 'The locations reach the script, not the markup.' );
	}

	public function test_the_weekdays_start_on_the_site_s_first_day(): void {
		update_option( 'start_of_week', 1 );
		$days = ContentPage::weekdays();
		self::assertSame( array( 1, 2, 3, 4, 5, 6, 0 ), array_keys( $days ) );
		self::assertSame( 'Mon', $days[1] );
		self::assertSame( 'Sun', $days[0] );

		update_option( 'start_of_week', 0 );
		self::assertSame( 0, array_key_first( ContentPage::weekdays() ) );
	}

	public function test_the_hooks_are_registered(): void {
		ContentPage::register();
		self::assertSame( 10, has_action( 'admin_menu', array( ContentPage::class, 'menu' ) ) );
		self::assertSame( 10, has_action( 'admin_enqueue_scripts', array( ContentPage::class, 'enqueue' ) ) );
	}
}
