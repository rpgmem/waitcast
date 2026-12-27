<?php
/**
 * Online video addresses at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Streams;
use WaitCast\Model\ContentItems;
use WP_UnitTestCase;

/**
 * What an online video address (#896) is: a host in any case, a channel
 * id and a Vimeo key matched whole, no playlist from a path that is not
 * one; an IPv6 or capitalised local host is local; a panel's entry never
 * reloads and changes with its address; and the playlist check waits its
 * timeout and compares origins in any case.
 *
 * @covers \WaitCast\Content\Streams
 */
final class StreamsRulesTest extends WP_UnitTestCase {

	private const VIDEO   = 'dQw4w9WgXcQ';
	private const CHANNEL = 'UCaaaaaaaaaaaaaaaaaaaaaa';
	private const LIST    = 'PLaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/**
	 * The last request's arguments.
	 *
	 * @var array<string, mixed>
	 */
	private array $sent = array();

	public function test_an_address_is_read_in_any_case_and_matched_whole(): void {
		self::assertSame( self::VIDEO, Streams::parse( 'https://WWW.YOUTUBE.COM/watch?v=' . self::VIDEO )['id'] ?? null );
		self::assertTrue( Streams::mix( 'https://WWW.YouTube.com/watch?v=' . self::VIDEO . '&list=RDaaaaaaaaaaa' ) );

		self::assertNotNull( Streams::parse( 'https://www.youtube.com/channel/' . self::CHANNEL . '/live' ) );
		self::assertNull( Streams::parse( 'https://www.youtube.com/channel/x' . self::CHANNEL . '/live' ) );
		self::assertNull( Streams::parse( 'https://www.youtube.com/channel/' . self::CHANNEL . 'x/live' ) );

		self::assertNull( Streams::parse( 'https://www.youtube.com/watch/' . self::VIDEO . '?list=' . self::LIST ), 'A path under watch is no playlist.' );
		self::assertNull( Streams::parse( 'https://www.youtube.com/shorts?list=' . self::LIST ), 'Nor is shorts alone.' );

		self::assertNotNull( Streams::parse( 'https://vimeo.com/76979871/abcdef' ) );
		self::assertNull( Streams::parse( 'https://vimeo.com/76979871/xabcdef' ) );
		self::assertNull( Streams::parse( 'https://vimeo.com/76979871/abcdefx' ) );
	}

	public function test_an_ipv6_or_capitalised_local_host_is_local(): void {
		self::assertFalse( Streams::local( 'https://[2001:4860::8888]/live.m3u8' ), 'A public IPv6 address.' );
		self::assertTrue( Streams::local( 'http://[fd00::1]/live.m3u8' ) );
		self::assertTrue( Streams::local( 'http://MEDIA.LOCAL/live.m3u8' ) );
	}

	public function test_an_entry_never_reloads_and_changes_with_its_address(): void {
		$item  = array(
			'id'          => 7,
			'kind'        => ContentItems::KIND_STREAM,
			'url'         => 'https://www.youtube.com/watch?v=' . self::VIDEO,
			'stream_end'  => ContentItems::STREAM_END_VIDEO,
			'stream_turn' => ContentItems::STREAM_TURN_WHOLE,
			'video_sound' => 0,
			'duration'    => 60,
		);
		$entry = Streams::entry( $item, array() );
		self::assertIsArray( $entry );
		self::assertSame( 0, $entry['reload'] );
		self::assertFalse( $entry['same'] );

		$other = Streams::entry( array( 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa' ) + $item, array() );
		self::assertNotSame( $entry['version'], $other['version'] ?? null );
	}

	/**
	 * Answer every request with a playlist that names an origin.
	 *
	 * @param string $origin The origin it allows.
	 */
	private function answer( string $origin ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, array $args ) use ( $origin ): array {
				$this->sent = $args;
				return array(
					'headers'  => array( 'access-control-allow-origin' => $origin ),
					'body'     => "#EXTM3U\n",
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			2
		);
	}

	public function test_the_playlist_check_waits_its_timeout_and_compares_origins_in_any_case(): void {
		add_filter( 'home_url', static fn(): string => 'https://Example.org' );
		add_filter( 'http_request_timeout', static fn(): int => 30 );
		$this->answer( 'https://example.org' );
		self::assertNull( Streams::check( 'https://streams.example.com/live.m3u8', true ) );
		self::assertSame( Streams::CHECK_TIMEOUT, $this->sent['timeout'] ?? null, 'Its own, whatever the site sets.' );
	}
}
