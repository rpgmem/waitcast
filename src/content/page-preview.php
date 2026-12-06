<?php
/**
 * What a panel shows of a page that refuses its frame.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Queue\DailyJob;
use WP_HTML_Tag_Processor;
use WP_Http;

/**
 * Whether a page item refuses to be framed, and the card a panel shows in its
 * place when it does (#52): the page's title, description, site name and
 * picture, read from its own `og:` and `<meta>` tags.
 *
 * A page is asked when it is saved and again by the daily job, never while a
 * panel polls. The answer lives in the non-autoloaded {@see self::OPTION},
 * keyed by item id; the picture is copied to this site's uploads
 * ({@see self::DIR}), resized, so a panel downloads and keeps it like any
 * other image and never reaches the other site. Every request goes through
 * `wp_safe_remote_get()`, which refuses local and private addresses, with a
 * size limit; a failed request keeps the last answer for the same address.
 *
 * @phpstan-type Image array{file: string, width: int, height: int, bytes: int}
 * @phpstan-type Preview array{url: string, refused: bool|null, title: string, description: string, site: string, image: Image|null, checked: int, embed: string}
 */
final class PagePreview {

	/**
	 * The option, item id => preview.
	 */
	public const OPTION = 'waitcast_page_previews';

	/**
	 * The folder under uploads that holds the pictures.
	 */
	public const DIR = 'waitcast/previews';

	/**
	 * The most of a page read for its tags, in bytes.
	 */
	public const PAGE_BYTES = 1048576;

	/**
	 * The largest picture copied, in bytes.
	 */
	public const IMAGE_BYTES = 5242880;

	/**
	 * The widest a copied picture is kept.
	 */
	public const IMAGE_WIDTH = 1280;

	/**
	 * The most of an embed's own answer read to learn its headers, in bytes.
	 */
	public const EMBED_BYTES = 65536;

	/**
	 * The arguments a video's embed address gets, so it starts on its own:
	 * muted, which browsers allow without a tap (YouTube reads `mute`,
	 * Vimeo `muted`).
	 */
	public const AUTOPLAY = array(
		'autoplay' => '1',
		'mute'     => '1',
		'muted'    => '1',
	);

