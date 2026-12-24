<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
use WaitCast\Content\PdfPages;
use WaitCast\Content\Schedule;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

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
		AssetQueues::reset();
		delete_option( PdfPages::CHECK_OPTION );
	}

	private function manager(): int {
		$id = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		wp_set_current_user( $id );
		return $id;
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
					'order'  => 'sequential',
					'music'  => 'sequential',
					'panels' => array(
						array(
							'id'    => (int) $claimed['device']['id'],
							'label' => 'Hall screen',
						),
					),
					'groups' => array(),
				),
				array(
					'id'     => $second,
					'name'   => 'Library',
					'order'  => 'sequential',
					'music'  => 'sequential',
					'panels' => array(),
					'groups' => array(),
				),
			),
			$data['locations'],
			'Only panels still paired are offered, never an issuer or a revoked panel (#117).'
		);
		self::assertSame( array( 'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'application/pdf' ), $data['types']['screen'] );
		self::assertSame( Media::TYPES['music'], $data['types']['music'] );
		self::assertSame( ContentPage::kinds(), $data['kinds'] );
	}

	/**
	 * The script's tests read the same file (#655), so a kind or a
	 * capability that changes here changes what the script is tested with.
	 */
	public function test_the_kinds_the_script_asks_are_the_fixture_its_tests_read(): void {
		$path    = dirname( __DIR__ ) . '/fixtures/content-kinds.json';
		$fixture = json_decode( (string) file_get_contents( $path ), true );
		self::assertSame( $fixture, ContentPage::kinds(), 'Regenerate tests/fixtures/content-kinds.json from ContentPage::kinds().' );
		self::assertSame( Kinds::names(), array_keys( ContentPage::kinds() ) );
	}

	public function test_each_kind_says_its_list_and_the_shared_fields_it_takes(): void {
		$kinds = ContentPage::kinds();
		self::assertSame( 'music', $kinds[ ContentItems::KIND_MUSIC ]['list'] );
		self::assertSame( 'ticker', $kinds[ ContentItems::KIND_TICKER ]['list'] );
		self::assertSame( 'screen', $kinds[ ContentItems::KIND_IMAGE ]['list'] );
		// A measured file says its own duration; a person sets the rest's.
		self::assertTrue( $kinds[ ContentItems::KIND_VIDEO ]['duration'] );
		self::assertFalse( $kinds[ ContentItems::KIND_VIDEO ]['timed'] );
		self::assertTrue( $kinds[ ContentItems::KIND_IMAGE ]['timed'] );
		self::assertFalse( $kinds[ ContentItems::KIND_TICKER ]['timed'] );
		self::assertTrue( $kinds[ ContentItems::KIND_TICKER ]['latest'] );
		self::assertTrue( $kinds[ ContentItems::KIND_POST ]['latest'] );
		self::assertFalse( $kinds[ ContentItems::KIND_PAGE ]['latest'] );
		self::assertSame( Media::TYPES[ ContentItems::KIND_VIDEO ], $kinds[ ContentItems::KIND_VIDEO ]['types'] );
		self::assertSame( array(), $kinds[ ContentItems::KIND_PAGE ]['types'] );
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
		self::assertSame( 3, substr_count( $html, 'name="post_categories" value="' . $news . '"' ), 'In the new posts item, the new headlines ticker (#476) and an item\'s rules.' );
		self::assertStringContainsString( '<template data-wc-draft-template="ticker">', $html );
		self::assertStringContainsString( 'data-wc-list="ticker"', $html );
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

	public function test_a_ticker_offers_the_kinds_of_the_screen_list_and_its_turns(): void {
		$this->manager();
		Locations::insert( array( 'name' => 'Reception' ) );
		ob_start();
		ContentPage::render();
		$html = (string) ob_get_clean();
		preg_match_all( '/name="ticker_kinds" value="([a-z]+)"/', $html, $found );
		$offered = array_values( array_unique( $found[1] ) );
		self::assertSame( Kinds::underHeadlines(), $offered, 'Only the kinds the registry lets a ticker run under (#675).' );
		self::assertSame( 2 * count( $offered ), count( $found[1] ), 'In the new ticker and in an item\'s rules.' );
		self::assertContains( ContentItems::KIND_POST, $offered, 'Under a post\'s card too (#730).' );
		self::assertNotContains( ContentItems::KIND_TICKER, $offered, 'A ticker is not on the screen.' );
		$titles = Kinds::titles();
		self::assertStringContainsString( 'value="' . ContentItems::KIND_VIDEO . '"> ' . $titles[ ContentItems::KIND_VIDEO ] . '</label>', $html );
		foreach ( array_merge( ContentItems::TICKER_ORDERS, ContentItems::UNDERS ) as $value ) {
			self::assertSame( 2, substr_count( $html, 'value="' . $value . '"' ) - substr_count( $html, 'name="ticker_kinds" value="' . $value . '"' ), $value );
		}
		self::assertSame( 2, substr_count( $html, 'name="ticker_on" required min="' . ContentItems::TICKER_PASSES[0] . '" max="' . ContentItems::TICKER_PASSES[1] . '"' ) );
		self::assertSame( 2, substr_count( $html, '<label class="wc-toggle"><input type="checkbox" name="ticker_cycle"' ), 'Taking turns is a toggle.' );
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

	public function test_a_pdf_has_its_fields_and_a_server_without_a_reader_says_so(): void {
		$this->manager();
		Locations::insert( array( 'name' => 'Reception' ) );
		$render = static function ( bool $ok ): string {
			update_option(
				PdfPages::CHECK_OPTION,
				array(
					'ok' => $ok,
					'at' => time(),
				)
			);
			ob_start();
			ContentPage::render();
			return (string) ob_get_clean();
		};
		$html = $render( true );
		self::assertStringContainsString( 'data-wc-for="pdf" data-wc-pdf', $html );
		self::assertSame( 2, substr_count( $html, 'name="pdf_fit"' ) );
		self::assertStringContainsString( 'data-wc-pages-total', $html );
		self::assertStringNotContainsString( esc_html( PdfPages::unavailable() ), $html );
		self::assertStringContainsString( esc_html( PdfPages::unavailable() ), $render( false ), 'The screen says why a PDF would be refused before one is picked.' );
	}

	public function test_the_agenda_is_offered_only_while_free_form_certificate_answers(): void {
		$this->manager();
		Locations::insert( array( 'name' => 'Reception' ) );
		ob_start();
		ContentPage::render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-wc-draft="agenda"', $html, 'No contract, no Agenda in Add.' );
		self::assertStringNotContainsString( 'name="agenda_schedules"', $html );

		add_filter( 'ffc_audience_api', static fn(): int => 1 );
		add_filter(
			'ffc_audience_catalogue',
			static fn(): array => array(
				'schedules' => array(
					array(
						'id'     => 3,
						'name'   => 'Auditorium & stage',
						'spaces' => array( array( 'id' => 31, 'name' => 'Main hall' ) ),
					),
				),
				'audiences' => array(
					array( 'id' => 7, 'name' => 'Teachers', 'parent_id' => 0 ),
					array( 'id' => 8, 'name' => 'Year 5', 'parent_id' => 7 ),
				),
			)
		);
		ob_start();
		ContentPage::render();
		$html = (string) ob_get_clean();
		remove_all_filters( 'ffc_audience_api' );
		remove_all_filters( 'ffc_audience_catalogue' );

		self::assertStringContainsString( 'data-wc-draft="agenda"', $html );
		self::assertStringContainsString( '<template data-wc-draft-template="agenda">', $html );
		self::assertStringContainsString( 'data-wc-agenda-rules', $html, 'An agenda\'s rules carry its filters.' );
		self::assertSame( 2, substr_count( $html, 'name="agenda_schedules" value="3"' ), 'In the new agenda and an item\'s rules.' );
		self::assertSame( 2, substr_count( $html, 'data-wc-agenda-of="3"><input type="checkbox" name="agenda_spaces" value="31"' ), 'A space follows its calendar.' );
		self::assertStringContainsString( 'Auditorium &amp; stage', $html );
		self::assertSame( 2, substr_count( $html, 'class="wc-content-depth-1"><input type="checkbox" name="agenda_audiences" value="8"' ), 'An audience sits under its parent.' );
		self::assertSame( 4, substr_count( $html, 'name="agenda_show"' ) );
		self::assertStringContainsString( 'max="' . ContentItems::AGENDA_DAYS_MAX . '"', $html );
		self::assertStringContainsString( 'max="' . ContentItems::AGENDA_COUNT_MAX . '"', $html );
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

}
