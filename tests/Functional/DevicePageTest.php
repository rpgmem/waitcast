<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DevicePage;
use WaitCast\Devices\Pairing;
use WaitCast\Icons;
use WaitCast\Plugin;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The device page: its address, its document and what it hands the script.
 *
 * @covers \WaitCast\Devices\DevicePage
 * @covers \WaitCast\Icons
 * @covers \WaitCast\Plugin
 */
final class DevicePageTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		// Fresh queues: a printed handle is marked done, and would not print again.
		AssetQueues::reset( false );
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_device' );
		remove_all_filters( 'site_pwa_device_api' );
		parent::tear_down();
	}

	public function test_the_address_reaches_the_page_and_nothing_else(): void {
		delete_option( DevicePage::REWRITE_OPTION );
		DevicePage::rules();
		self::assertSame( DevicePage::REWRITE_REVISION, (int) get_option( DevicePage::REWRITE_OPTION ), 'The rules were flushed once for this revision.' );
		self::assertSame( home_url( '/waitcast/device/' ), DevicePage::url() );

		$this->go_to( DevicePage::url() );
		self::assertTrue( DevicePage::requested() );
		$this->go_to( home_url( '/waitcast/device/?code=ABCDEFGH' ) );
		self::assertTrue( DevicePage::requested(), 'The pairing code rides on the same address.' );
		$this->go_to( home_url( '/waitcast/devices/' ) );
		self::assertFalse( DevicePage::requested() );
		$this->go_to( home_url( '/' ) );
		self::assertFalse( DevicePage::requested() );
	}

	public function test_the_manifest_has_an_address_of_its_own_under_the_page(): void {
		delete_option( DevicePage::REWRITE_OPTION );
		DevicePage::rules();
		self::assertSame( home_url( '/waitcast/device/manifest.webmanifest' ), DevicePage::manifestUrl() );

		$this->go_to( DevicePage::manifestUrl() );
		self::assertTrue( DevicePage::manifestRequested() );
		self::assertFalse( DevicePage::requested(), 'The manifest is not the page.' );
		$this->go_to( DevicePage::url() );
		self::assertFalse( DevicePage::manifestRequested() );
		$this->go_to( home_url( '/waitcast/device/other.webmanifest' ) );
		self::assertFalse( DevicePage::manifestRequested() );
		self::assertFalse( DevicePage::requested() );
	}

	public function test_the_manifest_makes_the_page_an_app_scoped_to_itself(): void {
		$manifest = DevicePage::manifest();

		self::assertSame( DevicePage::url(), $manifest['start_url'] );
		self::assertSame( DevicePage::url(), $manifest['scope'], 'Installing the device app covers this page and nothing else of the site (#279).' );
		self::assertSame( DevicePage::url(), $manifest['id'] );
		self::assertSame( 'fullscreen', $manifest['display'] );
		self::assertSame( DevicePage::APP_COLOR, $manifest['background_color'] );

		$sizes = array();
		foreach ( $manifest['icons'] as $icon ) {
			$sizes[] = $icon['sizes'];
			$file    = Plugin::dir() . substr( $icon['src'], strlen( Plugin::url() ) );
			self::assertFileExists( $file, $icon['src'] );
			if ( 'any' !== $icon['sizes'] ) {
				$info = getimagesize( $file );
				self::assertIsArray( $info );
				self::assertSame( $icon['sizes'], $info[0] . 'x' . $info[1], 'Chrome picks an icon by its declared size.' );
			}
		}
		self::assertSame( array( '192x192', '512x512', 'any' ), $sizes, 'Chrome installs an app that declares a 192 and a 512 icon.' );
	}

	public function test_the_page_links_the_manifest_and_the_site_does_not(): void {
		$html = DevicePage::document();
		self::assertStringContainsString( '<link rel="manifest" href="' . esc_url( DevicePage::manifestUrl() ) . '">', $html );

		ob_start();
		do_action( 'wp_head' );
		self::assertStringNotContainsString( DevicePage::MANIFEST_FILE, (string) ob_get_clean(), 'Only the device page links the device app.' );
	}

	public function test_render_does_nothing_on_any_other_request(): void {
		$this->go_to( home_url( '/' ) );
		ob_start();
		DevicePage::render();
		self::assertSame( '', ob_get_clean() );
	}

	public function test_the_rules_are_flushed_only_when_the_revision_moves(): void {
		update_option( DevicePage::REWRITE_OPTION, DevicePage::REWRITE_REVISION );
		$flushed = 0;
		$count   = static function () use ( &$flushed ): void {
			++$flushed;
		};
		add_action( 'generate_rewrite_rules', $count );
		DevicePage::rules();
		self::assertSame( 0, $flushed );
		update_option( DevicePage::REWRITE_OPTION, DevicePage::REWRITE_REVISION - 1 );
		DevicePage::rules();
		self::assertSame( 1, $flushed );
		remove_action( 'generate_rewrite_rules', $count );
	}

	public function test_the_document_prints_its_own_assets(): void {
		$html = DevicePage::document();

		self::assertStringStartsWith( '<!doctype html>', $html );
		foreach ( array( 'boot', 'pair', 'pair-form', 'code', 'error', 'keys', 'app', 'label', 'kind' ) as $part ) {
			self::assertStringContainsString( 'data-wc-part="' . $part . '"', $html, $part );
		}
		self::assertStringContainsString( 'inputmode="none"', $html, 'The device\'s own keyboard stays closed.' );
		self::assertStringContainsString( Plugin::url() . 'assets/css/device', $html );
		self::assertStringContainsString( Plugin::url() . 'assets/js/device', $html );
		self::assertStringContainsString( 'waitcastDevice', $html );
		self::assertStringContainsString( '<svg class="waitcast-icon', $html );
	}

	public function test_the_document_carries_the_issuer_app(): void {
		$html = DevicePage::document();

		foreach ( array( 'type', 'schedule', 'booking', 'service', 'name', 'issued', 'closed', 'calendar', 'day', 'slot', 'email', 'document', 'consent', 'receipt' ) as $screen ) {
			self::assertStringContainsString( 'data-wc-screen="' . $screen . '"', $html, $screen );
		}
		foreach ( array( 'root', 'services', 'service-template', 'name-form', 'name', 'name-keys', 'issue', 'code', 'logo', 'closed-text', 'schedule-card', 'schedule-both', 'schedule-qr', 'schedule-book', 'booking-start', 'booking-form', 'booking-code', 'camera', 'booking-error', 'flow-error', 'book-start', 'email-keys', 'document', 'consent', 'book', 'receipt-code' ) as $part ) {
			self::assertStringContainsString( 'data-wc-issuer="' . $part . '"', $html, $part );
		}
		self::assertSame( 4, substr_count( $html, 'inputmode="none"' ), 'Neither the pairing code, the name, a booking\'s code nor the e-mail opens the device\'s keyboard.' );
		self::assertStringNotContainsString( '<input id="wc-issuer-document"', $html, 'The CPF or RF is drawn as dots, never held in a field.' );
		self::assertStringContainsString( Plugin::url() . 'assets/js/issuer', $html );
		self::assertStringContainsString( Plugin::url() . 'assets/css/issuer', $html );
		self::assertLessThan( strpos( $html, 'assets/js/issuer' ), strpos( $html, 'assets/js/device' ), 'The issuer loads after the device script it uses.' );
	}

	public function test_the_issuer_receives_its_words_and_the_site_clock(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		DevicePage::document();
		$data = (string) wp_scripts()->get_data( 'waitcast-issuer', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastIssuer = (\{.*\});/s', $data, $json ) );
		$config = json_decode( $json[1], true );
		self::assertSame( 'America/Sao_Paulo', $config['timezone'] );
		self::assertSame( 'en-US', $config['locale'] );
		self::assertSame( '', $config['logo'], 'No custom logo and no site icon.' );
		self::assertSame( get_bloginfo( 'name' ), $config['site'] );
		self::assertSame( 'Step %1$d of %2$d', $config['strings']['step'] );
		foreach ( array( 'general', 'priority', 'noWait', 'waitAbout', 'aheadNone', 'aheadOne', 'aheadMany', 'estimate', 'closedAt', 'closedUnknown', 'noLocation', 'noServices', 'nameShort', 'issuing', 'rate', 'failed', 'returning' ) as $key ) {
			self::assertNotSame( '', $config['strings'][ $key ] ?? '', $key );
		}
		self::assertSame( array( 'waitcast-device', 'waitcast-qr', 'waitcast-issuer-printer', \WaitCast\Panel\Signal::SCRIPT, \WaitCast\Format::SCRIPT, \WaitCast\Color::SCRIPT, \WaitCast\Document::SCRIPT ), wp_scripts()->registered['waitcast-issuer']->deps, 'The printer panel loads first, so it hears the first state.' );
	}

	public function test_the_printer_panel_receives_its_words_the_site_clock_and_its_paper(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		DevicePage::document();
		$data = (string) wp_scripts()->get_data( 'waitcast-issuer-printer', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastPrinter = (\{.*\});/s', $data, $json ) );
		$config = json_decode( $json[1], true );
		self::assertSame( 'America/Sao_Paulo', $config['timezone'] );
		self::assertSame( 'en-US', $config['locale'] );
		// Exactly the words the script reads, no more and no fewer.
		preg_match_all( '/\\bstrings\\.([a-zA-Z]+)/', (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/issuer-printer.js' ), $read );
		$keys = array_keys( $config['strings'] );
		sort( $keys );
		$wanted = array_values( array_unique( $read[1] ) );
		sort( $wanted );
		self::assertCount( 30, $wanted, 'The scan reads the script.' );
		self::assertSame( $wanted, $keys );
		self::assertNotContains( '', $config['strings'] );
		self::assertSame( \WaitCast\Issuer\PrinterProfiles::ids(), array_keys( $config['strings']['tablesBrands'] ), 'the table test names every brand' );
		self::assertSame( 'Elgin', $config['strings']['tablesBrands']['elgin'] );
		self::assertSame( array( 'waitcast-device', 'waitcast-escpos', 'waitcast-printer-link', \WaitCast\Format::SCRIPT ), wp_scripts()->registered['waitcast-issuer-printer']->deps );
		self::assertSame( array( \WaitCast\Follow\Qr::ENCODER, \WaitCast\Format::SCRIPT ), wp_scripts()->registered['waitcast-escpos']->deps, 'The paper fills its words through WaitCast.format() (#689).' );
	}

	public function test_the_script_receives_the_routes_and_the_code_alphabet(): void {
		DevicePage::document();
		$data = (string) wp_scripts()->get_data( 'waitcast-device', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastDevice = (\{.*\});/s', $data, $json ) );
		$config = json_decode( $json[1], true );
		self::assertSame( rest_url( 'waitcast/v1/' ), $config['rest'] );
		self::assertSame( Pairing::ALPHABET, $config['alphabet'] );
		self::assertSame( Pairing::CODE_LENGTH, (int) $config['length'], 'wp_localize_script() hands numbers over as strings.' );
		self::assertSame( Plugin::VERSION, $config['version'] );
		self::assertSame( DevicePage::revision(), $config['revision'] );
		self::assertSame( array( 'pairing', 'failed', 'short', 'unpaired', 'issuer', 'panel' ), array_keys( $config['strings'] ) );
	}

	public function test_site_pwa_is_asked_only_when_it_speaks_the_contract(): void {
		$asked = 0;
		add_action(
			'site_pwa_device',
			static function () use ( &$asked ): void {
				++$asked;
			}
		);
		DevicePage::document();
		self::assertSame( 0, $asked, 'Without Site PWA the page asks nothing.' );

		add_filter( 'site_pwa_device_api', static fn(): int => 1 );
		self::assertTrue( DevicePage::sitePwa() );
		DevicePage::document();
		self::assertSame( 1, $asked );
	}

	public function test_the_revision_follows_the_script_and_the_lent_library(): void {
		$own = Plugin::assetVersion( 'js/device.js' );
		self::assertSame( $own, DevicePage::revision(), 'Without Site PWA the revision is the device script alone.' );

		if ( ! defined( 'SITE_PWA_VERSION' ) ) {
			// Only DevicePage::revision() reads it, and only while the filter below holds.
			define( 'SITE_PWA_VERSION', '9.9.9' );
		}
		self::assertSame( $own, DevicePage::revision(), 'A Site PWA that does not lend the library leaves it out.' );

		add_filter( 'site_pwa_device_api', static fn(): int => 1 );
		self::assertSame( $own . '+' . SITE_PWA_VERSION, DevicePage::revision() );
	}

	public function test_assets_are_the_minified_build_with_the_file_time(): void {
		self::assertSame( Plugin::url() . 'assets/js/device.min.js', Plugin::asset( 'js/device.js' ) );
		self::assertSame( Plugin::url() . 'assets/css/device.min.css', Plugin::asset( 'css/device.css' ) );
		self::assertSame( Plugin::VERSION . '.' . filemtime( Plugin::dir() . 'assets/js/device.min.js' ), Plugin::assetVersion( 'js/device.js' ) );
		self::assertSame( Plugin::VERSION, Plugin::assetVersion( 'js/missing.js' ) );
	}

	public function test_icons_come_from_the_registry_only(): void {
		self::assertTrue( Icons::has( 'priority' ) );
		self::assertSame( '', Icons::svg( 'not-an-icon' ) );
		$svg = Icons::svg( 'backspace', 'big "x"' );
		self::assertStringStartsWith( '<svg class="waitcast-icon big &quot;x&quot;"', $svg );
		self::assertStringContainsString( 'aria-hidden="true"', $svg );
		self::assertStringContainsString( Icons::PATHS['backspace'], $svg );
	}
}
