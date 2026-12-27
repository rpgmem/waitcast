<?php
/**
 * The place search route at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Rest\WeatherController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the place search (#878) relies on: its argument, a name measured
 * in characters up to its limit, the language taken from the user's
 * locale, and an answer no cache keeps.
 *
 * @covers \WaitCast\Rest\WeatherController
 */
final class WeatherControllerRulesTest extends WP_UnitTestCase {

	/**
	 * The language each search asked for.
	 *
	 * @var list<string>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$this->asked = array();
		add_filter(
			'pre_http_request',
			function ( $pre, array $args, string $url ): array {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$this->asked[] = (string) ( $query['language'] ?? '' );
				return array(
					'headers'  => array(),
					'body'     => '{"results":[]}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/**
	 * Search for a name.
	 */
	private static function search( string $name ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . WeatherController::NAMESPACE . WeatherController::ROUTE );
		$request->set_param( 'name', $name );
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_name_is_a_required_text(): void {
		$name = rest_get_server()->get_routes()[ '/' . WeatherController::NAMESPACE . WeatherController::ROUTE ][0]['args']['name'];
		self::assertSame( array( 'string', true ), array( $name['type'] ?? null, $name['required'] ?? false ) );
	}

	public function test_a_name_is_measured_in_characters_up_to_its_limit(): void {
		self::assertSame( 200, self::search( str_repeat( 'ç', WeatherController::NAME_MAX ) )->get_status() );
		self::assertSame( 400, self::search( str_repeat( 'a', WeatherController::NAME_MAX + 1 ) )->get_status() );
	}

	public function test_the_search_speaks_the_user_s_language_and_is_not_kept(): void {
		update_user_meta( get_current_user_id(), 'locale', 'Es_ES' );
		$answer = self::search( 'Lisboa' );
		self::assertSame( 'no-store', $answer->get_headers()['Cache-Control'] ?? '' );
		update_user_meta( get_current_user_id(), 'locale', '123' );
		self::search( 'Lisboa' );
		self::assertSame( array( 'es', 'en' ), $this->asked );
	}
}
