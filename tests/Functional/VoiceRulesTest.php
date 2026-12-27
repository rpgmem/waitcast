<?php
/**
 * The panel's voice at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Panel\Voice;
use WP_UnitTestCase;

/**
 * What a panel speaks (#908) at its edges: phrases and text counted and cut
 * in characters, not bytes, from their start, and a site address matched
 * whatever the case of its host on either side.
 *
 * @covers \WaitCast\Panel\Voice
 */
final class VoiceRulesTest extends WP_UnitTestCase {

	public function test_a_phrase_is_counted_and_cut_in_characters(): void {
		$long = 'Ticket {{ticket}} ' . str_repeat( 'ç', Voice::PHRASE_MAX );
		add_filter(
			'waitcast_call_phrases',
			static fn(): array => array(
				'desk'  => $long,
				'alone' => $long,
			)
		);
		self::assertSame( mb_substr( $long, 0, Voice::PHRASE_MAX ), Voice::phrases()['desk'], 'A filter\'s phrase is cut to the limit.' );

		$fits = 'Ticket {{ticket}} ' . str_repeat( 'ç', 100 );
		self::assertSame( $fits, Voice::phrase( $fits ), 'Two bytes a letter, one character.' );
	}

	public function test_text_is_cut_in_characters_from_its_start(): void {
		$text = 'Welcome ' . str_repeat( 'ç', Voice::PHRASE_MAX );
		self::assertSame( mb_substr( $text, 0, Voice::PHRASE_MAX ), Voice::text( $text ) );
		self::assertSame( 'Welcome', Voice::text( 'Welcome' ) );
	}

	public function test_the_host_matches_whatever_its_case(): void {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$url  = 'http://' . strtoupper( $home ) . '/chime.mp3';
		self::assertSame( $url, Voice::local( $url ), 'An address in capitals is still the site\'s.' );

		$upper = static fn( string $address ): string => str_replace( $home, strtoupper( $home ), $address );
		add_filter( 'home_url', $upper );
		self::assertSame( 'http://' . $home . '/chime.mp3', Voice::local( 'http://' . $home . '/chime.mp3' ), 'So is one when the site is in capitals.' );
	}
}
