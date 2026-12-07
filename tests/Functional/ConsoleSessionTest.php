<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Session;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * The console's session: the mark a desk choice puts on it, its end at the
 * close of the day, and the forced sign-outs it skips.
 *
 * @covers \WaitCast\Console\Session
 * @covers \WaitCast\Rest\ConsoleController
 */
final class ConsoleSessionTest extends WP_UnitTestCase {

	private int $operator;
	private int $desk;
	private string $token = '';

	/**
	 * What wp_set_auth_cookie() was asked to send, by the `send_auth_cookies` filter.
	 *
	 * @var list<array{expiration: int, user: int, token: string}>
	 */
	private array $cookies = array();

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$location       = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $location, 'label' => 'Desk 1' ) );
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->cookies  = array();
		add_filter( 'send_auth_cookies', array( $this, 'capture' ), 10, 6 );
	}

	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		remove_all_filters( 'send_auth_cookies' );
		remove_all_filters( 'aios_get_last_login_time' );
		parent::tear_down();
	}

	/**
	 * Keep what WordPress would send, and send nothing.
	 *
	 * @param bool   $send       Whether to send.
	 * @param int    $expire     The cookie's expiry.
	 * @param int    $expiration The hash's expiration.
	 * @param int    $user       The user.
	 * @param string $scheme     The scheme.
	 * @param string $token      The session token.
	 */
	public function capture( $send, $expire = 0, $expiration = 0, $user = 0, $scheme = '', $token = '' ): bool {
		unset( $send, $expire, $scheme );
		$this->cookies[] = array(
			'expiration' => (int) $expiration,
			'user'       => (int) $user,
			'token'      => (string) $token,
		);
		return false;
	}

	/**
	 * Sign the operator in with a session of an hour, as a browser would carry it.
	 */
	private function signIn( int $user ): void {
		wp_set_current_user( $user );
		$this->token                = WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $this->token );
	}

	/**
	 * The operator's stored session.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		return (array) WP_Session_Tokens::get_instance( $this->operator )->get( $this->token );
	}

	public function test_the_day_ends_at_its_last_second_in_the_site_timezone(): void {
		$end = Session::dayEnd( time() );
		self::assertSame( '23:59:59', wp_date( 'H:i:s', $end ) );
		self::assertSame( wp_date( 'Y-m-d' ), wp_date( 'Y-m-d', $end ) );
		self::assertSame( 86399, $end - Shift::dayStart( time() ) );
	}

	public function test_keeping_marks_the_session_and_moves_both_ends_to_the_end_of_the_day(): void {
		$this->signIn( $this->operator );
		$now = time();
		self::assertTrue( Session::keep( $this->operator, $now ) );

		$session = $this->stored();
		self::assertSame( wp_date( 'Y-m-d', $now ), $session[ Session::MARK ] );
		self::assertSame( Session::dayEnd( $now ), $session['expiration'] );
		self::assertSame( Session::dayEnd( $now ), Session::until( $now ) );

		self::assertNotEmpty( $this->cookies, 'The auth cookie is issued again.' );
		foreach ( $this->cookies as $cookie ) {
			self::assertSame( $this->token, $cookie['token'], 'The same token, so the REST nonce holds.' );
			self::assertSame( $this->operator, $cookie['user'] );
			self::assertEqualsWithDelta( Session::dayEnd( $now ), $cookie['expiration'], 2 );
		}
		self::assertFalse( has_filter( 'auth_cookie_expiration' ), 'The expiration filter does not outlive the call.' );
	}

	public function test_nothing_is_kept_without_a_session_or_for_another_user(): void {
		wp_set_current_user( $this->operator );
		self::assertFalse( Session::keep( $this->operator, time() ), 'No cookie, no session.' );

		$this->signIn( $this->operator );
		self::assertFalse( Session::keep( self::factory()->user->create(), time() ) );

		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->operator, time() + HOUR_IN_SECONDS, 'logged_in', 'fake-token-gone' );
		self::assertFalse( Session::keep( $this->operator, time() ), 'A token the store does not know.' );
		self::assertSame( array(), $this->cookies );
		self::assertNull( Session::until( time() ) );
	}

	public function test_a_console_session_of_today_skips_the_forced_logout_and_nothing_else_does(): void {
		Session::register();
		$last = '2026-12-06 08:00:00';
		self::assertSame( $last, apply_filters( 'aios_get_last_login_time', $last ), 'Signed out.' );

		$this->signIn( $this->operator );
		self::assertSame( $last, apply_filters( 'aios_get_last_login_time', $last ), 'Signed in, not marked.' );

		Session::keep( $this->operator, time() );
		self::assertSame( '', apply_filters( 'aios_get_last_login_time', $last ) );

		add_filter( 'aios_get_last_login_time', static fn() => $last, 99 );
		self::assertSame( '', apply_filters( 'aios_get_last_login_time', $last ), 'Answered last.' );

		$session                  = $this->stored();
		$session[ Session::MARK ] = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
		WP_Session_Tokens::get_instance( $this->operator )->update( $this->token, $session );
		self::assertSame( $last, apply_filters( 'aios_get_last_login_time', $last ), 'Yesterday\'s mark.' );
		self::assertNull( Session::until( time() ) );
	}

	public function test_choosing_a_desk_keeps_the_session_and_the_state_says_until_when(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$this->signIn( $this->operator );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/desk' );
		$request->set_param( 'desk', $this->desk );
		$data = rest_get_server()->dispatch( $request )->get_data();
		self::assertSame( Session::dayEnd( time() ), $data['session_until'] );
		self::assertSame( Session::dayEnd( time() ), $this->stored()['expiration'] );
	}

	public function test_a_session_the_app_opened_is_left_to_the_app(): void {
		$this->signIn( $this->operator );
		$manager = WP_Session_Tokens::get_instance( $this->operator );
		$session = $manager->get( $this->token );
		self::assertIsArray( $session );
		$expiration                  = $session['expiration'];
		$session[ Session::APP_MARK ] = true;
		$manager->update( $this->token, $session );

		self::assertTrue( Session::fromApp() );
		self::assertFalse( Session::keep( $this->operator, time() ) );
		self::assertArrayNotHasKey( Session::MARK, $this->stored(), 'Not a console session.' );
		self::assertSame( $expiration, $this->stored()['expiration'], 'The app\'s rule keeps its end.' );
		self::assertSame( array(), $this->cookies );
		self::assertNull( Session::until( time() ) );
	}

	public function test_a_desk_chosen_in_the_app_leaves_the_sign_in_alone(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$this->signIn( $this->operator );
		$expiration = $this->stored()['expiration'];
		$request    = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/desk' );
		$request->set_param( 'desk', $this->desk );
		$request->set_param( 'app', true );
		$response = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $response->get_status() );
		self::assertNull( $response->get_data()['session_until'] );
		self::assertSame( $expiration, $this->stored()['expiration'] );
		self::assertSame( array(), $this->cookies );
	}

	public function test_a_refused_desk_leaves_the_session_alone(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$other = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertIsArray( Shift::choose( $other, $this->desk, time() ) );

		$this->signIn( $this->operator );
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console/desk' );
		$request->set_param( 'desk', $this->desk );
		self::assertSame( 409, rest_get_server()->dispatch( $request )->get_status() );
		self::assertArrayNotHasKey( Session::MARK, $this->stored() );
		self::assertSame( array(), $this->cookies );
		self::assertNull( State::forUser( $this->operator, time() )['session_until'] );
	}

	public function test_the_hooks_are_registered(): void {
		Session::register();
		self::assertSame( Session::PRIORITY, has_filter( 'aios_get_last_login_time', array( Session::class, 'skip' ) ) );
	}
}
