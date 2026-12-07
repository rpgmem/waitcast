<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\OverviewPage;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Transport;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Devices talk to the site over HTTPS only (#219). The suite's bootstrap
 * turns the requirement off, as a local site would; these tests take that
 * off again.
 *
 * @covers \WaitCast\Devices\Transport
 * @covers \WaitCast\Rest\DevicesController
 */
final class TransportTest extends WP_UnitTestCase {

	private int $location;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		remove_filter( Transport::FILTER, '__return_false' );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location         = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->admin            = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	public function tear_down(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTPS'] );
		parent::tear_down();
	}

	/**
	 * Dispatch a device request.
	 *
	 * @param string               $method  Method.
	 * @param string               $route   Route under the namespace.
	 * @param array<string, mixed> $params  Body parameters.
	 * @param array<string, mixed> $headers Headers.
	 */
	private function call( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_headers( $headers );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A pairing code for a panel, created by the administrator.
	 */
	private function code(): string {
		wp_set_current_user( $this->admin );
		$response = $this->call(
			'POST',
			'/pairings',
			array(
				'kind'        => Devices::KIND_PANEL,
				'location_id' => $this->location,
				'label'       => 'Hall',
			)
		);
		wp_set_current_user( 0 );
		self::assertSame( 201, $response->get_status() );
		return (string) $response->get_data()['code'];
	}

	/**
	 * A screen's output.
	 *
	 * @param callable $render The screen's render().
	 */
	private function screen( callable $render ): string {
		wp_set_current_user( $this->admin );
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	public function test_a_request_is_secure_over_https_or_when_the_site_s_address_is_https(): void {
		self::assertFalse( Transport::secure() );
		self::assertInstanceOf( \WP_Error::class, Transport::refusal() );

		$_SERVER['HTTPS'] = 'on';
		self::assertTrue( Transport::secure() );
		self::assertNull( Transport::refusal() );

		unset( $_SERVER['HTTPS'] );
		update_option( 'home', 'HTTPS://example.org' );
		self::assertTrue( Transport::secure(), 'Behind a proxy that ends TLS, PHP sees HTTP while visitors use HTTPS.' );
	}

	public function test_the_filter_turns_the_requirement_off(): void {
		self::assertTrue( Transport::required(), 'The test site is not a local environment.' );
		add_filter( Transport::FILTER, '__return_false' );
		self::assertFalse( Transport::required() );
		self::assertNull( Transport::refusal() );
	}

	public function test_pairing_over_http_is_refused_without_spending_the_code(): void {
		$code    = $this->code();
		$refused = $this->call( 'POST', '/devices/pair', array( 'code' => $code ) );
		self::assertSame( 426, $refused->get_status() );
		self::assertSame( 'waitcast_device_insecure', $refused->get_data()['code'] );

		$_SERVER['HTTPS'] = 'on';
		self::assertSame( 201, $this->call( 'POST', '/devices/pair', array( 'code' => $code ) )->get_status(), 'The refused claim left the code unspent.' );
	}

	public function test_a_paired_device_is_refused_over_http_and_back_once_https_returns(): void {
		$_SERVER['HTTPS'] = 'on';
		$token            = (string) $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) )->get_data()['token'];
		$headers          = array( DeviceAuth::HEADER => $token );
		self::assertSame( 200, $this->call( 'GET', '/devices/me', array(), $headers )->get_status() );

		unset( $_SERVER['HTTPS'] );
		foreach ( array( '/devices/me', '/panel' ) as $route ) {
			$refused = $this->call( 'GET', $route, array(), $headers );
			self::assertSame( 426, $refused->get_status(), $route );
			self::assertSame( 'waitcast_device_insecure', $refused->get_data()['code'], $route );
		}
		$health = $this->call( 'POST', '/devices/health', array(), $headers );
		self::assertSame( 426, $health->get_status() );

		$_SERVER['HTTPS'] = 'on';
		self::assertSame( 200, $this->call( 'GET', '/panel', array(), $headers )->get_status(), 'The token was kept: a 426 never revokes.' );
	}

	public function test_devices_and_overview_warn_while_the_site_is_not_secure(): void {
		foreach ( array( array( DevicesPage::class, 'render' ), array( OverviewPage::class, 'render' ) ) as $render ) {
			self::assertStringContainsString( 'so panels and issuers are refused', $this->screen( $render ) );
		}

		add_filter( Transport::FILTER, '__return_false' );
		self::assertStringContainsString( 'the requirement is turned off', $this->screen( array( DevicesPage::class, 'render' ) ) );

		$_SERVER['HTTPS'] = 'on';
		$html             = $this->screen( array( DevicesPage::class, 'render' ) );
		self::assertStringNotContainsString( 'does not use HTTPS', $html );
	}
}
