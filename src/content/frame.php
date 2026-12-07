<?php
/**
 * A panel framing a page of its own site.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Privacy\Encryption;

/**
 * Lets a panel frame a page of its own site when the site refuses framing
 * (#94).
 *
 * A security plugin's anti-clickjacking setting may send
 * `X-Frame-Options: DENY` or `frame-ancestors 'none'`, which also refuses the
 * site's own panel. The manifest therefore signs a same-site page address with
 * {@see self::PARAM}: a keyed hash of the path and the day, valid that day and
 * the next, so the manifest stays the same all day. A request carrying a valid
 * signature has its framing headers rewritten just before they leave:
 * `X-Frame-Options` goes, and `frame-ancestors` becomes `'self'`, so another
 * site still cannot frame the page.
 *
 * Only headers PHP sends can be rewritten. One the web server or a CDN adds
 * stays, and {@see self::refused()} is how the content screen finds out.
 */
final class Frame {

	/**
	 * The query argument that carries the signature.
	 */
	public const PARAM = 'waitcast_frame';

	/**
	 * The hash context, so a frame signature is never another hash's value.
	 */
	private const CONTEXT = 'frame';

	/**
	 * Read the signature on `init` at 0, before any other plugin's `init`
	 * callback can send a header, and register the header callback there. The
	 * callback is registered again on `template_redirect` at PHP_INT_MAX,
	 * because PHP keeps one callback per request and a plugin may have
	 * replaced ours in between.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'start' ), 0 );
	}

	/**
	 * Whether an address is on this site: http or https on the site's host.
	 *
	 * @param string $url The address.
	 */
	public static function sameSite( string $url ): bool {
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$home   = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && is_string( $home ) && is_string( $scheme ) && in_array( strtolower( $scheme ), array( 'http', 'https' ), true )
			&& strtolower( $host ) === strtolower( $home );
	}

