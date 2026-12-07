<?php
/**
 * The place search behind a location's Weather card.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Admin\LocationsPage;
use WaitCast\Panel\Weather;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET waitcast/v1/weather/places?name=` (#225): Open-Meteo's places whose
 * name matches, each with its label and coordinates, for whoever manages
 * locations. It goes through the site so the browser of the admin talks to
 * WordPress only, and the language is the screen's.
 */
final class WeatherController {

	public const ROUTE = '/weather/places';

	public const NAMESPACE = DevicesController::NAMESPACE;

	/**
	 * Characters a search may hold.
	 */
	public const NAME_MAX = 100;

	/**
	 * Add the route. Default priority: nothing else registers on it.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * The route.
	 */
	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'places' ),
				'permission_callback' => static fn(): bool => current_user_can( LocationsPage::CAPABILITY ),
				'args'                => array(
					'name' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && '' !== trim( $value ) && mb_strlen( $value ) <= self::NAME_MAX,
					),
				),
			)
		);
	}

	/**
	 * The places, or 502 when the search did not answer.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function places( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$language = substr( (string) preg_replace( '/[^a-z]/', '', strtolower( get_user_locale() ) ), 0, 2 );
		$places   = Weather::places( trim( (string) $request->get_param( 'name' ) ), '' === $language ? 'en' : $language );
		if ( null === $places ) {
			return new WP_Error( 'waitcast_weather_unavailable', __( 'The place search did not answer.', 'waitcast' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response( array( 'places' => $places ), 200, array( 'Cache-Control' => 'no-store' ) );
	}
}