	/**
	 * The pictures copied, by MIME type, with the extension they keep.
	 */
	private const IMAGE_TYPES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	);

	/**
	 * The longest title, description and site name kept, in characters.
	 */
	private const LENGTHS = array(
		'title'       => 200,
		'description' => 300,
		'site'        => 100,
	);

	/**
	 * Ask every page again once a day, after the daily job's own steps, which
	 * run at the default priority.
	 */
	public static function register(): void {
		add_action( DailyJob::HOOK, array( self::class, 'refreshAll' ), 20 );
	}

	/**
	 * A page item's preview, or null when it has none for that address.
	 *
	 * @param int    $id  The item.
	 * @param string $url The item's address.
	 * @return Preview|null
	 */
	public static function get( int $id, string $url ): ?array {
		$all = self::all();
		return isset( $all[ $id ] ) && $all[ $id ]['url'] === $url ? $all[ $id ] : null;
	}

	/**
	 * The preview of a page item, asked now when there is none for its
	 * address.
	 *
	 * @param int    $id  The item.
	 * @param string $url The item's address.
	 * @return Preview
	 */
	public static function ensure( int $id, string $url ): array {
		return self::get( $id, $url ) ?? self::refresh( $id, $url );
	}

	/**
	 * Ask a page again and store what it answers.
	 *
	 * @param int    $id  The item.
	 * @param string $url The item's address.
	 * @return Preview
	 */
	public static function refresh( int $id, string $url ): array {
		$all      = self::all();
		$stored   = $all[ $id ] ?? null;
		$previous = null !== $stored && $stored['url'] === $url ? $stored : null;
		$same     = Frame::sameSite( $url );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 3,
				'limit_response_size' => self::PAGE_BYTES,
				'user-agent'          => 'WaitCast/' . \WaitCast\Plugin::VERSION . '; ' . home_url( '/' ),
			)
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			// Nothing new is known: the last answer for this address stands.
			if ( null === $previous && null !== $stored && null !== $stored['image'] ) {
				self::deleteFile( $stored['image']['file'] );
			}
			return self::store( $id, $previous ?? self::blank( $url ) );
		}

		$headers = self::headers( $response );
		$refused = $same ? Frame::refused( $url ) : Frame::refuses( $headers, false );
		$html    = self::utf8( wp_remote_retrieve_body( $response ), $headers );
		$meta    = self::meta( $html, $url );
		$embed   = true === $refused && ! $same ? self::embed( $url, $html ) : '';
		$image   = '' === $meta['image'] ? null : self::image( $id, $meta['image'], null === $previous ? null : $previous['image'] );
		// The picture this item held before, for this address or an earlier one.
		if ( null !== $stored && null !== $stored['image'] && ( null === $image || $image['file'] !== $stored['image']['file'] ) ) {
			self::deleteFile( $stored['image']['file'] );
		}

		return self::store(
			$id,
			array(
				'url'         => $url,
				'refused'     => $refused,
				'title'       => $meta['title'],
				'description' => $meta['description'],
				'site'        => $meta['site'],
				'image'       => $image,
				'embed'       => $embed,
				'checked'     => time(),
			)
		);
	}

	/**
	 * The address of a page's embeddable version, or empty when it has none
	 * a panel can frame.
	 *
	 * @param string $url  The page's address.
	 * @param string $html The page, for the provider it declares.
	 */
	public static function embed( string $url, string $html ): string {
		$oembed   = _wp_oembed_get_object();
		$provider = $oembed->get_provider( $url, array( 'discover' => false ) );
		if ( ! is_string( $provider ) || '' === $provider ) {
			$provider = self::declared( $html, $url );
		}
		if ( '' === $provider ) {
			return '';
		}
		$data = $oembed->fetch(
			$provider,
			$url,
			array(
				'width'  => 1920,
				'height' => 1080,
			)
		);
		if ( ! is_object( $data ) || ! isset( $data->type, $data->html ) || ! in_array( $data->type, array( 'video', 'rich' ), true ) || ! is_string( $data->html ) ) {
			return '';
		}
		$src = self::frameSource( $data->html );
		if ( '' === $src ) {
			return '';
		}
		if ( 'video' === $data->type ) {
			$src = add_query_arg( self::AUTOPLAY, $src );
		}
		return self::framable( $src ) ? $src : '';
	}

	/**
	 * The oEmbed endpoint a page declares in its `<link rel="alternate">`,
	 * JSON first; empty when it declares none on http or https.
	 *
	 * @param string $html The page.
	 * @param string $url  The page's address, for a relative link.
	 */
	public static function declared( string $html, string $url ): string {
		$found = array();
		$tags  = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'link' ) ) ) {
			$rel  = $tags->get_attribute( 'rel' );
			$type = $tags->get_attribute( 'type' );
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $rel ) || ! is_string( $type ) || ! is_string( $href ) || 'alternate' !== strtolower( trim( $rel ) ) ) {
				continue;
			}
			$type = strtolower( trim( $type ) );
			if ( in_array( $type, array( 'application/json+oembed', 'text/xml+oembed', 'application/xml+oembed' ), true ) && ! isset( $found[ $type ] ) ) {
				$found[ $type ] = WP_Http::make_absolute_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ), $url );
			}
		}
		$endpoint = $found['application/json+oembed'] ?? reset( $found );
		return is_string( $endpoint ) && in_array( strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ? esc_url_raw( $endpoint ) : '';
	}

	/**
	 * The address of the one `<iframe>` in a provider's markup, https only;
	 * empty when there is none or more than one. Whatever else the markup
	 * holds (a quote, a script) is never kept.
	 *
	 * @param string $html The provider's markup.
	 */
	public static function frameSource( string $html ): string {
		$sources = array();
		$tags    = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'iframe' ) ) ) {
			$src       = $tags->get_attribute( 'src' );
			$sources[] = is_string( $src ) ? trim( $src ) : '';
		}
		if ( 1 !== count( $sources ) || 'https' !== strtolower( (string) wp_parse_url( $sources[0], PHP_URL_SCHEME ) ) ) {
			return '';
		}
		return esc_url_raw( $sources[0], array( 'https' ) );
	}

	/**
	 * Whether an embed's own answer lets this site frame it; a failed request
	 * says no, since a panel would show an empty frame.
	 *
	 * @param string $src The embed's address.
	 */
	private static function framable( string $src ): bool {
		$response = wp_safe_remote_get(
			$src,
			array(
				'timeout'             => 8,
				'redirection'         => 3,
				'limit_response_size' => self::EMBED_BYTES,
			)
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300 && ! Frame::refuses( self::headers( $response ), false );
	}

	/**
	 * Forget an item's preview and its picture.
	 *
	 * @param int $id The item.
	 */
	public static function forget( int $id ): void {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return;
		}
		if ( null !== $all[ $id ]['image'] ) {
			self::deleteFile( $all[ $id ]['image']['file'] );
		}
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Ask every page item again, and forget the previews of items that are
	 * gone or no longer pages.
	 */
	public static function refreshAll(): void {
		$pages = array();
		foreach ( ContentItems::where( array( 'kind' => ContentItems::KIND_PAGE ) ) as $item ) {
			if ( is_string( $item['url'] ) && '' !== $item['url'] ) {
				$pages[ (int) $item['id'] ] = $item['url'];
			}
		}
		foreach ( array_keys( self::all() ) as $id ) {
			if ( ! isset( $pages[ $id ] ) ) {
				self::forget( $id );
			}
		}
		foreach ( $pages as $id => $url ) {
			self::refresh( $id, $url );
		}
	}

	/**
	 * The address of a stored picture.
	 *
	 * @param string $file The picture's file name.
	 */
	public static function imageUrl( string $file ): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['baseurl'] ) . self::DIR . '/' . $file;
	}

	/**
	 * The folder of the pictures, with no trailing slash.
	 */
	public static function dir(): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['basedir'] ) . self::DIR;
	}

	/**
	 * The title, description, site name and picture address a page declares.
	 *
	 * The `og:` properties win, then the `twitter:` and plain `<meta>` names,
	 * then `<title>`. A relative picture address is read against the page's.
	 *
	 * @param string $html The page.
	 * @param string $url  The page's address.
	 * @return array{title: string, description: string, site: string, image: string}
	 */
	public static function meta( string $html, string $url ): array {
		$found = array();
		$tags  = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'meta' ) ) ) {
			$key     = $tags->get_attribute( 'property' );
			$key     = is_string( $key ) ? $key : $tags->get_attribute( 'name' );
			$content = $tags->get_attribute( 'content' );
			if ( is_string( $key ) && is_string( $content ) ) {
				$key = strtolower( trim( $key ) );
				if ( ! isset( $found[ $key ] ) ) {
					$found[ $key ] = $content;
				}
			}
		}
		$title = '';
		if ( 1 === preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $match ) ) {
			$title = $match[1];
		}
		$pick  = static function ( array $keys ) use ( $found ): string {
			foreach ( $keys as $key ) {
				if ( isset( $found[ $key ] ) && '' !== trim( $found[ $key ] ) ) {
					return $found[ $key ];
				}
			}
			return '';
		};
		$image = trim( $pick( array( 'og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src' ) ) );
		if ( '' !== $image ) {
			$image = WP_Http::make_absolute_url( $image, $url );
			$image = in_array( strtolower( (string) wp_parse_url( $image, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ? esc_url_raw( $image ) : '';
		}
		$title = '' !== trim( $pick( array( 'og:title', 'twitter:title' ) ) ) ? $pick( array( 'og:title', 'twitter:title' ) ) : $title;
		return array(
			'title'       => self::clip( $title, self::LENGTHS['title'] ),
			'description' => self::clip( $pick( array( 'og:description', 'twitter:description', 'description' ) ), self::LENGTHS['description'] ),
			'site'        => self::clip( $pick( array( 'og:site_name', 'application-name' ) ), self::LENGTHS['site'] ),
			'image'       => $image,
		);
	}

	/**
	 * Every stored preview, item id => preview; a malformed one is dropped.
	 *
	 * @return array<int, Preview>
	 */
	private static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id => $preview ) {
			if ( is_array( $preview ) && is_string( $preview['url'] ?? null ) ) {
				$image            = $preview['image'] ?? null;
				$out[ (int) $id ] = array(
					'url'         => $preview['url'],
					'refused'     => is_bool( $preview['refused'] ?? null ) ? $preview['refused'] : null,
					'title'       => (string) ( $preview['title'] ?? '' ),
					'description' => (string) ( $preview['description'] ?? '' ),
					'site'        => (string) ( $preview['site'] ?? '' ),
					'image'       => is_array( $image ) && is_string( $image['file'] ?? null ) ? array(
						'file'   => $image['file'],
						'width'  => (int) ( $image['width'] ?? 0 ),
						'height' => (int) ( $image['height'] ?? 0 ),
						'bytes'  => (int) ( $image['bytes'] ?? 0 ),
					) : null,
					'embed'       => is_string( $preview['embed'] ?? null ) ? $preview['embed'] : '',
					'checked'     => (int) ( $preview['checked'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Store one preview and return it.
	 *
	 * @param int                  $id      The item.
	 * @param array<string, mixed> $preview The preview.
	 * @phpstan-param Preview $preview
	 * @return Preview
	 */
	private static function store( int $id, array $preview ): array {
		$all        = self::all();
		$all[ $id ] = $preview;
		update_option( self::OPTION, $all, false );
		return $preview;
	}

	/**
	 * A preview that knows nothing yet.
	 *
	 * @param string $url The page's address.
	 * @return Preview
	 */
	private static function blank( string $url ): array {
		return array(
			'url'         => $url,
			'refused'     => null,
			'title'       => '',
			'description' => '',
			'site'        => '',
			'image'       => null,
			'embed'       => '',
			'checked'     => time(),
		);
	}

	/**
	 * The response's headers, by lower-case name.
	 *
	 * @param array<string, mixed> $response The response.
	 * @return array<string, string|list<string>>
	 */
	private static function headers( array $response ): array {
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : (string) $value;
		}
		return $headers;
	}

	/**
	 * The page as UTF-8, converted from the charset its header or its
	 * `<meta charset>` names.
	 *
	 * @param string                             $html    The page.
	 * @param array<string, string|list<string>> $headers The response headers.
	 */
	private static function utf8( string $html, array $headers ): string {
		$type    = $headers['content-type'] ?? '';
		$type    = is_array( $type ) ? (string) end( $type ) : $type;
		$charset = '';
		if ( 1 === preg_match( '/charset=["\']?([\w-]+)/i', $type, $match ) || 1 === preg_match( '/<meta[^>]+charset=["\']?([\w-]+)/i', substr( $html, 0, 4096 ), $match ) ) {
			$charset = strtoupper( $match[1] );
		}
		if ( '' !== $charset && 'UTF-8' !== $charset && function_exists( 'mb_convert_encoding' ) && in_array( $charset, array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
			$converted = mb_convert_encoding( $html, 'UTF-8', $charset );
			return is_string( $converted ) ? $converted : $html;
		}
		return $html;
	}

	/**
	 * Plain text cut to a length at a word, with an ellipsis when cut.
	 *
	 * @param string $text   The text.
	 * @param int    $length The most characters kept.
	 */
	private static function clip( string $text, int $length ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', Posts::plain( $text ) ) );
		$text = wp_check_invalid_utf8( $text, true );
		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $length - 1 );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false === $space || $space < $length / 2 ? $cut : mb_substr( $cut, 0, $space ), " \t,.;:-" ) . '…';
	}

	/**
	 * Copy a page's picture to this site, at most {@see self::IMAGE_WIDTH}
	 * wide. The file is named by the item and the picture's address, so the
	 * same picture is not copied twice.
	 *
	 * @param int                       $id       The item.
	 * @param string                    $url      The picture's address.
	 * @param array<string, mixed>|null $previous The item's picture now.
	 * @phpstan-param Image|null $previous
	 * @return Image|null
	 */
	private static function image( int $id, string $url, ?array $previous ): ?array {
		$stem = $id . '-' . substr( md5( $url ), 0, 12 );
		if ( null !== $previous && str_starts_with( $previous['file'], $stem . '.' ) && is_readable( self::dir() . '/' . $previous['file'] ) ) {
			return $previous;
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 3,
				'limit_response_size' => self::IMAGE_BYTES + 1,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body || strlen( $body ) > self::IMAGE_BYTES ) {
			return null;
		}
		$size = getimagesizefromstring( $body );
		$mime = false === $size ? '' : (string) $size['mime'];
		if ( ! isset( self::IMAGE_TYPES[ $mime ] ) ) {
			return null;
		}
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		$file = $stem . '.' . self::IMAGE_TYPES[ $mime ];
		$path = $dir . '/' . $file;
		if ( false === file_put_contents( $path, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a file of the plugin's own folder under uploads, written once.
			return null;
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			self::deleteFile( $file );
			return null;
		}
		$dimensions = $editor->get_size();
		if ( $dimensions['width'] > self::IMAGE_WIDTH ) {
			$editor->resize( self::IMAGE_WIDTH, null );
			$saved = $editor->save( $path );
			if ( is_wp_error( $saved ) ) {
				self::deleteFile( $file );
				return null;
			}
			$dimensions = $editor->get_size();
		}
		clearstatcache( true, $path );
		return array(
			'file'   => $file,
			'width'  => (int) $dimensions['width'],
			'height' => (int) $dimensions['height'],
			'bytes'  => (int) filesize( $path ),
		);
	}

	/**
	 * Delete a stored picture.
	 *
	 * @param string $file The picture's file name.
	 */
	private static function deleteFile( string $file ): void {
		$path = self::dir() . '/' . wp_basename( $file );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}
