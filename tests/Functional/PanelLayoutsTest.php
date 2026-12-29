<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Streams;
use WaitCast\Devices\DevicePage;
use WaitCast\Icons;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Config;
use WaitCast\Panel\Layouts;
use WaitCast\Plugin;
use WaitCast\Admin\SettingsPage;
use WaitCast\Settings;
use WP_Error;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The panel's layouts: the built-in templates, the filter that adds more,
 * the configuration that accepts them and the device page that prints them.
 *
 * @covers \WaitCast\Panel\Layouts
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Devices\DevicePage
 */
final class PanelLayoutsTest extends WP_UnitTestCase {

	private string $extra = '';

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset( false );
	}

	public function tear_down(): void {
		remove_all_filters( 'waitcast_panel_layouts' );
		remove_theme_mod( 'custom_logo' );
		delete_option( 'site_icon' );
		if ( '' !== $this->extra && file_exists( $this->extra ) ) {
			unlink( $this->extra );
		}
		parent::tear_down();
	}

	/**
	 * A layout file of a test's own, added through the filter.
	 *
	 * @param string $id The id it is added under.
	 */
	private function addLayout( string $id ): void {
		$this->extra = (string) wp_tempnam( 'waitcast-layout' );
		file_put_contents( $this->extra, '<div class="my-layout" data-waitcast-panel="call">{{ticket}}</div>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test fixture in the temp directory.
		$file = $this->extra;
		add_filter(
			'waitcast_panel_layouts',
			static function ( array $layouts ) use ( $id, $file ): array {
				$layouts[ $id ] = $file;
				return $layouts;
			}
		);
	}

	public function test_the_built_in_layouts_are_files_of_the_plugin(): void {
		$all = Layouts::all();
		self::assertSame( Config::BUILTIN_LAYOUTS, array_keys( $all ) );
		foreach ( $all as $id => $file ) {
			self::assertSame( Plugin::dir() . 'templates/panel/' . $id . '.php', $file );
		}
	}

	public function test_each_queue_layout_places_every_region_and_token(): void {
		$html = Layouts::templates();
		self::assertSame( 4, substr_count( $html, '<template data-waitcast-layout=' ) );
		foreach ( array( 'a', 'b', 'c' ) as $id ) {
			self::assertSame( 1, preg_match( '#<template data-waitcast-layout="' . $id . '">(.*?)</template>#s', $html, $match ), $id );
			foreach ( array( 'call', 'previous', 'next', 'more', 'content', 'logo', 'clock', 'playlist', 'offline' ) as $region ) {
				self::assertStringContainsString( 'data-waitcast-panel="' . $region . '"', $match[1], $id . ' ' . $region );
			}
			foreach ( array( '{{ticket}}', '{{counter}}', '{{service}}', '{{name}}', '{{queued_one}}', '{{queued_many}}', '{{location}}', 'data-waitcast-item', 'data-waitcast-list' ) as $token ) {
				self::assertStringContainsString( $token, $match[1], $id . ' ' . $token );
			}
			foreach ( array( Icons::svg( 'music' ), 'data-waitcast-track="lead"', 'data-waitcast-track="name"' ) as $part ) {
				self::assertStringContainsString( $part, $match[1], $id . ': the playlist carries its note, lead and name slot (#133)' );
			}
		}
		self::assertSame( 1, preg_match( '#<template data-waitcast-layout="d">(.*?)</template>#s', $html, $content ) );
		self::assertStringNotContainsString( 'data-waitcast-panel="call"', $content[1], 'Content only carries no tickets.' );
		self::assertStringContainsString( 'data-waitcast-panel="content"', $content[1] );
	}

	public function test_a_filtered_layout_joins_and_a_bad_one_is_dropped(): void {
		$this->addLayout( 'my-layout' );
		add_filter(
			'waitcast_panel_layouts',
			static function ( array $layouts ): array {
				$layouts['Bad Id']   = __FILE__;
				$layouts['missing']  = '/no/such/file.php';
				$layouts['not-file'] = array( 'x' );
				unset( $layouts['d'] );
				return $layouts;
			},
			20
		);

		$ids = Layouts::ids();
		self::assertContains( 'my-layout', $ids );
		self::assertNotContains( 'Bad Id', $ids );
		self::assertNotContains( 'missing', $ids );
		self::assertNotContains( 'not-file', $ids );
		self::assertContains( 'd', $ids, 'The content-only layout is every panel\'s fallback.' );
		self::assertStringContainsString( '<template data-waitcast-layout="my-layout"><div class="my-layout"', Layouts::templates() );
	}

	public function test_a_filter_that_returns_nothing_keeps_the_fallback(): void {
		add_filter( 'waitcast_panel_layouts', '__return_null' );
		self::assertSame( array( 'd' ), Layouts::ids() );
	}

	public function test_the_configuration_takes_any_registered_layout(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$panel = (int) $claim['device']['id'];

		$refused = Config::save( $panel, array( 'layout' => 'my-layout' ) );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_invalid_setting', $refused->get_error_code() );

		$this->addLayout( 'my-layout' );
		$saved = Config::save( $panel, array( 'layout' => 'my-layout' ) );
		self::assertIsArray( $saved );
		self::assertSame( 'my-layout', Config::of( (array) Devices::find( $panel ) )['layout'] );

		// The layout's plugin goes away: the panel falls back, never breaks.
		remove_all_filters( 'waitcast_panel_layouts' );
		self::assertSame( 'a', Config::of( (array) Devices::find( $panel ) )['layout'] );
	}

	public function test_a_countdown_has_its_part_with_every_unit_named(): void {
		self::assertSame( 1, preg_match( '#<template data-waitcast-countdown>(.*?)</template>#s', Layouts::templates(), $part ) );
		foreach ( array( 'title', 'parts', 'text' ) as $region ) {
			self::assertStringContainsString( 'data-wc-countdown="' . $region . '"', $part[1], $region );
		}
		foreach ( array( 'day', 'days', 'hour', 'hours', 'minute', 'minutes', 'second', 'seconds' ) as $unit ) {
			self::assertSame( 1, preg_match( '/data-unit-' . $unit . '="[^"]+"/', $part[1] ), $unit );
		}
	}

	public function test_a_text_has_its_part_with_a_title_and_a_hidden_text(): void {
		self::assertSame( 1, preg_match( '#<template data-waitcast-text>(.*?)</template>#s', Layouts::templates(), $part ) );
		self::assertStringContainsString( 'data-wc-text="title"', $part[1] );
		self::assertSame( 1, preg_match( '/<p[^>]*data-wc-text="text"[^>]*hidden/', $part[1] ), 'The text waits hidden until the item has one.' );
	}

	public function test_an_agenda_has_its_part_with_a_title_a_subtitle_a_body_and_the_now_badge(): void {
		self::assertSame( 1, preg_match( '#<template data-waitcast-agenda>(.*?)</template>#s', Layouts::templates(), $part ) );
		foreach ( array( 'data-wc-agenda="title"', 'data-wc-agenda="subtitle"', 'data-wc-agenda="body"', 'data-wc-agenda-now="Now"' ) as $needle ) {
			self::assertStringContainsString( $needle, $part[1] );
		}
	}

	public function test_every_layout_carries_a_hidden_headlines_ticker_on_its_stage(): void {
		$html = Layouts::templates();
		foreach ( array( 'a', 'b', 'c', 'd' ) as $layout ) {
			self::assertSame( 1, preg_match( '#<template data-waitcast-layout="' . $layout . '">(.*?)</template>#s', $html, $part ), $layout );
			self::assertSame( 1, preg_match( '#<div class="wc-panel-stage">.*<div[^>]*data-waitcast-ticker[^>]*hidden.*data-waitcast-ticker-track#s', $part[1] ), 'The strip waits hidden on the stage of ' . $layout );
		}
	}

	public function test_the_device_page_carries_the_panel_app(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'blogname', 'Escola Municipal' );
		$html = DevicePage::document();

		self::assertStringContainsString( 'data-wc-panel="root"', $html );
		self::assertStringContainsString( '<template data-waitcast-layout="a">', $html );
		self::assertStringContainsString( Plugin::url() . 'assets/js/panel', $html );
		self::assertStringContainsString( Plugin::url() . 'assets/css/panel', $html );
		self::assertLessThan( strpos( $html, 'assets/js/panel' ), strpos( $html, 'assets/js/device' ), 'The panel loads after the device script it uses.' );

		$data = (string) wp_scripts()->get_data( 'waitcast-panel', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastPanel = (\{.*\});/s', $data, $json ) );
		$config = json_decode( $json[1], true );
		self::assertSame( 'America/Sao_Paulo', $config['timezone'] );
		self::assertSame( 'en-US', $config['locale'] );
		self::assertSame( '', $config['logo'] );
		self::assertSame( 'Escola Municipal', $config['site'] );
		self::assertSame( array( '0.7', '0.45' ), array( $config['volume'], $config['stream'] ), 'The content\'s and the streams\' volumes, 0–1, as text: wp_localize_script() sends every value so (#283, #1015).' );
		self::assertSame( '', $config['loading'], 'Without a logo the loading screen shows WaitCast\'s mark.' );
		self::assertSame( Plugin::url() . 'libs/js/hls-light-' . Streams::HLS_VERSION . '.min.js', $config['hls'], 'A panel loads hls.js from this site (#652).' );
		self::assertFileExists( dirname( __DIR__, 2 ) . '/libs/js/hls-light-' . Streams::HLS_VERSION . '.min.js' );
		self::assertSame( array( 'waitcast-device', 'waitcast-panel-plays', \WaitCast\Panel\Signal::SCRIPT, \WaitCast\Color::SCRIPT, \WaitCast\Fit::SCRIPT ), wp_scripts()->registered['waitcast-panel']->deps );

		// The loading screen (#307): hidden in the markup, with its words and WaitCast's mark.
		self::assertStringContainsString( 'data-wc-panel="loading"', $html );
		self::assertStringContainsString( 'data-wc-loading-text="Loading"', $html );
		self::assertStringContainsString( 'data-wc-connecting-text="Connecting"', $html );
		self::assertMatchesRegularExpression( '/data-wc-loading="mark"><svg/', $html );
	}

	public function test_the_loading_screen_shows_the_logo_only_when_asked_and_there_is_one(): void {
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$loading = static function (): bool {
			$GLOBALS['wp_scripts'] = null;
			DevicePage::document();
			preg_match( '/var waitcastPanel = (\{.*\});/s', (string) wp_scripts()->get_data( 'waitcast-panel', 'data' ), $json );
			// wp_localize_script() hands a scalar over as a string: '1' or ''.
			return '' !== json_decode( $json[1], true )['loading'];
		};

		Settings::update( array( 'loading_logo' => true ) );
		self::assertFalse( $loading(), 'Asked, but no logo to show.' );
		Settings::update( array( 'logo' => $image, 'logo_source' => Settings::LOGO_CUSTOM ) );
		self::assertTrue( $loading() );
		Settings::update( array( 'loading_logo' => false ) );
		self::assertFalse( $loading() );

		self::assertTrue( Settings::sanitize( array( 'loading_logo' => '1' ) )['loading_logo'] );
		self::assertFalse( Settings::sanitize( array( 'loading_logo' => '0' ) )['loading_logo'], 'The hidden 0 before the box unticks it.' );
		Settings::update( array( 'loading_logo' => true ) );
		self::assertTrue( SettingsPage::sanitize( array( 'dark_mode' => 'on' ) )['loading_logo'], 'A form without the field keeps it.' );
	}

	public function test_the_logo_is_the_custom_logo_then_the_site_icon(): void {
		self::assertSame( '', DevicePage::logo() );

		$icon = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_option( 'site_icon', $icon );
		self::assertSame( get_site_icon_url( 256 ), DevicePage::logo() );
		self::assertNotSame( '', DevicePage::logo() );

		$logo = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		set_theme_mod( 'custom_logo', $logo );
		self::assertSame( wp_get_attachment_image_url( $logo, 'medium' ), DevicePage::logo() );
	}

	public function test_the_logo_chosen_in_waitcast_comes_before_the_site_s_own(): void {
		$site = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		set_theme_mod( 'custom_logo', $site );
		$chosen = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		Settings::update( array( 'logo' => $chosen ) );
		self::assertSame( wp_get_attachment_image_url( $site, 'medium' ), DevicePage::logo(), 'A custom image waits for the custom source.' );
		Settings::update( array( 'logo_source' => Settings::LOGO_CUSTOM ) );
		self::assertSame( $chosen, Settings::logo() );
		self::assertSame( wp_get_attachment_image_url( $chosen, 'medium' ), DevicePage::logo() );
		self::assertSame( wp_get_attachment_image_url( $site, 'medium' ), DevicePage::siteLogo(), 'The site\'s own logo stays what it was.' );

		wp_delete_attachment( $chosen, true );
		self::assertSame( wp_get_attachment_image_url( $site, 'medium' ), DevicePage::logo(), 'A deleted logo falls back to the site\'s.' );
	}
}
