<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\PanelSettings;
use WaitCast\Devices\DevicePage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Board;
use WaitCast\Panel\Config;
use WaitCast\Panel\Layouts;
use WaitCast\Panel\Themes;
use WaitCast\Plugin;
use WaitCast\Tests\Support\AssetQueues;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a panel's look can be made of without touching the plugin (#777):
 * a theme of tokens, a layout's own stylesheet and a layout's own partials.
 *
 * @covers \WaitCast\Panel\Themes
 * @covers \WaitCast\Panel\Layouts
 * @covers \WaitCast\Panel\Config
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Admin\PanelSettings
 * @covers \WaitCast\Devices\DevicePage
 */
final class PanelThemesTest extends WP_UnitTestCase {

	private string $dir = '';

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset( false );
	}

	public function tear_down(): void {
		remove_all_filters( 'waitcast_panel_themes' );
		remove_all_filters( 'waitcast_panel_layouts' );
		if ( '' !== $this->dir ) {
			foreach ( array( 'partials/call.php', 'partials/text.php', 'tall.php' ) as $file ) {
				if ( file_exists( $this->dir . '/' . $file ) ) {
					unlink( $this->dir . '/' . $file );
				}
			}
			foreach ( array( '/partials', '' ) as $sub ) {
				if ( is_dir( $this->dir . $sub ) ) {
					rmdir( $this->dir . $sub );
				}
			}
		}
		parent::tear_down();
	}

	/**
	 * A theme of a test's own, added through the filter.
	 *
	 * @param array<string, mixed> $tokens The tokens it declares.
	 */
	private function addTheme( array $tokens ): void {
		add_filter(
			'waitcast_panel_themes',
			static function ( array $themes ) use ( $tokens ): array {
				$themes['calm'] = array(
					'label'  => 'Calm',
					'tokens' => $tokens,
				);
				return $themes;
			}
		);
	}

	/**
	 * A layout `tall` in a directory of its own, with its own call and text
	 * partials, and the stylesheet given.
	 *
	 * @param string $style The stylesheet's address, empty for none.
	 */
	private function addLayout( string $style = '' ): void {
		$this->dir = get_temp_dir() . 'waitcast-layout-' . wp_generate_password( 8, false );
		mkdir( $this->dir . '/partials', 0777, true );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixtures in the temp directory.
		file_put_contents( $this->dir . '/tall.php', '<div class="tall"><?php require WaitCast\Panel\Layouts::partial( \'call\', __DIR__ ); require WaitCast\Panel\Layouts::partial( \'next\', __DIR__ ); ?></div>' );
		file_put_contents( $this->dir . '/partials/call.php', '<div class="tall-call" data-waitcast-panel="call">{{ticket}}</div>' );
		file_put_contents( $this->dir . '/partials/text.php', '<aside class="tall-text"><h2 data-wc-text="title"></h2></aside>' );
		// phpcs:enable
		$entry = array(
			'file'    => $this->dir . '/tall.php',
			'style'   => $style,
			'version' => '1.2',
		);
		add_filter(
			'waitcast_panel_layouts',
			static function ( array $layouts ) use ( $entry ): array {
				$layouts['tall'] = $entry;
				return $layouts;
			}
		);
	}

	/**
	 * A paired panel's id.
	 */
	private function panel(): int {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	public function test_the_built_in_theme_declares_nothing_and_stays_first(): void {
		self::assertSame( array( Themes::DEFAULT ), Themes::ids() );
		self::assertSame( array(), Themes::tokens( Themes::DEFAULT ) );
		self::assertSame( array(), Themes::tokens( 'no-such-theme' ) );

		add_filter(
			'waitcast_panel_themes',
			static function ( array $themes ): array {
				$themes['calm'] = array( 'tokens' => array() );
				unset( $themes[ Themes::DEFAULT ] );
				return $themes;
			}
		);
		self::assertSame( array( Themes::DEFAULT, 'calm' ), Themes::ids(), 'Every panel\'s fallback stays, first.' );
		self::assertSame( 'Theme "calm"', Themes::all()['calm']['label'], 'A theme without a label is named by its id.' );

		add_filter( 'waitcast_panel_themes', '__return_null', 20 );
		self::assertSame( array( Themes::DEFAULT ), Themes::ids() );
	}

	public function test_a_theme_keeps_only_the_tokens_it_may_set(): void {
		$this->addTheme(
			array(
				'--wc-p-radius'    => '1.5vmin',
				'--wc-p-gap'       => 4,
				'--wc-p-font'      => '"Atkinson Hyperlegible", sans-serif',
				'--wc-p-accent'    => '#f00',
				'--wc-p-bg'        => '#000',
				'--wc-p-hold'      => '1s',
				'--other'          => '1px',
				'color'            => 'red',
				'--wc-p-image'     => 'url(https://example.test/x.png)',
				'--wc-p-escape'    => 'red; } body { display: none',
				'--wc-p-tag'       => '</style><script>',
				'--wc-p-empty'     => '  ',
				'--wc-p-array'     => array( 'x' ),
				'--wc-p-long'      => str_repeat( 'a', 201 ),
				'--wc-p-backslash' => '\\61',
			)
		);
		add_filter(
			'waitcast_panel_themes',
			static function ( array $themes ): array {
				$themes['Bad Id']  = array( 'tokens' => array() );
				$themes['no-list'] = 'calm';
				return $themes;
			},
			20
		);

		self::assertSame( array( Themes::DEFAULT, 'calm' ), Themes::ids() );
		self::assertSame(
			array(
				'--wc-p-radius' => '1.5vmin',
				'--wc-p-gap'    => '4',
				'--wc-p-font'   => '"Atkinson Hyperlegible", sans-serif',
			),
			Themes::tokens( 'calm' ),
			'The panel\'s own colours, what the script sets, other names and unsafe values are dropped.'
		);
	}

	public function test_a_panel_takes_a_registered_theme_and_falls_back_when_it_leaves(): void {
		$panel = $this->panel();
		self::assertSame( Themes::DEFAULT, Config::of( (array) Devices::find( $panel ) )['theme'] );

		$refused = Config::save( $panel, array( 'theme' => 'calm' ) );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_invalid_setting', $refused->get_error_code() );

		$this->addTheme( array( '--wc-p-radius' => '2vmin' ) );
		self::assertIsArray( Config::save( $panel, array( 'theme' => 'calm' ) ) );
		$device = (array) Devices::find( $panel );
		self::assertSame( 'calm', Config::of( $device )['theme'] );

		$board = Board::view( $device, (string) wp_date( 'Y-m-d' ) );
		self::assertSame( 'calm', $board['config']['theme'] );
		self::assertEquals( (object) array( '--wc-p-radius' => '2vmin' ), $board['config']['theme_tokens'] );
		self::assertSame( '{"--wc-p-radius":"2vmin"}', wp_json_encode( $board['config']['theme_tokens'] ) );

		// The theme's plugin goes away: the panel falls back, never breaks.
		remove_all_filters( 'waitcast_panel_themes' );
		self::assertSame( Themes::DEFAULT, Config::of( $device )['theme'] );
		self::assertSame( '{}', wp_json_encode( Board::view( $device, (string) wp_date( 'Y-m-d' ) )['config']['theme_tokens'] ), 'No tokens encode as an object, never a list.' );
	}

	public function test_the_form_offers_the_themes_and_posts_the_one_picked(): void {
		$this->addTheme( array() );
		self::assertSame(
			array(
				Themes::DEFAULT => 'Standard',
				'calm'          => 'Calm',
			),
			PanelSettings::themes()
		);
		self::assertSame( 'calm', PanelSettings::input( array( 'theme' => 'calm' ) )['theme'] );
		self::assertArrayNotHasKey( 'theme', PanelSettings::input( array() ), 'A form from before the themes leaves the panel\'s own.' );

		$panel = $this->panel();
		$old   = array(
			'waitcast_action' => 'save_panel',
			'device'          => (string) $panel,
			'theme'           => 'calm',
		);
		self::assertSame( 'calm', PanelSettings::values( (array) Devices::find( $panel ), $old )['theme'], 'A refused form shows what it posted.' );
		self::assertSame( Themes::DEFAULT, PanelSettings::values( (array) Devices::find( $panel ), array() )['theme'] );
	}

	public function test_a_layout_s_own_stylesheet_loads_after_the_panel_s(): void {
		$this->addLayout( 'https://example.test/tall.css' );
		add_filter(
			'waitcast_panel_layouts',
			static function ( array $layouts ): array {
				$layouts['b'] = array(
					'file'  => $layouts['b'],
					'style' => 'javascript:alert(1)',
				);
				return $layouts;
			},
			20
		);

		self::assertSame(
			array(
				'tall' => array(
					'url'     => 'https://example.test/tall.css',
					'version' => '1.2',
				),
			),
			Layouts::styles(),
			'A stylesheet that is not an http(s) address is dropped, its layout kept.'
		);
		self::assertContains( 'b', Layouts::ids() );
		self::assertSame( Plugin::dir() . 'templates/panel/b.php', Layouts::all()['b'] );

		$html = DevicePage::document();
		$at   = strpos( $html, 'https://example.test/tall.css?ver=1.2' );
		self::assertNotFalse( $at );
		self::assertLessThan( $at, (int) strpos( $html, 'assets/css/panel' ) );
		self::assertSame( array( 'waitcast-panel' ), wp_styles()->registered[ Layouts::STYLE_PREFIX . 'tall' ]->deps );
		self::assertArrayNotHasKey( Layouts::STYLE_PREFIX . 'b', wp_styles()->registered );
	}

	public function test_a_layout_draws_its_own_partials_before_the_built_in_ones(): void {
		$this->addLayout();
		$builtin = Plugin::dir() . 'templates/panel/partials/';

		self::assertSame( $this->dir . '/partials/call.php', Layouts::partial( 'call', $this->dir ) );
		self::assertSame( $builtin . 'next.php', Layouts::partial( 'next', $this->dir ) );
		self::assertSame( $builtin . 'call.php', Layouts::partial( 'call', Plugin::dir() . 'templates/panel' ) );
		self::assertSame( $builtin . '../x.php', Layouts::partial( '../x', $this->dir ), 'A name that is not a partial\'s is never looked for beside the layout.' );

		$html = Layouts::templates();
		self::assertSame( 1, preg_match( '#<template data-waitcast-layout="tall">(.*?)</template>#s', $html, $tall ) );
		self::assertStringContainsString( '<div class="tall-call" data-waitcast-panel="call">', $tall[1] );
		self::assertStringContainsString( 'data-waitcast-panel="next"', $tall[1], 'A partial the layout does not bring is the built-in one.' );
		self::assertSame( 1, preg_match( '#<template data-waitcast-layout="a">(.*?)</template>#s', $html, $a ) );
		self::assertStringNotContainsString( 'tall-call', $a[1] );

		// The cards: the built-in one for every layout, the layout's own beside it.
		self::assertSame( 1, substr_count( $html, '<template data-waitcast-text>' ) );
		self::assertStringContainsString( '<template data-waitcast-text data-waitcast-for="tall"><aside class="tall-text">', $html );
		self::assertStringNotContainsString( 'data-waitcast-post data-waitcast-for', $html, 'A card the layout does not bring is not repeated.' );
	}
}
