<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DevicePage;
use WaitCast\Follow\Qr;
use WaitCast\Panel\Voice;
use WaitCast\Plugin;
use WaitCast\Settings;
use WP_UnitTestCase;
use WaitCast\Tests\Support\AssetQueues;

/**
 * The panel's voice (#30): the phrases and the chime the script is given,
 * their filters, and the device page that loads it with the sound button.
 *
 * @covers \WaitCast\Panel\Voice
 * @covers \WaitCast\Devices\DevicePage
 */
final class PanelVoiceTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset( false );
	}

	public function tear_down(): void {
		remove_all_filters( 'waitcast_call_phrases' );
		remove_all_filters( 'waitcast_panel_chime' );
		delete_option( Settings::OPTION );
		parent::tear_down();
	}

	public function test_the_default_phrases_carry_the_ticket_and_the_desk(): void {
		self::assertSame(
			array(
				'desk'  => 'Ticket {{ticket}}, {{counter}}',
				'alone' => 'Ticket {{ticket}}',
			),
			Voice::phrases()
		);
	}

	public function test_a_filtered_phrase_is_kept_only_with_the_ticket_and_cleaned(): void {
		add_filter(
			'waitcast_call_phrases',
			static fn(): array => array(
				'desk'  => '  <b>Senha</b> {{ticket}}, dirija-se ao {{counter}}  ',
				'alone' => 'No ticket token here',
			)
		);
		$phrases = Voice::phrases();
		self::assertSame( 'Senha {{ticket}}, dirija-se ao {{counter}}', $phrases['desk'] );
		self::assertSame( 'Ticket {{ticket}}', $phrases['alone'], 'A phrase without the ticket falls back.' );

		remove_all_filters( 'waitcast_call_phrases' );
		add_filter( 'waitcast_call_phrases', static fn(): array => array( 'desk' => '{{ticket}} ' . str_repeat( 'a', 400 ) ) );
		self::assertSame( Voice::PHRASE_MAX, mb_strlen( Voice::phrases()['desk'] ) );

		remove_all_filters( 'waitcast_call_phrases' );
		add_filter( 'waitcast_call_phrases', static fn(): string => 'broken' );
		self::assertSame( 'Ticket {{ticket}}', Voice::phrases()['alone'] );
	}

	public function test_the_chime_is_drawn_unless_a_file_on_this_site_replaces_it(): void {
		self::assertSame( '', Voice::chime() );

		$own = home_url( '/wp-content/uploads/chime.mp3' );
		add_filter( 'waitcast_panel_chime', static fn(): string => $own );
		self::assertSame( $own, Voice::chime() );

		foreach ( array( 'https://elsewhere.example/chime.mp3', 'javascript:alert(1)', '/relative.mp3', 42 ) as $refused ) {
			remove_all_filters( 'waitcast_panel_chime' );
			add_filter( 'waitcast_panel_chime', static fn() => $refused );
			self::assertSame( '', Voice::chime(), (string) wp_json_encode( $refused ) );
		}
	}

	public function test_the_device_page_loads_the_voice_after_the_panel(): void {
		add_filter( 'waitcast_panel_chime', static fn(): string => home_url( '/chime.mp3' ) );
		$html = DevicePage::document();

		self::assertStringContainsString( 'data-wc-panel="sound"', $html );
		self::assertStringContainsString( 'Tap to turn on the sound', $html );
		self::assertStringContainsString( Plugin::url() . 'assets/js/panel-voice', $html );
		// The voice reads the device lazily, so the same registration serves the
		// panel and the Settings screen's sound test (#774).
		self::assertSame( array( Voice::TONES, Voice::LOUDNESS ), wp_scripts()->registered[ Voice::SCRIPT ]->deps );
		self::assertStringContainsString( Plugin::url() . 'assets/js/loudness', $html, 'A chime file is normalised like the content (#318).' );
		self::assertStringContainsString( Plugin::url() . 'assets/js/alert-tones', $html, 'An emergency plays its level\'s tone (#253).' );
		// The content player (#34) follows the panel too, beside the media
		// layer, and draws a post's code (#100) through the QR script.
		self::assertStringContainsString( Plugin::url() . 'assets/js/panel-content', $html );
		self::assertSame( array( 'waitcast-panel', 'waitcast-panel-stream', 'waitcast-panel-ticker', 'waitcast-panel-cards', 'waitcast-panel-music', 'waitcast-panel-plan', Qr::HANDLE, Voice::LOUDNESS, \WaitCast\Panel\Signal::SCRIPT, \WaitCast\Format::SCRIPT ), wp_scripts()->registered['waitcast-panel-content']->deps );
		// The cards (#748) draw an agenda's audience colours.
		self::assertSame( array( \WaitCast\Color::SCRIPT ), wp_scripts()->registered['waitcast-panel-cards']->deps );
		self::assertSame( array(), wp_scripts()->registered['waitcast-panel-music']->deps );
		self::assertSame( array(), wp_scripts()->registered['waitcast-panel-plan']->deps );
		// An online video's player (#652) loads before the content player that drives it.
		self::assertLessThan( strpos( $html, 'assets/js/panel-content' ), strpos( $html, 'assets/js/panel-stream' ) );
		// The headlines ticker (#476, #748) loads before the player that drives it.
		self::assertLessThan( strpos( $html, 'assets/js/panel-content' ), strpos( $html, 'assets/js/panel-ticker' ) );
		// So do the cards it draws (#748).
		self::assertLessThan( strpos( $html, 'assets/js/panel-content' ), strpos( $html, 'assets/js/panel-cards' ) );
		// And the music it plays (#748).
		self::assertLessThan( strpos( $html, 'assets/js/panel-content' ), strpos( $html, 'assets/js/panel-music' ) );
		// And what it plays when (#748).
		self::assertLessThan( strpos( $html, 'assets/js/panel-content' ), strpos( $html, 'assets/js/panel-plan' ) );
		self::assertStringContainsString( Plugin::url() . 'assets/js/qr', $html );
		// The plays counter (#649) loads before the board and the player that feed it.
		self::assertStringContainsString( Plugin::url() . 'assets/js/panel-plays', $html );
		self::assertStringContainsString( '<template data-waitcast-post>', $html );
		self::assertStringContainsString( 'data-waitcast-media', $html );

		$data = (string) wp_scripts()->get_data( 'waitcast-panel-voice', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastVoice = (\{.*\});/s', $data, $json ) );
		$config = json_decode( $json[1], true );
		self::assertSame( Voice::phrases(), $config['phrases'] );
		self::assertSame( home_url( '/chime.mp3' ), $config['chime'] );
	}

	public function test_the_settings_replace_the_defaults_and_the_filter_has_the_last_word(): void {
		Settings::update(
			array(
				'call_desk' => 'Senha {{ticket}}, {{counter}}',
				'chime'     => home_url( '/bell.mp3' ),
			)
		);
		self::assertSame( 'Senha {{ticket}}, {{counter}}', Voice::phrases()['desk'] );
		self::assertSame( 'Ticket {{ticket}}', Voice::phrases()['alone'], 'An empty setting keeps the default.' );
		self::assertSame( home_url( '/bell.mp3' ), Voice::chime() );

		add_filter(
			'waitcast_call_phrases',
			static function ( array $phrases ): array {
				$phrases['desk'] = 'Número {{ticket}}';
				return $phrases;
			}
		);
		add_filter( 'waitcast_panel_chime', static fn( string $url ): string => $url . '?v=2' );
		self::assertSame( 'Número {{ticket}}', Voice::phrases()['desk'] );
		self::assertSame( home_url( '/bell.mp3?v=2' ), Voice::chime() );
	}

	public function test_a_stored_value_off_the_rules_is_never_spoken_or_played(): void {
		update_option(
			Settings::OPTION,
			array(
				'call_desk' => 'No token',
				'chime'     => 'https://elsewhere.example/bell.mp3',
			)
		);
		self::assertSame( '', Settings::callDesk() );
		self::assertSame( 'Ticket {{ticket}}, {{counter}}', Voice::phrases()['desk'] );
		self::assertSame( '', Voice::chime() );
		self::assertSame( '', Voice::local( 'javascript:alert(1)' ) );
		self::assertSame( '', Voice::phrase( array( '{{ticket}}' ) ) );
	}
}
