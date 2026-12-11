<?php
/**
 * The session an operator works the console in.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use WaitCast\Model\LocationDay;
use WP_Session_Tokens;

/**
 * Choosing a desk marks the operator's session with the day and makes it
 * last until the end of that day in the site's timezone (#24), the desk's
 * location's working day, which ends at its turnover (#348), so a shift is
 * not cut short by the length of the sign-in, and End shift is what ends it.
 *
 * A session the installed app opened (Site PWA marks it) is left to the
 * app's own rule: the app holds more than the console, so choosing a desk
 * neither marks it nor moves its end, and End shift does not sign it out.
 *
 * The mark lives in the session's stored information, so every request made
 * with that cookie is known to be a console session of today. Security
 * plugins that sign every user out a fixed time after login are answered for
 * such a session through their own filter, which makes them skip the check
 * for that request; any other session keeps the plugin's value. The session
 * keeps its token, so the REST nonce printed on the page stays valid.
 */
final class Session {

	/**
	 * The key the mark takes in a session's stored information; its value is
	 * the working day of the desk's location, `Y-m-d`.
	 */
	public const MARK = 'waitcast_console';

	/**
	 * The key that keeps the location of the chosen desk beside the mark
	 * (#348), whose working day the mark is; absent, the calendar date.
	 */
	public const LOCATION = 'waitcast_console_location';

	/**
	 * Filters whose empty answer makes a plugin skip its forced sign-out.
	 *
	 * All-In-One Security reads its last-login time through
	 * `aios_get_last_login_time` and returns before signing anyone out when
	 * the value is empty (AIOS 5.5.1, `AIOWPSecurity_User_Login::
	 * aios_force_logout_action_handler()`); Site PWA answers it the same way
	 * for its own sessions.
	 */
	public const FORCED_LOGOUT = array( 'aios_get_last_login_time' );

	/**
	 * The key Site PWA puts in the stored information of a session the app
	 * opened (`SitePwa\App\Sessions::MARK`), read by name so WaitCast never
	 * needs the plugin.
	 */
	public const APP_MARK = 'site_pwa';

	/**
	 * Priority of the answers: last, so another filter cannot put the value
	 * back.
	 */
	public const PRIORITY = PHP_INT_MAX;

	/**
	 * Hook the answers to the forced sign-outs.
	 */
	public static function register(): void {
		foreach ( self::FORCED_LOGOUT as $filter ) {
			add_filter( $filter, array( self::class, 'skip' ), self::PRIORITY );
		}
	}

	/**
	 * Mark the current session as the console's for the moment's day, and
	 * make it and its cookie last until the end of that day. A session the
	 * app opened is left as it is.
	 *
	 * @param int $user     The operator, who must be the current user.
	 * @param int $now      The moment.
	 * @param int $location The chosen desk's location, 0 for the calendar date.
	 * @return bool Whether there was a session to mark.
	 */
	public static function keep( int $user, int $now, int $location = 0 ): bool {
		$token = get_current_user_id() === $user ? wp_get_session_token() : '';
		if ( '' === $token ) {
			return false;
		}
		$manager = WP_Session_Tokens::get_instance( $user );
		$session = $manager->get( $token );
		if ( ! is_array( $session ) || ! empty( $session[ self::APP_MARK ] ) ) {
			return false;
		}
		$end                       = self::dayEnd( $now, $location );
		$session[ self::MARK ]     = LocationDay::day( $location, $now );
		$session[ self::LOCATION ] = $location;
		$session['expiration']     = $end;
		$manager->update( $token, $session );

		$length = static fn(): int => max( 1, $end - time() );
		add_filter( 'auth_cookie_expiration', $length, self::PRIORITY );
		wp_set_auth_cookie( $user, true, is_ssl(), $token );
		remove_filter( 'auth_cookie_expiration', $length, self::PRIORITY );
		return true;
	}

	/**
	 * Whether the current request carries a session the installed app opened.
	 */
	public static function fromApp(): bool {
		$session = self::current();
		return null !== $session && ! empty( $session[ self::APP_MARK ] );
	}

	/**
	 * When the current session ends, if it is a console session of the
	 * moment's day.
	 *
	 * @param int $now The moment.
	 * @return int|null Unix UTC seconds, or null.
	 */
	public static function until( int $now ): ?int {
		$session = self::current();
		if ( null === $session || ( $session[ self::MARK ] ?? '' ) !== LocationDay::day( (int) ( $session[ self::LOCATION ] ?? 0 ), $now ) ) {
			return null;
		}
		return isset( $session['expiration'] ) ? (int) $session['expiration'] : null;
	}

	/**
	 * A forced sign-out's filter: empty for a console session of today, so
	 * the plugin skips its check; the plugin's own value otherwise.
	 *
	 * @param mixed $value What the plugin read.
	 * @return mixed
	 */
	public static function skip( $value ) {
		return null === self::until( time() ) ? $value : '';
	}

	/**
	 * The last second of a location's working day at a moment
	 * ({@see LocationDay}, #348); with no location, of the moment's date in
	 * the site's timezone.
	 *
	 * @param int $now      The moment.
	 * @param int $location Location id, 0 for midnight.
	 */
	public static function dayEnd( int $now, int $location = 0 ): int {
		return LocationDay::end( $location, LocationDay::day( $location, $now ) );
	}

	/**
	 * The current request's stored session.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function current(): ?array {
		$user  = get_current_user_id();
		$token = $user > 0 ? wp_get_session_token() : '';
		if ( '' === $token ) {
			return null;
		}
		$session = WP_Session_Tokens::get_instance( $user )->get( $token );
		return is_array( $session ) ? $session : null;
	}
}
