<?php
/**
 * Online videos: YouTube, Vimeo and HLS streams (#652).
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Plugin;
use WP_Error;

/**
 * What an online video's address is, the address a panel plays, and the one
 * check a save makes.
 *
 * A YouTube or Vimeo address is played through the provider's embedded
 * player, which the panel drives over `postMessage`; no script of the
 * provider ever runs in the panel's page, which holds the device's token.
 * YouTube plays from its privacy-enhanced domain. An HLS playlist (`.m3u8`)
 * is played by the panel itself.
 *
 * A stream on the school's network (a camera's gateway) is reached by the
 * panel, never by the site, so its address is saved without a request. Any
 * other HLS address is asked for once, when it changes, to say at once that
 * it answers with a playlist the panel is allowed to read.
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Entry from Schedule
 * @phpstan-import-type Window from Schedule
 * @phpstan-type Stream array{provider: string, id: string, hash: string, live: bool, url: string, list: string}
 * @phpstan-type Check array{ok: bool, message: string, provider: string, player: string, playlist: bool, live: bool}
 */
final class Streams {

	public const YOUTUBE = 'youtube';
	public const VIMEO   = 'vimeo';
	public const HLS     = 'hls';

	/**
	 * The version of hls.js in `libs/js/` (its light build), which a panel
	 * loads only for an HLS stream its browser cannot play itself. The
	 * file's name carries it, so a bump without the new file fails loudly.
	 * It is declared in the main plugin file, with the other libraries.
	 */
	public const HLS_VERSION = \WAITCAST_HLS_LIGHT_VERSION;

	/**
	 * How long the save waits for an HLS playlist, in seconds.
	 */
	public const CHECK_TIMEOUT = 5;

	/**
	 * The most of a playlist the save reads, in bytes: its first line says
	 * what it is.
	 */
	private const CHECK_BYTES = 65536;

	/**
	 * The hosts of YouTube's pages and players.
	 */
	private const YOUTUBE_HOSTS = array( 'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com' );

	/**
	 * YouTube's short links.
	 */
	private const YOUTUBE_SHORT = 'youtu.be';

	/**
	 * A YouTube playlist a panel can finish (#728): a person's or a
	 * channel's list (`PL`, `OL`), a channel's uploads (`UU`) or favourites
	 * (`FL`). A Mix (`RD`) is made by YouTube for each viewer and never ends.
	 */
	private const YOUTUBE_LIST = '/^(PL|OL|UU|FL)[A-Za-z0-9_-]{10,}$/';

