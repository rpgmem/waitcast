<?php
/**
 * Online videos: what an address is, what a panel plays, the save's check.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Schedule;
use WaitCast\Content\Streams;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * The online video kind (#652): YouTube, Vimeo and HLS addresses, the
 * players a panel opens, the one request a save makes for an HLS stream,
 * and the Web page that refuses a video's address.
 *
 * @covers \WaitCast\Content\Streams
 * @covers \WaitCast\Model\ContentItems
 * @covers \WaitCast\Rest\ContentController
 */
final class StreamsTest extends \WP_UnitTestCase {

	private const PLAYLIST = "#EXTM3U\n#EXT-X-VERSION:3\n";

	private int $location;

	/**
	 * The requests the site made, by address.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * What the next request answers.
	 *
	 * @var array<string, mixed>|WP_Error
	 */
	private array|WP_Error $answer = array();

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->requests = array();
		$this->answer   = $this->playlist( '*' );
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
	}

	/**
	 * Answer every request from the test, and keep it.
	 *
	 * @param mixed                $pre  What another filter answered.
	 * @param array<string, mixed> $args The request's arguments.
	 * @param string               $url  The address.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer( mixed $pre, array $args, string $url ): array|WP_Error {
		unset( $pre );
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return $this->answer;
	}

	/**
	 * A playlist's answer, with the origin it allows.
	 *
	 * @param string|null $allowed The Access-Control-Allow-Origin header, or null for none.
	 * @param int         $code    The status.
	 * @param string      $body    The body.
	 * @return array<string, mixed>
	 */
	private function playlist( ?string $allowed, int $code = 200, string $body = self::PLAYLIST ): array {
		return array(
			'headers'  => null === $allowed ? array() : array( 'access-control-allow-origin' => $allowed ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Save an online video.
	 *
	 * @param string               $url     Its address.
	 * @param array<string, mixed> $columns More columns.
	 * @return int|WP_Error
	 */
	private function save( string $url, array $columns = array() ): int|WP_Error {
		return ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_STREAM,
				'url'         => $url,
			) + $columns
		);
	}

	/**
	 * The message of a refusal, or '' when the save took it.
	 *
	 * @param int|WP_Error|null $result A save's or a check's answer.
	 */
	private function refusal( int|WP_Error|null $result ): string {
		return $result instanceof WP_Error ? $result->get_error_message() : '';
	}

	/**
	 * Every address a person pastes from the providers' pages, and what it is.
	 *
	 * @return array<string, array{0: string, 1: array{provider: string, id: string, hash: string, live: bool, url: string, list: string}|null}>
	 */
	public function addresses(): array {
		$youtube = static fn( string $id, string $hash = '', bool $live = false ): array => array(
			'provider' => 'youtube',
			'id'       => $id,
			'hash'     => $hash,
			'live'     => $live,
			'url'      => '',
			'list'     => '',
		);
		$list    = static fn( string $list ): array => array(
			'provider' => 'youtube',
			'id'       => '',
			'hash'     => '',
			'live'     => false,
			'url'      => '',
			'list'     => $list,
		);
		$vimeo   = static fn( string $id, string $hash = '', bool $live = false ): array => array(
			'provider' => 'vimeo',
			'id'       => $id,
			'hash'     => $hash,
			'live'     => $live,
			'url'      => '',
			'list'     => '',
		);
		return array(
			'watch'                => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10s', $youtube( 'dQw4w9WgXcQ' ) ),
			'watch on mobile'      => array( 'https://m.youtube.com/watch?v=dQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'short link'           => array( 'https://youtu.be/dQw4w9WgXcQ?si=abc', $youtube( 'dQw4w9WgXcQ' ) ),
			'shorts'               => array( 'https://youtube.com/shorts/dQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'live video'           => array( 'https://www.youtube.com/live/dQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'embedded player'      => array( 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'channel live'         => array( 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv/live', $youtube( '', 'UCabcdefghijklmnopqrstuv', true ) ),
			'http'                 => array( 'http://www.youtube.com/watch?v=dQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'id too short'         => array( 'https://www.youtube.com/watch?v=dQw4w9WgXc', null ),
			'id too long'          => array( 'https://youtu.be/dQw4w9WgXcQQ', null ),
			'no id'                => array( 'https://www.youtube.com/watch', null ),
			'watch with more path' => array( 'https://www.youtube.com/watch/more?v=dQw4w9WgXcQ', null ),
			'shorts with more'     => array( 'https://www.youtube.com/shorts/dQw4w9WgXcQ/more', null ),
			'a channel page'       => array( 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv', null ),
			'channel id wrong'     => array( 'https://www.youtube.com/channel/UCabc/live', null ),
			'channel videos'       => array( 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv/videos', null ),
			'a playlist'           => array( 'https://www.youtube.com/playlist?list=PLabcdefghij', $list( 'PLabcdefghij' ) ),
			'a playlist embedded'  => array( 'https://www.youtube-nocookie.com/embed/videoseries?list=PLabcdefghij', $list( 'PLabcdefghij' ) ),
			'a playlist player'    => array( 'https://www.youtube.com/embed?listType=playlist&list=PLabcdefghij', $list( 'PLabcdefghij' ) ),
			'a video of a list'    => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PLabcdefghij', $list( 'PLabcdefghij' ) ),
			'uploads'              => array( 'https://www.youtube.com/playlist?list=UUBR8-60-B28hp2BmDPdntcQ', $list( 'UUBR8-60-B28hp2BmDPdntcQ' ) ),
			'a list too short'     => array( 'https://www.youtube.com/playlist?list=PL123', null ),
			'a mix'                => array( 'https://youtube.com/playlist?list=RDm09A78Ek6Tg', null ),
			'a video of a mix'     => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=RDdQw4w9WgXcQ', $youtube( 'dQw4w9WgXcQ' ) ),
			'a list on a short'    => array( 'https://www.youtube.com/shorts/dQw4w9WgXcQ?list=PLabcdefghij', $youtube( 'dQw4w9WgXcQ' ) ),
			'vimeo'                => array( 'https://vimeo.com/76979871', $vimeo( '76979871' ) ),
			'vimeo unlisted'       => array( 'https://vimeo.com/76979871/abc123def4', $vimeo( '76979871', 'abc123def4' ) ),
			'vimeo player'         => array( 'https://player.vimeo.com/video/76979871?h=abc123def4', $vimeo( '76979871', 'abc123def4' ) ),
			'vimeo player plain'   => array( 'https://player.vimeo.com/video/76979871', $vimeo( '76979871' ) ),
			'vimeo event'          => array( 'https://vimeo.com/event/123456', $vimeo( '123456', '', true ) ),
			'vimeo www'            => array( 'https://www.vimeo.com/76979871', $vimeo( '76979871' ) ),
			'vimeo not a number'   => array( 'https://vimeo.com/channels', null ),
			'vimeo key not hex'    => array( 'https://vimeo.com/76979871/zzzzzz', null ),
			'vimeo key too short'  => array( 'https://vimeo.com/76979871/abc12', null ),
			'vimeo too deep'       => array( 'https://vimeo.com/76979871/abc123def4/more', null ),
			'vimeo event no id'    => array( 'https://vimeo.com/event/live', null ),
			'vimeo event deep'     => array( 'https://vimeo.com/event/123456/embed', null ),
			'vimeo player other'   => array( 'https://player.vimeo.com/api/76979871', null ),
			'vimeo player deep'    => array( 'https://player.vimeo.com/video/76979871/more', null ),
			'hls'                  => array( 'https://cdn.example.net/live/index.m3u8', array( 'provider' => 'hls', 'id' => '', 'hash' => '', 'live' => true, 'url' => 'https://cdn.example.net/live/index.m3u8', 'list' => '' ) ),
			'hls in capitals'      => array( 'https://cdn.example.net/LIVE.M3U8?token=1', array( 'provider' => 'hls', 'id' => '', 'hash' => '', 'live' => true, 'url' => 'https://cdn.example.net/LIVE.M3U8?token=1', 'list' => '' ) ),
			'another site'         => array( 'https://example.org/watch?v=dQw4w9WgXcQ', null ),
			'a lookalike host'     => array( 'https://notyoutube.com/watch?v=dQw4w9WgXcQ', null ),
			'not the web'          => array( 'ftp://cdn.example.net/live.m3u8', null ),
			'no host'              => array( 'https:///live.m3u8', null ),
			'no host, one slash'   => array( 'https:/live.m3u8', null ),
			'not an address'       => array( 'dQw4w9WgXcQ', null ),
		);
	}

	/**
	 * Each address a person pastes is read as the provider's video, or as none.
	 *
	 * @dataProvider addresses
	 *
	 * @param string                    $url      The address.
	 * @param array<string, mixed>|null $expected What it is.
	 */
	public function test_an_address_is_read_as_the_video_it_names( string $url, ?array $expected ): void {
		self::assertSame( $expected, Streams::parse( $url ) );
	}

	public function test_a_panel_plays_the_providers_player_muted_without_controls(): void {
		$player = static fn( string $url ): string => Streams::player( (array) Streams::parse( $url ) );

		self::assertSame( 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&mute=1&controls=0&playsinline=1&rel=0&enablejsapi=1&origin=http://example.org', $player( 'https://youtu.be/dQw4w9WgXcQ' ) );
		self::assertSame( 'https://www.youtube-nocookie.com/embed?autoplay=1&mute=1&controls=0&playsinline=1&rel=0&enablejsapi=1&origin=http://example.org&listType=playlist&list=PLabcdefghij', $player( 'https://www.youtube.com/playlist?list=PLabcdefghij' ) );
		self::assertSame( 'https://www.youtube-nocookie.com/embed/live_stream?autoplay=1&mute=1&controls=0&playsinline=1&rel=0&enablejsapi=1&origin=http://example.org&channel=UCabcdefghijklmnopqrstuv', $player( 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv/live' ) );
		self::assertSame( 'https://player.vimeo.com/video/76979871?autoplay=1&muted=1&controls=0&playsinline=1&dnt=1', $player( 'https://vimeo.com/76979871' ) );
		self::assertSame( 'https://player.vimeo.com/video/76979871?autoplay=1&muted=1&controls=0&playsinline=1&dnt=1&h=abc123def4', $player( 'https://vimeo.com/76979871/abc123def4' ) );
		self::assertSame( 'https://vimeo.com/event/123456/embed?autoplay=1&muted=1&controls=0&playsinline=1&dnt=1', $player( 'https://vimeo.com/event/123456' ) );
		self::assertSame( 'https://cdn.example.net/live/index.m3u8', $player( 'https://cdn.example.net/live/index.m3u8' ) );

		// The origin YouTube answers to keeps the site's port.
		add_filter( 'home_url', static fn(): string => 'https://example.org:8443/school' );
		self::assertStringEndsWith( '&origin=https://example.org:8443', $player( 'https://youtu.be/dQw4w9WgXcQ' ) );
	}

	public function test_an_address_on_the_local_network_is_told_apart(): void {
		foreach ( array( 'http://192.168.0.10/live.m3u8', 'http://10.0.0.5:8888/cam/index.m3u8', 'http://127.0.0.1/live.m3u8', 'http://[fd00::1]/live.m3u8', 'http://localhost/live.m3u8', 'http://gateway/live.m3u8', 'http://camera.local/live.m3u8', 'http://nvr.lan/live.m3u8', 'http://cam.internal/live.m3u8', 'http://cam.home.arpa/live.m3u8' ) as $url ) {
			self::assertTrue( Streams::local( $url ), $url );
		}
		foreach ( array( 'https://8.8.8.8/live.m3u8', 'https://cdn.example.net/live.m3u8', 'https://local.example.net/live.m3u8', 'not an address' ) as $url ) {
			self::assertFalse( Streams::local( $url ), $url );
		}
	}

	public function test_a_youtube_or_vimeo_video_is_saved_without_a_request(): void {
		self::assertIsInt( $this->save( 'https://youtu.be/dQw4w9WgXcQ' ) );
		self::assertIsInt( $this->save( 'https://vimeo.com/76979871' ) );
		self::assertSame( array(), $this->requests );
	}

	public function test_an_address_that_is_no_online_video_is_refused_with_what_to_paste(): void {
		$refused = $this->save( 'https://example.org/news' );
		self::assertSame( 'Paste the address of a YouTube or Vimeo video, or of an HLS stream (an address ending in .m3u8).', $this->refusal( $refused ) );
		self::assertSame( array( 'status' => 400, 'column' => 'url' ), $refused instanceof WP_Error ? $refused->get_error_data() : null );
		self::assertNotSame( '', $this->refusal( $this->save( 'not an address' ) ) );
	}

	public function test_a_youtube_mix_is_refused_with_why_and_a_playlist_is_saved(): void {
		self::assertStringStartsWith( 'This is a YouTube Mix', $this->refusal( $this->save( 'https://youtube.com/playlist?list=RDm09A78Ek6Tg' ) ) );
		self::assertTrue( Streams::mix( 'https://www.youtube.com/embed/videoseries?list=RDm09A78Ek6Tg' ) );
		self::assertFalse( Streams::mix( 'https://www.youtube.com/playlist?list=PLabcdefghij' ) );
		self::assertFalse( Streams::mix( 'https://example.org/playlist?list=RDm09A78Ek6Tg' ) );
		self::assertIsInt( $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghij' ) );
		self::assertSame( array(), $this->requests );
	}

	public function test_only_a_playlist_plays_one_video_a_turn(): void {
		$one = array( 'stream_turn' => ContentItems::STREAM_TURN_ONE );
		self::assertSame( array( 'whole', 'one' ), ContentItems::STREAM_TURNS );
		self::assertTrue( Streams::playlist( 'https://www.youtube.com/playlist?list=PLabcdefghij' ) );
		self::assertFalse( Streams::playlist( 'https://youtu.be/dQw4w9WgXcQ' ) );
		self::assertFalse( Streams::playlist( 'https://vimeo.com/76979871' ) );
		$list = $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghij', $one );
		self::assertIsInt( $list );
		self::assertSame( ContentItems::STREAM_TURN_ONE, ContentItems::find( $list )['stream_turn'] ?? null );
		self::assertIsInt( $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghij' ), 'The whole playlist by default.' );
		self::assertSame( ContentItems::STREAM_TURN_WHOLE, ContentItems::find( (int) $this->save( 'https://youtu.be/dQw4w9WgXcQ' ) )['stream_turn'] ?? null );
		foreach ( array( 'https://youtu.be/dQw4w9WgXcQ', 'https://vimeo.com/76979871' ) as $video ) {
			$refused = $this->save( $video, $one );
			self::assertInstanceOf( WP_Error::class, $refused, $video );
			self::assertSame( array( 'status' => 400, 'column' => 'stream_turn' ), $refused->get_error_data() );
		}
		$never = $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghij', array( 'stream_turn' => 'some' ) );
		self::assertInstanceOf( WP_Error::class, $never );
		// A playlist that becomes a single video cannot keep playing by turns.
		$moved = ContentItems::update( $list, array( 'url' => 'https://youtu.be/dQw4w9WgXcQ' ) );
		self::assertInstanceOf( WP_Error::class, $moved );
		self::assertSame( 'stream_turn', $moved->get_error_data()['column'] ?? '' );
	}

	public function test_a_panel_gets_what_a_playlist_plays_each_turn(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$whole = $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghij' );
		$one   = $this->save( 'https://www.youtube.com/playlist?list=PLabcdefghik', array( 'stream_turn' => ContentItems::STREAM_TURN_ONE ) );
		self::assertIsInt( $whole );
		self::assertIsInt( $one );
		$manifest = static fn(): array => array_column( Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), '2026-12-21' )['items'], null, 'id' );
		$entries  = $manifest();
		self::assertSame( 'whole', $entries[ $whole ]['stream']['turn'] ?? null );
		self::assertSame( 'one', $entries[ $one ]['stream']['turn'] ?? null );
		self::assertTrue( $entries[ $one ]['stream']['playlist'] );
		// What it plays each turn is part of what the panel keeps.
		$before = $entries[ $whole ]['version'];
		ContentItems::update( $whole, array( 'stream_turn' => ContentItems::STREAM_TURN_ONE ) );
		self::assertNotSame( $before, $manifest()[ $whole ]['version'] );
	}

	public function test_a_manager_asks_what_a_pasted_address_is_without_a_request(): void {
		$ask = static function ( string $url ): \WP_REST_Response {
			$request = new \WP_REST_Request( 'POST', '/waitcast/v1/content/stream-check' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'url' => $url ) ) );
			return rest_do_request( $request );
		};
		self::assertSame( 401, $ask( 'https://youtu.be/dQw4w9WgXcQ' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertSame(
			array(
				'ok'       => true,
				'message'  => '',
				'provider' => 'youtube',
				'player'   => Streams::player( (array) Streams::parse( 'https://www.youtube.com/playlist?list=PLabcdefghij' ) ),
				'playlist' => true,
				'live'     => false,
			),
			$ask( ' https://www.youtube.com/playlist?list=PLabcdefghij ' )->get_data()
		);
		$mix = $ask( 'https://youtube.com/playlist?list=RDm09A78Ek6Tg' )->get_data();
		self::assertFalse( $mix['ok'] );
		self::assertStringStartsWith( 'This is a YouTube Mix', $mix['message'] );
		// Vimeo and HLS get no player: the save checks them, and HLS is not reached here.
		self::assertSame( '', $ask( 'https://vimeo.com/76979871' )->get_data()['player'] );
		$hls = $ask( 'https://cdn.example.net/live/index.m3u8' )->get_data();
		self::assertTrue( $hls['ok'] );
		self::assertSame( '', $hls['player'] );
		self::assertTrue( $hls['live'] );
		self::assertSame( array(), $this->requests );
	}

	public function test_an_hls_stream_is_asked_for_once_as_a_panel_would(): void {
		$id = $this->save( 'https://cdn.example.net/live/index.m3u8' );
		self::assertIsInt( $id );
		self::assertCount( 1, $this->requests );
		self::assertSame( 'https://cdn.example.net/live/index.m3u8', $this->requests[0]['url'] );
		self::assertSame( Streams::CHECK_TIMEOUT, $this->requests[0]['args']['timeout'] );
		self::assertSame( 5, Streams::CHECK_TIMEOUT );
		self::assertSame( 2, $this->requests[0]['args']['redirection'] );
		self::assertSame( 65536, $this->requests[0]['args']['limit_response_size'] );
		self::assertTrue( $this->requests[0]['args']['reject_unsafe_urls'] );
		self::assertSame( array( 'Origin' => 'http://example.org' ), $this->requests[0]['args']['headers'] );

		// Another edit with the same address asks nothing, even with the stream off.
		$this->answer = new WP_Error( 'http_request_failed', 'Connection refused' );
		self::assertTrue( ContentItems::update( $id, array( 'duration' => 60 ) ) );
		self::assertTrue( ContentItems::update( $id, array( 'url' => 'https://cdn.example.net/live/index.m3u8' ) ) );
		self::assertCount( 1, $this->requests );

		// A new address is asked for again.
		self::assertStringStartsWith( 'The site could not reach the stream (Connection refused).', $this->refusal( ContentItems::update( $id, array( 'url' => 'https://cdn.example.net/other.m3u8' ) ) ) );
		self::assertCount( 2, $this->requests );
	}

	public function test_an_hls_stream_on_the_local_network_is_saved_without_a_request(): void {
		self::assertIsInt( $this->save( 'http://192.168.0.10:8888/cam/index.m3u8' ) );
		self::assertIsInt( $this->save( 'http://camera.local/index.m3u8' ) );
		self::assertSame( array(), $this->requests );
	}

	public function test_an_hls_stream_that_would_not_play_is_refused_with_why(): void {
		$url = 'https://cdn.example.net/live/index.m3u8';

		$this->answer = new WP_Error( 'http_request_failed', 'Operation timed out' );
		self::assertSame( 'The site could not reach the stream (Operation timed out). Check the address and that the stream is on. A stream on the school\'s network is saved without this check when its address is a local IP address (such as 192.168.0.10).', $this->refusal( Streams::check( $url, true ) ) );

		$this->answer = $this->playlist( '*', 404, 'Not found' );
		self::assertSame( 'The stream answered with the error 404. Check the address.', $this->refusal( Streams::check( $url, true ) ) );
		$this->answer = $this->playlist( '*', 204, self::PLAYLIST );
		self::assertSame( 'The stream answered with the error 204. Check the address.', $this->refusal( Streams::check( $url, true ) ) );

		$this->answer = $this->playlist( '*', 200, '<html>Login</html>' );
		self::assertSame( 'This address does not answer with an HLS playlist. Check the address of the stream (an address ending in .m3u8).', $this->refusal( Streams::check( $url, true ) ) );

		$cors = 'The stream does not let other sites play it: its server must send the header Access-Control-Allow-Origin with * or http://example.org.';
		$this->answer = $this->playlist( null );
		self::assertSame( $cors, $this->refusal( Streams::check( $url, true ) ) );
		$this->answer = $this->playlist( 'https://another.example' );
		self::assertSame( $cors, $this->refusal( Streams::check( $url, true ) ) );

		// What a panel of this site may read plays.
		foreach ( array( '*', 'http://example.org', 'HTTP://EXAMPLE.ORG/', ' * ' ) as $allowed ) {
			$this->answer = $this->playlist( $allowed );
			self::assertNull( Streams::check( $url, true ), $allowed );
		}
		$this->answer = $this->playlist( '*', 200, "\xEF\xBB\xBF\r\n" . self::PLAYLIST );
		self::assertNull( Streams::check( $url, true ) );

		// A header sent twice is read by its first value.
		$this->answer            = $this->playlist( null );
		$this->answer['headers'] = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'access-control-allow-origin' => array( '*', 'https://another.example' ) ) );
		self::assertNull( Streams::check( $url, true ) );
	}

	public function test_a_site_over_https_refuses_a_stream_over_http_without_a_request(): void {
		$message = 'The panels open the site over HTTPS, so the browser blocks a stream over HTTP: give the stream an HTTPS address.';
		self::assertNull( Streams::check( 'http://cdn.example.net/live.m3u8', true ) );

		add_filter( 'home_url', static fn(): string => 'https://example.org' );
		$this->requests = array();
		self::assertSame( $message, $this->refusal( Streams::check( 'http://cdn.example.net/live.m3u8', true ) ) );
		self::assertSame( $message, $this->refusal( Streams::check( 'http://192.168.0.10/live.m3u8', false ) ) );
		self::assertNull( Streams::check( 'https://cdn.example.net/live.m3u8', true ) );
		self::assertNull( Streams::check( 'HTTPS://cdn.example.net/live.m3u8', false ) );
		self::assertCount( 1, $this->requests );

		// A provider's player is always the provider's HTTPS address.
		self::assertNull( Streams::check( 'http://www.youtube.com/watch?v=dQw4w9WgXcQ', true ) );
	}

	public function test_a_web_page_refuses_a_videos_address_and_names_the_online_video(): void {
		$message = 'This is a video address (YouTube, Vimeo or an HLS stream): add it as an Online video, which ends with the video, instead of a Web page.';
		foreach ( array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://youtu.be/dQw4w9WgXcQ', 'https://vimeo.com/76979871', 'https://cdn.example.net/live/index.m3u8' ) as $url ) {
			$refused = ContentItems::insert(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_PAGE,
					'url'         => $url,
				)
			);
			self::assertSame( $message, $this->refusal( $refused ), $url );
			self::assertSame( array( 'status' => 400, 'column' => 'url' ), $refused instanceof WP_Error ? $refused->get_error_data() : null );
		}

		// A link card only points at the video, so it may name one.
		self::assertIsInt(
			ContentItems::insert(
				array(
					'location_id'   => $this->location,
					'kind'          => ContentItems::KIND_LINK,
					'url'           => 'https://youtu.be/dQw4w9WgXcQ',
					'caption_title' => 'Watch at home',
				)
			)
		);

		// A channel page or a playlist is a page.
		self::assertIsInt(
			ContentItems::insert(
				array(
					'location_id' => $this->location,
					'kind'        => ContentItems::KIND_PAGE,
					'url'         => 'https://www.youtube.com/@school',
				)
			)
		);
		self::assertSame( array(), $this->requests );
	}

	public function test_the_list_marks_a_web_page_saved_with_a_videos_address(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/news',
			)
		);
		self::assertIsInt( $page );
		// Saved before the online video was its own kind, which the model refuses now.
		$old = ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/old',
			)
		);
		self::assertIsInt( $old );
		$wpdb->update( Schema::table( Schema::CONTENT ), array( 'url' => 'https://vimeo.com/76979871' ), array( 'id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a row as an earlier release stored it.
		$stream = $this->save( 'https://vimeo.com/76979871' );
		self::assertIsInt( $stream );

		$list = new \WP_REST_Request( 'GET', '/waitcast/v1/content' );
		$list->set_param( 'location_id', $this->location );
		$marked = array();
		foreach ( rest_do_request( $list )->get_data()['items'] as $row ) {
			$marked[ (int) $row['id'] ] = $row['stream_address'];
		}
		self::assertSame(
			array(
				$page   => false,
				$old    => true,
				$stream => false,
			),
			$marked,
			'Only a web page holding a video\'s address is marked; the online video itself is not.'
		);
	}

	public function test_only_an_online_video_says_when_it_ends(): void {
		self::assertIsInt( $this->save( 'https://youtu.be/dQw4w9WgXcQ', array( 'stream_end' => ContentItems::STREAM_END_TIME ) ) );
		$never = $this->save( 'https://youtu.be/dQw4w9WgXcQ', array( 'stream_end' => 'never' ) );
		self::assertInstanceOf( WP_Error::class, $never );
		self::assertSame( array( 'status' => 400, 'column' => 'stream_end' ), $never->get_error_data() );
		self::assertSame( array( 'video', 'time' ), ContentItems::STREAM_ENDS );

		$page = ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_PAGE,
				'url'         => 'https://example.org/news',
				'stream_end'  => ContentItems::STREAM_END_TIME,
			)
		);
		self::assertInstanceOf( WP_Error::class, $page );
		self::assertSame( array( 'status' => 400, 'column' => 'stream_end' ), $page->get_error_data() );
	}

	public function test_a_manager_sets_how_it_ends_through_the_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$send = static function ( string $method, string $path, array $body ): \WP_REST_Response {
			$request = new \WP_REST_Request( $method, '/waitcast/v1' . $path );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $request );
		};
		$answer = $send(
			'POST',
			'/content',
			array(
				'location_id' => $this->location,
				'kind'        => 'stream',
				'url'         => 'https://youtu.be/dQw4w9WgXcQ',
				'stream_end'  => 'time',
			)
		);
		self::assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		self::assertSame( 'time', $answer->get_data()['stream_end'] );

		$refused = $send( 'POST', '/content/' . $answer->get_data()['id'], array( 'stream_end' => 'never' ) );
		self::assertSame( 400, $refused->get_status() );
		self::assertSame( 'stream_end', $refused->get_data()['data']['column'] ?? '' );
	}

	public function test_a_panel_gets_the_player_how_it_ends_and_whether_it_sounds(): void {
		$pairing = Pairing::create( Devices::KIND_PANEL, $this->location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$video = $this->save( 'https://youtu.be/dQw4w9WgXcQ', array( 'duration' => 90 ) );
		$live  = $this->save(
			'https://vimeo.com/event/123456',
			array(
				'stream_end'  => ContentItems::STREAM_END_TIME,
				'video_sound' => 1,
			)
		);
		self::assertIsInt( $video );
		self::assertIsInt( $live );

		$entries = array();
		foreach ( Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), '2026-12-21' )['items'] as $entry ) {
			$entries[ (int) $entry['id'] ] = $entry;
		}
		self::assertSame( 'stream', $entries[ $video ]['kind'] );
		self::assertSame( Streams::player( (array) Streams::parse( 'https://youtu.be/dQw4w9WgXcQ' ) ), $entries[ $video ]['url'] );
		self::assertSame( 90, $entries[ $video ]['seconds'] );
		self::assertFalse( $entries[ $video ]['sound'] );
		self::assertSame(
			array(
				'provider' => 'youtube',
				'ends'     => 'video',
				'live'     => false,
				'playlist' => false,
				'turn'     => '',
			),
			$entries[ $video ]['stream']
		);
		self::assertSame( 0, $entries[ $video ]['bytes'] );
		self::assertSame( '', $entries[ $video ]['title'] );

		self::assertTrue( $entries[ $live ]['sound'] );
		self::assertSame( 300, $entries[ $live ]['seconds'] );
		self::assertSame(
			array(
				'provider' => 'vimeo',
				'ends'     => 'time',
				'live'     => true,
				'playlist' => false,
				'turn'     => '',
			),
			$entries[ $live ]['stream']
		);

		// How it ends is part of what the panel keeps.
		$before = $entries[ $live ]['version'];
		ContentItems::update( $live, array( 'stream_end' => ContentItems::STREAM_END_VIDEO ) );
		$after = array_column( Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), '2026-12-21' )['items'], 'version', 'id' );
		self::assertNotSame( $before, $after[ $live ] );
		self::assertSame( 12, strlen( $after[ $live ] ) );

		// An address that stopped being a video leaves the panel's day.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'waitcast_content_items', array( 'url' => 'https://example.org/gone' ), array( 'id' => $video ) );
		wp_cache_flush();
		$ids = array_column( Schedule::manifest( (array) Devices::find( (int) $claim['device']['id'] ), '2026-12-21' )['items'], 'id' );
		self::assertNotContains( $video, array_map( 'intval', $ids ) );
		self::assertContains( $live, array_map( 'intval', $ids ) );
	}
}