	/**
	 * A same-site page address with the day's signature; any other address
	 * as it is.
	 *
	 * @param string $url The page's address.
	 * @param string $day The day, `Y-m-d`.
	 */
	public static function sign( string $url, string $day ): string {
		if ( ! self::sameSite( $url ) ) {
			return $url;
		}
		$path = self::path( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		return add_query_arg( self::PARAM, str_replace( '-', '', $day ) . '.' . self::mac( $path, $day ), $url );
	}

	/**
	 * Whether a signature is valid for a path today: made for today or for
	 * yesterday, so a panel that loaded the manifest before midnight keeps
	 * working until its next poll.
	 *
	 * @param string $value The argument's value.
	 * @param string $path  The requested path.
	 * @param string $today Today, `Y-m-d`.
	 */
	public static function valid( string $value, string $path, string $today ): bool {
		if ( 1 !== preg_match( '/^(\d{8})\.([0-9a-f]{32})$/', $value, $parts ) ) {
			return false;
		}
		$day       = substr( $parts[1], 0, 4 ) . '-' . substr( $parts[1], 4, 2 ) . '-' . substr( $parts[1], 6, 2 );
		$yesterday = gmdate( 'Y-m-d', (int) strtotime( $today . ' 00:00:00 UTC -1 day' ) );
		if ( $day !== $today && $day !== $yesterday ) {
			return false;
		}
		return hash_equals( self::mac( self::path( $path ), $day ), $parts[2] );
	}

	/**
	 * Read the request's signature and, when it holds, register the header
	 * rewrite. wp-admin, the login and REST are never touched.
	 */
	public static function start(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signature is the check; nothing is written.
		$value = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		if ( '' === $value || is_admin() || wp_doing_ajax() || self::isLogin() ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! self::valid( $value, $path, (string) wp_date( 'Y-m-d' ) ) ) {
			return;
		}
		self::watch();
		add_action( 'template_redirect', array( self::class, 'watch' ), PHP_INT_MAX );
	}

	/**
	 * Register the callback that rewrites the headers as they leave.
	 */
	public static function watch(): void {
		header_register_callback( array( self::class, 'apply' ) );
	}

	/**
	 * Rewrite the headers PHP is about to send.
	 */
	public static function apply(): void {
		$sent = headers_list();
		header_remove( 'X-Frame-Options' );
		header_remove( 'Content-Security-Policy' );
		foreach ( self::rewrite( $sent ) as $line ) {
			if ( 0 === stripos( $line, 'content-security-policy:' ) ) {
				header( $line, false );
			}
		}
	}

	/**
	 * The header lines with framing allowed to this site only: no
	 * `X-Frame-Options`, every `frame-ancestors` directive `'self'`, and one
	 * added when no policy names it.
	 *
	 * @param array<int, string> $lines Header lines, `Name: value`.
	 * @phpstan-param list<string> $lines
	 * @return list<string>
	 */
	public static function rewrite( array $lines ): array {
		$out   = array();
		$named = false;
		foreach ( $lines as $line ) {
			$colon = strpos( $line, ':' );
			$name  = strtolower( trim( false === $colon ? $line : substr( $line, 0, $colon ) ) );
			if ( 'x-frame-options' === $name ) {
				continue;
			}
			if ( 'content-security-policy' === $name && false !== $colon ) {
				$directives = array_filter( array_map( 'trim', explode( ';', substr( $line, $colon + 1 ) ) ), static fn( string $part ): bool => '' !== $part );
				foreach ( $directives as $index => $directive ) {
					if ( 1 === preg_match( '/^frame-ancestors(\s|$)/i', $directive ) ) {
						$directives[ $index ] = "frame-ancestors 'self'";
						$named                = true;
					}
				}
				$line = 'Content-Security-Policy: ' . implode( '; ', $directives );
			}
			$out[] = $line;
		}
		if ( ! $named ) {
			$out[] = "Content-Security-Policy: frame-ancestors 'self'";
		}
		return $out;
	}

	/**
	 * Whether a page's response refuses this site's frame.
	 *
	 * For a page of this site (`$same`), an `X-Frame-Options` other than
	 * SAMEORIGIN refuses, and so does a `frame-ancestors` without `'self'` or a
	 * wildcard. For a page of another site, any `X-Frame-Options` refuses,
	 * because SAMEORIGIN names that site, not this one; a `frame-ancestors`
	 * allows only with `*`, `https:` or this site's host as a source, since
	 * `'self'` there is the other site again.
	 *
	 * @param array<string, string|list<string>> $headers The response headers, by lower-case name.
	 * @param bool                               $same    Whether the page is on this site.
	 */
	public static function refuses( array $headers, bool $same = true ): bool {
		foreach ( (array) ( $headers['x-frame-options'] ?? array() ) as $value ) {
			if ( ! $same || 'sameorigin' !== strtolower( trim( (string) $value ) ) ) {
				return true;
			}
		}
		foreach ( (array) ( $headers['content-security-policy'] ?? array() ) as $policy ) {
			foreach ( explode( ';', (string) $policy ) as $directive ) {
				$directive = strtolower( trim( $directive ) );
				if ( 1 !== preg_match( '/^frame-ancestors(\s|$)/', $directive ) ) {
					continue;
				}
				if ( $same ? ( ! str_contains( $directive, "'self'" ) && ! str_contains( $directive, '*' ) ) : ! self::admits( $directive ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether another site's `frame-ancestors` directive names this site:
	 * `*`, `https:` (or `http:` on a site served over it), or a source whose
	 * host is this site's, a `*.` wildcard included.
	 *
	 * @param string $directive The directive, lower case.
	 */
	private static function admits( string $directive ): bool {
		$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$scheme = strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) );
		$tokens = preg_split( '/\s+/', $directive );
		foreach ( array_slice( false === $tokens ? array() : $tokens, 1 ) as $source ) {
			if ( '*' === $source || $scheme . ':' === $source || 'https:' === $source ) {
				return true;
			}
			$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $source );
			$host = (string) preg_replace( '#[:/].*$#', '', $host );
			if ( '' === $host || '' === $home ) {
				continue;
			}
			if ( $host === $home || ( str_starts_with( $host, '*.' ) && str_ends_with( $home, substr( $host, 1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the site still refuses to frame a same-site page for the panel,
	 * asked of the signed address through a loopback request. Null when the
	 * page is not on this site or the request failed: then nothing is known.
	 *
	 * @param string $url The page's address.
	 */
	public static function refused( string $url ): ?bool {
		if ( ! self::sameSite( $url ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			self::sign( $url, (string) wp_date( 'Y-m-d' ) ),
			array(
				'timeout'     => 5,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter for a request to this site.
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : (string) $value;
		}
		return self::refuses( $headers );
	}

	/**
	 * The signature's hash for a path and a day.
	 *
	 * @param string $path The path.
	 * @param string $day  The day, `Y-m-d`.
	 */
	private static function mac( string $path, string $day ): string {
		return substr( Encryption::hash( $day . '|' . $path, self::CONTEXT ), 0, 32 );
	}

	/**
	 * A path as signed: one leading slash, no trailing one, so `/a/` and
	 * `/a` sign the same.
	 *
	 * @param string $path The path.
	 */
	private static function path( string $path ): string {
		return '/' . trim( rawurldecode( $path ), '/' );
	}

	/**
	 * Whether the request is for the login screen.
	 */
	private static function isLogin(): bool {
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		return str_ends_with( $script, 'wp-login.php' ) || ( function_exists( 'is_login' ) && is_login() );
	}
}
