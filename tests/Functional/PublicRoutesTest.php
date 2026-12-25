<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Every public route authenticates inside its handler (#713).
 *
 * A device has no account, so the device routes, the follow page's and
 * pairing are registered with an open permission callback and decide inside
 * the handler: `DevicesController::device()` (the device's token), the
 * `X-WaitCast-Ticket` header, the pairing code. That holds only by
 * convention, so every handler WordPress registered under `waitcast/v1`
 * with an open permission callback is named here with how it
 * authenticates, both ways, and each is called with an anonymous, empty
 * request, which it must refuse with a 4xx error before doing anything.
 *
 * It sees presence, never truth: a handler that refuses an empty request
 * and lets a forged token through passes; the device and follow tests prove
 * the tokens.
 *
 * @coversNothing Its subject is every public route, not one class.
 */
final class PublicRoutesTest extends WP_UnitTestCase {

	/**
	 * Every public handler, `METHOD route`, with how it authenticates.
	 */
	private const PUBLIC = array(
		'POST /waitcast/v1/devices/pair'          => 'pairing code',
		'GET /waitcast/v1/devices/me'             => 'device token',
		'POST /waitcast/v1/devices/health'        => 'device token',
		'GET /waitcast/v1/panel'                  => 'device token',
		'GET /waitcast/v1/panel/content'          => 'device token',
		'GET /waitcast/v1/panel/media/{id}'       => 'device token',
		'GET /waitcast/v1/issuer'                 => 'device token',
		'POST /waitcast/v1/issuer/tickets'        => 'device token',
		'POST /waitcast/v1/issuer/access'         => 'device token',
		'POST /waitcast/v1/issuer/access/lookup'  => 'device token',
		'POST /waitcast/v1/issuer/printer/setup'  => 'device token',
		'POST /waitcast/v1/issuer/printer/test'   => 'device token',
		'POST /waitcast/v1/issuer/booking'        => 'device token',
		'POST /waitcast/v1/issuer/booking/ticket' => 'device token',
		'GET /waitcast/v1/issuer/book'            => 'device token',
		'POST /waitcast/v1/issuer/book'           => 'device token',
		'GET /waitcast/v1/issuer/book/days'       => 'device token',
		'GET /waitcast/v1/issuer/book/slots'      => 'device token',
		'GET /waitcast/v1/follow'                 => 'ticket header',
		'POST /waitcast/v1/follow/rating'         => 'ticket header',
		'POST /waitcast/v1/follow/alert'          => 'ticket header',
		'DELETE /waitcast/v1/follow/alert'        => 'ticket header',
	);

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
	}

	public function test_every_public_handler_is_named_with_how_it_authenticates(): void {
		$found = array_keys( $this->handlers() );
		sort( $found );
		$named = array_keys( self::PUBLIC );
		sort( $named );
		self::assertSame( $named, $found, 'A public route decides inside its handler: name it here with how it authenticates, or give it a permission callback. A name nothing matches is taken off.' );
	}

	public function test_every_public_handler_refuses_an_anonymous_request(): void {
		foreach ( $this->handlers() as $route => $handler ) {
			[ $method, $path ] = explode( ' ', $route, 2 );
			$request           = new WP_REST_Request( $method, $path );
			$answer            = call_user_func( $handler['callback'], $request );
			self::assertInstanceOf( WP_Error::class, $answer, "{$route} refuses an anonymous request." );
			$status = (int) ( $answer->get_error_data()['status'] ?? 0 );
			self::assertGreaterThanOrEqual( 400, $status, "{$route} refuses with a client error." );
			self::assertLessThan( 500, $status, "{$route} refuses with a client error." );
		}
	}

	public function test_a_second_count_from_the_source_agrees(): void {
		$open = 0;
		foreach ( glob( dirname( __DIR__, 2 ) . '/src/rest/*.php' ) ?: array() as $file ) {
			$open += preg_match_all( "/'permission_callback'\s*=>\s*'__return_true'/", (string) file_get_contents( $file ) );
		}
		self::assertGreaterThan( 0, $open, 'The source holds public routes.' );
		self::assertSame( $open, count( $this->handlers() ), 'The registered public handlers and the source agree.' );
	}

	/**
	 * Every handler under `waitcast/v1` with an open permission callback,
	 * keyed `METHOD route`, a parameter written `{id}`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function handlers(): array {
		$found = array();
		foreach ( rest_get_server()->get_routes() as $pattern => $handlers ) {
			if ( ! str_starts_with( $pattern, '/waitcast/v1' ) ) {
				continue;
			}
			$path = (string) preg_replace( '/\(\?P<\w+>[^)]*\)/', '{id}', $pattern );
			foreach ( $handlers as $handler ) {
				if ( '__return_true' !== ( $handler['permission_callback'] ?? null ) ) {
					continue;
				}
				foreach ( array_keys( array_filter( (array) $handler['methods'] ) ) as $method ) {
					$found[ $method . ' ' . $path ] = $handler;
				}
			}
		}
		return $found;
	}
}
