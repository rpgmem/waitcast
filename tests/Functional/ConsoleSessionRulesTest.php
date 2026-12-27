<?php
/**
 * The console session at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Session;
use WaitCast\Database\Schema;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * What the console session (#965) answers at its edges: with no location,
 * the calendar date and its midnight, even while a location turns over
 * later; a session the app opened left alone; a plain session not taken
 * for the app's; a cookie that lasts at least a second when the day has
 * already ended; and the mark read by the location it names.
 *
 * @covers \WaitCast\Console\Session
 */
final class ConsoleSessionRulesTest extends WP_UnitTestCase {

	/**
	 * 2036-12-07 02:00 UTC: before location 1's turnover at 04:00, so its
	 * day is still the 6th; and far enough ahead that a session expiring
	 * after it is still alive.
	 */
	private const NOW = 2112228000;

	/**
	 * A moment whose day has long ended.
	 */
	private const PAST = 1796608800;

	private int $operator;
	private string $token = '';

	/**
	 * The expirations WordPress would have sent.
	 *
	 * @var list<int>
	 */
	private array $expirations = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'UTC' );
		$wpdb->replace(
			Schema::table( Schema::LOCATIONS ),
			array(
				'id'           => 1,
				'name'         => 'Night shift',
				'day_turnover' => '04:00:00',
			)
		);
		wp_cache_flush();
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		add_filter(
			'send_auth_cookies',
			function ( $send, $expire = 0, $expiration = 0 ): bool {
				unset( $send, $expire );
				$this->expirations[] = (int) $expiration;
				return false;
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		remove_all_filters( 'send_auth_cookies' );
		parent::tear_down();
	}

	/**
	 * Sign the operator in, with stored information.
	 *
	 * @param array<string, mixed> $info What the session holds besides its expiration.
	 */
	private function signIn( array $info = array() ): void {
		wp_set_current_user( $this->operator );
		$manager     = WP_Session_Tokens::get_instance( $this->operator );
		$this->token = $manager->create( time() + HOUR_IN_SECONDS );
		if ( array() !== $info ) {
			$manager->update( $this->token, $info + (array) $manager->get( $this->token ) );
		}
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->operator, time() + HOUR_IN_SECONDS, 'logged_in', $this->token );
	}

	/**
	 * The operator's stored session.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		return (array) WP_Session_Tokens::get_instance( $this->operator )->get( $this->token );
	}

	public function test_with_no_location_the_day_is_the_calendar_date(): void {
		self::assertSame( strtotime( '2036-12-07 23:59:59 UTC' ), Session::dayEnd( self::NOW ) );
		$this->signIn();
		self::assertTrue( Session::keep( $this->operator, self::NOW ) );
		self::assertSame( 0, $this->stored()[ Session::LOCATION ] );
		self::assertSame( '2036-12-07', $this->stored()[ Session::MARK ] );
	}

	public function test_a_session_the_app_opened_is_left_alone(): void {
		$this->signIn( array( Session::APP_MARK => true ) );
		self::assertFalse( Session::keep( $this->operator, self::NOW ) );
		self::assertArrayNotHasKey( Session::MARK, $this->stored() );
		self::assertTrue( Session::fromApp() );
	}

	public function test_a_plain_session_is_not_the_app_s(): void {
		$this->signIn();
		self::assertFalse( Session::fromApp() );
	}

	public function test_the_cookie_lasts_a_second_when_the_day_has_ended(): void {
		$this->signIn();
		for ( $try = 0; $try < 5; ++$try ) {
			$this->expirations = array();
			$before            = time();
			Session::keep( $this->operator, self::PAST );
			if ( time() === $before ) {
				break;
			}
		}
		self::assertSame( array( $before + 1 ), $this->expirations );
	}

	public function test_the_mark_is_read_by_the_location_it_names(): void {
		$this->signIn(
			array(
				Session::MARK     => '2036-12-07',
				'expiration'      => self::NOW + 100,
			)
		);
		self::assertSame( self::NOW + 100, Session::until( self::NOW ), 'A mark with no location is of the calendar date.' );

		$this->signIn(
			array(
				Session::MARK     => '2036-12-06',
				Session::LOCATION => 1,
				'expiration'      => self::NOW + 100,
			)
		);
		self::assertSame( self::NOW + 100, Session::until( self::NOW ), 'The mark is of location 1\'s day, still the 6th.' );
	}
}
