<?php
/**
 * The follow page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Follow;

use WaitCast\Format;
use WaitCast\Devices\Page as DevicePage;
use WaitCast\Push\TicketAlerts;
use WaitCast\Panel\Signal;
use WaitCast\Plugin;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WaitCast\Settings;
use WaitCast\Color;
use WaitCast\Fit;

/**
 * `/waitcast/follow/#<token>`: where a person follows their ticket in any
 * browser, no app or account needed (#38).
 *
 * The token travels in the fragment, which a browser never sends, so the
 * page is the same for everyone, holds no data and reaches no access log
 * with the token in it; `assets/js/follow.js` reads it and asks
 * `waitcast/v1/follow` with it in a header. Like the device page, it is a
 * document of its own without the theme, never cached, and it asks for Site
 * PWA's device library when there is one, for the vibration.
 */
final class Page {

	/**
	 * The query variable the rewrite rule sets.
	 */
	public const QUERY_VAR = 'waitcast_follow';

	/**
	 * The page's path under the site.
	 */
	public const PATH = 'waitcast/follow';

	/**
	 * Hook the rule on `init` at priority 9, just ahead of the device page's
	 * at 10, which flushes the rules when their revision moved (the revision
	 * covers this rule too); the query variable; and the render on
	 * `template_redirect` at priority 1, ahead of `redirect_canonical()`.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'rule' ), 9 );
		add_filter( 'query_vars', array( self::class, 'queryVars' ) );
		add_action( 'template_redirect', array( self::class, 'render' ), 1 );
	}

	/**
	 * Add the rewrite rule.
	 */
	public static function rule(): void {
		add_rewrite_rule( '^' . self::PATH . '/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );
	}

	/**
	 * Declare the query variable.
	 *
	 * @param array<int, string> $vars Public query variables.
	 * @return array<int, string>
	 */
	public static function queryVars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * The address that follows a ticket.
	 *
	 * @param string $token The ticket's follow token.
	 */
	public static function url( string $token ): string {
		return home_url( '/' . self::PATH . '/' ) . '#' . rawurlencode( $token );
	}

	/**
	 * Print the page and stop, when the request is for it.
	 */
	public static function render(): void {
		if ( ! self::requested() ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo self::document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes every value it prints.
		exit;
	}

	/**
	 * Whether the current request is for the page.
	 */
	public static function requested(): bool {
		return '1' === (string) get_query_var( self::QUERY_VAR );
	}

	/**
	 * The page's markup: the template with this page's assets.
	 */
	public static function document(): string {
		if ( DevicePage::sitePwa() ) {
			do_action( 'site_pwa_device' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which loads its device library.
		}
		// Site PWA's anonymous push channel (#746, Site PWA #375): it enqueues
		// its subscribing script only while the channel is open to everyone.
		do_action( 'site_pwa_push_subscriber' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Site PWA's action, which loads its push subscriber.
		wp_enqueue_style( 'waitcast-follow', Plugin::asset( 'css/follow.css' ), array(), Plugin::assetVersion( 'css/follow.css' ) );
		Signal::registerScript();
		Format::registerScript();
		Color::registerScript();
		Fit::registerScript();
		wp_enqueue_script( 'waitcast-follow', Plugin::asset( 'js/follow.js' ), array( Signal::SCRIPT, Format::SCRIPT, Color::SCRIPT, Fit::SCRIPT ), Plugin::assetVersion( 'js/follow.js' ), true );
		wp_localize_script(
			'waitcast-follow',
			'waitcastFollow',
			array(
				'rest'       => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/follow' ) ),
				'rating'     => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/follow/rating' ) ),
				'header'     => FollowController::HEADER,
				// The push alert (#746): its route, and whether Site PWA's
				// channel is open, so the page offers it only then.
				'alert'      => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/follow/alert' ) ),
				'push'       => wp_script_is( TicketAlerts::SCRIPT ) ? '1' : '',
				// The site's accent (#518), for a ticket whose service has no
				// colour and for the card of a link that no longer follows.
				'accent'     => Settings::followAccent(),
				'accent_ink' => Color::ink( Settings::followAccent() ),
			)
		);
		ob_start();
		require Plugin::dir() . 'templates/follow.php';
		return (string) ob_get_clean();
	}
}