	/**
	 * The hosts of Vimeo's pages and player.
	 */
	private const VIMEO_HOSTS = array( 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' );

	/**
	 * Host names that only a local network knows.
	 */
	private const LOCAL_SUFFIXES = array( '.local', '.lan', '.internal', '.home.arpa' );

	/**
	 * What an address is as an online video, or null when it is none.
	 *
	 * @param string $url An address.
	 * @return Stream|null
	 */
	public static function parse( string $url ): ?array {
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return null;
		}
		$path  = (string) ( $parts['path'] ?? '' );
		$query = array();
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );
		if ( str_ends_with( strtolower( $path ), '.m3u8' ) ) {
			return self::stream( self::HLS, '', '', true, $url );
		}
		$segments = array_values( array_filter( explode( '/', $path ), static fn( string $part ): bool => '' !== $part ) );
		if ( self::YOUTUBE_SHORT === $host ) {
			return self::youtube( $segments[0] ?? '' );
		}
		if ( in_array( $host, self::YOUTUBE_HOSTS, true ) ) {
			return self::youtubePath( $segments, $query );
		}
		if ( in_array( $host, self::VIMEO_HOSTS, true ) ) {
			return self::vimeoPath( $host, $segments, $query );
		}
		return null;
	}

	/**
	 * The address a panel plays: a provider's player, muted and without its
	 * controls, or the HLS playlist itself.
	 *
	 * @param array<string, mixed> $stream A parsed stream.
	 * @phpstan-param Stream $stream
	 */
	public static function player( array $stream ): string {
		if ( self::YOUTUBE === $stream['provider'] ) {
			$args = array(
				'autoplay'    => '1',
				'mute'        => '1',
				'controls'    => '0',
				'playsinline' => '1',
				'rel'         => '0',
				'enablejsapi' => '1',
				'origin'      => self::origin(),
			);
			$base = 'https://www.youtube-nocookie.com/embed/' . $stream['id'];
			if ( '' !== $stream['list'] ) {
				// The form of the embedded player that reports the playlist (#728).
				$base             = 'https://www.youtube-nocookie.com/embed';
				$args['listType'] = 'playlist';
				$args['list']     = $stream['list'];
			} elseif ( '' !== $stream['hash'] ) {
				// A channel's live stream, by the channel's id.
				$base            = 'https://www.youtube-nocookie.com/embed/live_stream';
				$args['channel'] = $stream['hash'];
			}
			return add_query_arg( $args, $base );
		}
		if ( self::VIMEO === $stream['provider'] ) {
			$args = array(
				'autoplay'    => '1',
				'muted'       => '1',
				'controls'    => '0',
				'playsinline' => '1',
				'dnt'         => '1',
			);
			if ( $stream['live'] ) {
				return add_query_arg( $args, 'https://vimeo.com/event/' . $stream['id'] . '/embed' );
			}
			if ( '' !== $stream['hash'] ) {
				$args['h'] = $stream['hash'];
			}
			return add_query_arg( $args, 'https://player.vimeo.com/video/' . $stream['id'] );
		}
		return $stream['url'];
	}

	/**
	 * The check of an online video's address on save: it is a stream the
	 * panel can play, an HLS stream comes over HTTPS when the site does, and
	 * one on the open internet answers with a playlist the panel may read.
	 *
	 * @param string $url     The address.
	 * @param bool   $changed Whether it changed, which is when an HLS stream is reached.
	 * @return WP_Error|null Null when it plays.
	 */
	public static function check( string $url, bool $changed ): ?WP_Error {
		$stream = self::parse( $url );
		if ( null === $stream && self::mix( $url ) ) {
			return self::refuse( __( 'This is a YouTube Mix, which YouTube makes for each viewer and which never ends, so a panel cannot play it. Paste a playlist (an address with list=PL…) or a video.', 'waitcast' ) );
		}
		if ( null === $stream ) {
			return self::refuse( __( 'Paste the address of a YouTube or Vimeo video, or of an HLS stream (an address ending in .m3u8).', 'waitcast' ) );
		}
		if ( self::HLS !== $stream['provider'] ) {
			return null;
		}
		if ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return self::refuse( __( 'The panels open the site over HTTPS, so the browser blocks a stream over HTTP: give the stream an HTTPS address.', 'waitcast' ) );
		}
		if ( ! $changed || self::local( $url ) ) {
			return null;
		}
		return self::reach( $url );
	}

	/**
	 * What an address is, for the editor's check when it is pasted (#728):
	 * the save's own answer, without reaching an HLS stream, and for YouTube
	 * the player the editor loads to ask whether it plays.
	 *
	 * @param string $url The address.
	 * @return array<string, mixed>
	 * @phpstan-return Check
	 */
	public static function probe( string $url ): array {
		$refused = self::check( $url, false );
		$stream  = null === $refused ? self::parse( $url ) : null;
		return array(
			'ok'       => null !== $stream,
			'message'  => null === $refused ? '' : $refused->get_error_message(),
			'provider' => null === $stream ? '' : $stream['provider'],
			'player'   => null !== $stream && self::YOUTUBE === $stream['provider'] ? self::player( $stream ) : '',
			'playlist' => null !== $stream && '' !== $stream['list'],
			'live'     => null !== $stream && $stream['live'],
		);
	}

	/**
	 * Whether an address is a YouTube playlist a panel plays (#728), which
	 * may play one video a turn (#732).
	 *
	 * @param string $url An address.
	 */
	public static function playlist( string $url ): bool {
		$stream = self::parse( $url );
		return null !== $stream && '' !== $stream['list'];
	}

	/**
	 * Whether an address is a YouTube Mix: a list YouTube makes for each
	 * viewer, which has no end and no size a panel can read.
	 *
	 * @param string $url An address.
	 */
	public static function mix( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $host, self::YOUTUBE_HOSTS, true ) ) {
			return false;
		}
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return is_string( $query['list'] ?? null ) && str_starts_with( $query['list'], 'RD' );
	}

	/**
	 * Whether an address is on a local network: a private or reserved IP
	 * address, or a name only a local network knows. Such a stream is
	 * reached by the panel, never by the site.
	 *
	 * @param string $url An address.
	 */
	public static function local( string $url ): bool {
		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host ) {
			return false;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		// A name without a dot, such as localhost, is a local one.
		if ( ! str_contains( $host, '.' ) ) {
			return true;
		}
		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A panel's entry for an online video, or null when its address is no
	 * longer one.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $window The entry's dates and times.
	 * @phpstan-param Item $item
	 * @phpstan-param Window $window
	 * @return array<string, mixed>|null
	 * @phpstan-return Entry|null
	 */
	public static function entry( array $item, array $window ): ?array {
		$stream = self::parse( $item['url'] );
		if ( null === $stream ) {
			return null;
		}
		$url = self::player( $stream );
		return array(
			'id'      => $item['id'],
			'kind'    => $item['kind'],
			'url'     => $url,
			'title'   => '',
			'bytes'   => 0,
			'version' => substr( md5( $url . '|' . $item['stream_end'] . '|' . $item['stream_turn'] ), 0, 12 ),
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
			// Its sound plays, and the music waits for it, as a video's (#188).
			'sound'   => 1 === (int) $item['video_sound'],
			'stream'  => array(
				'provider' => $stream['provider'],
				'ends'     => $item['stream_end'],
				'live'     => $stream['live'],
				'playlist' => '' !== $stream['list'],
				// What a playlist plays each turn (#732); a video has no turns.
				'turn'     => '' !== $stream['list'] ? $item['stream_turn'] : '',
			),
		) + $window;
	}

	/**
	 * A YouTube address by its path: a video, a short, a live video, an
	 * embedded player, a channel's live stream, or a playlist (#728) — the
	 * playlist's page, its embedded player, or a video of it, which plays
	 * the playlist. A video in a Mix is the video alone.
	 *
	 * @param array<int, string>       $segments The path's segments.
	 * @phpstan-param list<string> $segments
	 * @param array<int|string, mixed> $query    The query's arguments.
	 * @return Stream|null
	 */
	private static function youtubePath( array $segments, array $query ): ?array {
		$first = $segments[0] ?? '';
		$list  = is_string( $query['list'] ?? null ) && 1 === preg_match( self::YOUTUBE_LIST, $query['list'] ) ? $query['list'] : '';
		$whole = array( array( 'playlist' ), array( 'embed', 'videoseries' ), array( 'embed' ) );
		if ( '' !== $list && ( in_array( $segments, $whole, true ) || ( 'watch' === $first && 1 === count( $segments ) ) ) ) {
			return self::stream( self::YOUTUBE, '', '', false, '', $list );
		}
		if ( 'watch' === $first && 1 === count( $segments ) ) {
			return self::youtube( is_string( $query['v'] ?? null ) ? $query['v'] : '' );
		}
		if ( in_array( $first, array( 'shorts', 'live', 'embed' ), true ) && 2 === count( $segments ) ) {
			return self::youtube( $segments[1] );
		}
		if ( 'channel' === $first && 3 === count( $segments ) && 'live' === $segments[2] && 1 === preg_match( '/^UC[A-Za-z0-9_-]{22}$/', $segments[1] ) ) {
			return self::stream( self::YOUTUBE, '', $segments[1], true, '' );
		}
		return null;
	}

	/**
	 * A YouTube video by its id.
	 *
	 * @param string $id The id.
	 * @return Stream|null
	 */
	private static function youtube( string $id ): ?array {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) ? self::stream( self::YOUTUBE, $id, '', false, '' ) : null;
	}

	/**
	 * A Vimeo address by its path: a video, an unlisted video with its key,
	 * the player, or a live event.
	 *
	 * @param string                   $host     The host.
	 * @param array<int, string>       $segments The path's segments.
	 * @phpstan-param list<string> $segments
	 * @param array<int|string, mixed> $query    The query's arguments.
	 * @return Stream|null
	 */
	private static function vimeoPath( string $host, array $segments, array $query ): ?array {
		if ( 'player.vimeo.com' === $host ) {
			if ( 2 !== count( $segments ) || 'video' !== $segments[0] ) {
				return null;
			}
			$segments = array( $segments[1], is_string( $query['h'] ?? null ) ? $query['h'] : '' );
		}
		if ( 'event' === ( $segments[0] ?? '' ) ) {
			return 2 === count( $segments ) && ctype_digit( $segments[1] ) ? self::stream( self::VIMEO, $segments[1], '', true, '' ) : null;
		}
		$id   = $segments[0] ?? '';
		$hash = $segments[1] ?? '';
		if ( ! ctype_digit( $id ) || count( array_filter( $segments, static fn( string $part ): bool => '' !== $part ) ) > 2 || ( '' !== $hash && 1 !== preg_match( '/^[a-f0-9]{6,20}$/', $hash ) ) ) {
			return null;
		}
		return self::stream( self::VIMEO, $id, $hash, false, '' );
	}

	/**
	 * A parsed stream.
	 *
	 * @param string $provider The provider.
	 * @param string $id       The video's id.
	 * @param string $hash     An unlisted Vimeo video's key, or a YouTube channel's id.
	 * @param bool   $live     Whether it is live, with no end of its own.
	 * @param string $url      An HLS playlist's address.
	 * @param string $playlist A YouTube playlist's id.
	 * @return Stream
	 */
	private static function stream( string $provider, string $id, string $hash, bool $live, string $url, string $playlist = '' ): array {
		return array(
			'provider' => $provider,
			'id'       => $id,
			'hash'     => $hash,
			'live'     => $live,
			'url'      => $url,
			'list'     => $playlist,
		);
	}

	/**
	 * The site's origin, which YouTube's player answers `postMessage` to.
	 */
	private static function origin(): string {
		$parts = wp_parse_url( home_url() );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . $port;
	}

	/**
	 * Ask an HLS stream on the open internet for its playlist, as a panel
	 * of this site would: it answers, it is a playlist, and it lets this
	 * site read it.
	 *
	 * @param string $url The playlist's address.
	 * @return WP_Error|null Null when it does.
	 */
	private static function reach( string $url ): ?WP_Error {
		$origin   = self::origin();
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::CHECK_TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::CHECK_BYTES,
				'headers'             => array( 'Origin' => $origin ),
			)
		);
		if ( $response instanceof WP_Error ) {
			/* translators: %s: why the request failed, as WordPress says it. */
			return self::refuse( sprintf( __( 'The site could not reach the stream (%s). Check the address and that the stream is on. A stream on the school\'s network is saved without this check when its address is a local IP address (such as 192.168.0.10).', 'waitcast' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: an HTTP status code, such as 404. */
			return self::refuse( sprintf( __( 'The stream answered with the error %d. Check the address.', 'waitcast' ), $code ) );
		}
		$body = ltrim( (string) wp_remote_retrieve_body( $response ), "\xEF\xBB\xBF \t\r\n" );
		if ( ! str_starts_with( $body, '#EXTM3U' ) ) {
			return self::refuse( __( 'This address does not answer with an HLS playlist. Check the address of the stream (an address ending in .m3u8).', 'waitcast' ) );
		}
		$allowed = wp_remote_retrieve_header( $response, 'access-control-allow-origin' );
		$allowed = trim( is_array( $allowed ) ? (string) reset( $allowed ) : $allowed );
		if ( '*' !== $allowed && strtolower( rtrim( $allowed, '/' ) ) !== strtolower( $origin ) ) {
			/* translators: %s: this site's address, such as https://example.org. */
			return self::refuse( sprintf( __( 'The stream does not let other sites play it: its server must send the header Access-Control-Allow-Origin with * or %s.', 'waitcast' ), $origin ) );
		}
		return null;
	}

	/**
	 * A refusal of the address, with what to do.
	 *
	 * @param string $message What is wrong and what to do.
	 */
	private static function refuse( string $message ): WP_Error {
		return new WP_Error(
			'waitcast_invalid',
			$message,
			array(
				'status' => 400,
				'column' => 'url',
			)
		);
	}

	/**
	 * Where a panel loads hls.js from.
	 *
	 * @return string The address.
	 */
	public static function hlsUrl(): string {
		return Plugin::url() . 'libs/js/hls-light-' . self::HLS_VERSION . '.min.js';
	}
}
