<?php
/**
 * The session an operator works the console in.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Console;

use DateTimeImmutable;
use WP_Session_Tokens;

/**
 * Choosing a desk marks the operator's session with the day and makes it
 * last until the end of that day in the site's timezone (#24), so a shift is
 * not cut short by the length of the sign-in, and End shift is what ends it.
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
	 * the day, `Y-m-d` in the site's timezone.
	 */
	public const MARK = 'waitcast_console';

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
	 * make it and its cookie last until the end of that day.
	 *
	 * @param int $user The operator, who must be the current user.
	 * @param int $now  The moment.
	 * @return bool Whether there was a session to mark.
	 */
	public static function keep( int $user, int $now ): bool {
		$token = get_current_user_id() === $user ? wp_get_session_token() : '';
		if ( '' === $token ) {
			return false;
		}
		$manager = WP_Session_Tokens::get_instance( $user );
		$session = $manager->get( $token );
		if ( ! is_array( $session ) ) {
			return false;
		}
		$end                   = self::dayEnd( $now );
		$session[ self::MARK ] = (string) wp_date( 'Y-m-d', $now );
		$session['expiration'] = $end;
		$manager->update( $token, $session );

		$length = static fn(): int => max( 1, $end - time() );
		add_filter( 'auth_cookie_expiration', $length, self::PRIORITY );
		wp_set_auth_cookie( $user, true, is_ssl(), $token );
		remove_filter( 'auth_cookie_expiration', $length, self::PRIORITY );
		return true;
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
		if ( null === $session || ( $session[ self::MARK ] ?? '' ) !== wp_date( 'Y-m-d', $now ) ) {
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
	 * The last second of the moment's day in the site's timezone.
	 *
	 * @param int $now The moment.
	 */
	public static function dayEnd( int $now ): int {
		return ( new DateTimeImmutable( (string) wp_date( 'Y-m-d', $now ) . ' 23:59:59', wp_timezone() ) )->getTimestamp();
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
