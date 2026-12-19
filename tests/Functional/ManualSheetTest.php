<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\ManualSheet;
use WaitCast\Admin\Menu;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * The sheet of blank tickets a reception fills in by pen (#498): the tab
 * that offers it, the route that prints it and what it prints.
 *
 * @covers \WaitCast\Admin\ManualSheet
 * @covers \WaitCast\Admin\LocationsPage
 */
final class ManualSheetTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$_GET           = array();
		$_REQUEST       = array();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Ask for a location's sheet with a nonce, or without one.
	 *
	 * @param int  $location The location's id.
	 * @param bool $nonce    Whether the request carries the sheet's nonce.
	 */
	private function ask( int $location, bool $nonce = true ): void {
		$_GET     = array( 'location' => (string) $location );
		$_REQUEST = $nonce ? array( '_wpnonce' => wp_create_nonce( ManualSheet::ACTION ) ) : array();
	}

	public function test_the_tab_offers_the_sheet_and_no_save_button(): void {
		$_GET = array(
			'page'     => Menu::SLUG,
			'section'  => Menu::LOCATIONS,
			'location' => (string) $this->location,
			'tab'      => LocationsPage::TAB_SHEET,
		);
		ob_start();
		LocationsPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Download sheet', $html );
		self::assertStringContainsString( esc_url( ManualSheet::url( $this->location ) ), $html );
		self::assertStringContainsString( '15 blank tickets, in 3 columns and 5 rows', $html );
		self::assertStringNotContainsString( 'Save changes', $html, 'The tab has no form to save.' );

		$_GET['tab'] = LocationsPage::TAB_GENERAL;
		ob_start();
		LocationsPage::render();
		self::assertStringContainsString( 'Save changes', (string) ob_get_clean() );
	}

	public function test_the_sheet_link_names_the_location_and_carries_its_nonce(): void {
		// wp_nonce_url() escapes the ampersands for an attribute.
		$url = html_entity_decode( ManualSheet::url( $this->location ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		self::assertSame( ManualSheet::ACTION, $query['action'] ?? null );
		self::assertSame( (string) $this->location, $query['location'] ?? null );
		self::assertSame( 1, wp_verify_nonce( (string) ( $query['_wpnonce'] ?? '' ), ManualSheet::ACTION ) );

		// The plugin registers it only in wp-admin, which a test is not.
		remove_all_actions( 'admin_post_' . ManualSheet::ACTION );
		ManualSheet::register();
		self::assertNotFalse( has_action( 'admin_post_' . ManualSheet::ACTION, array( ManualSheet::class, 'download' ) ) );
	}

	public function test_the_route_refuses_without_the_capability_the_nonce_or_a_location(): void {
		foreach ( array( 'subscriber', Roles::OPERATOR ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->ask( $this->location );
			try {
				ManualSheet::requested();
				self::fail( "The sheet printed for {$role}." );
			} catch ( \WPDieException $e ) {
				self::assertStringContainsString( 'permission', $e->getMessage() );
			}
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$this->ask( $this->location, false );
		try {
			ManualSheet::requested();
			self::fail( 'The sheet printed without its nonce.' );
		} catch ( \WPDieException $e ) {
			self::assertStringNotContainsString( 'permission', $e->getMessage() );
		}

		$this->ask( $this->location + 99 );
		try {
			ManualSheet::requested();
			self::fail( 'The sheet printed for a location that does not exist.' );
		} catch ( \WPDieException $e ) {
			self::assertStringContainsString( 'no longer exists', $e->getMessage() );
		}

		$this->ask( $this->location );
		self::assertSame( $this->location, (int) ManualSheet::requested()['id'] );
	}

	public function test_the_sheet_is_15_tickets_of_a_sector_a_place_a_ticket_box_and_a_name_line(): void {
		$html = ManualSheet::document( (array) Locations::find( $this->location ) );
		self::assertSame( 15, ManualSheet::COLUMNS * ManualSheet::ROWS );
		self::assertSame( 15, substr_count( $html, 'class="wc-sheet-ticket"' ) );
		self::assertSame( 15, substr_count( $html, '<div class="wc-sheet-line">Sector</div>' ), 'Every ticket has a Sector line, filled in by pen (#591).' );
		self::assertSame( 15, substr_count( $html, 'Where it is</div>' ) );
		self::assertSame( 15, substr_count( $html, 'waitcast-icon' ), 'Where it is carries the pin.' );
		self::assertSame( 15, substr_count( $html, '<div class="wc-sheet-code">Ticket</div>' ) );
		self::assertSame( 15, substr_count( $html, '<div class="wc-sheet-name">Name</div>' ) );
		self::assertStringContainsString( '<title>', $html );
		self::assertStringContainsString( 'Manual tickets - Reception', $html, 'A saved PDF is named after the location.' );
		self::assertStringContainsString( 'manual-sheet', $html, 'The sheet links its own stylesheet and script.' );
		self::assertStringNotContainsString( 'wp-admin/css', $html, 'Nothing of the admin is printed.' );

		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/manual-sheet.css' );
		self::assertStringContainsString( 'size: a4 portrait', $css );
		self::assertStringContainsString( 'grid-template-columns: repeat(' . ManualSheet::COLUMNS . ',', $css );
		self::assertStringContainsString( 'grid-template-rows: repeat(' . ManualSheet::ROWS . ',', $css );
	}
}
