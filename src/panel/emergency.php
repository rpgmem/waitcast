<?php
/**
 * The emergency notice on panels.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * An urgent notice that takes the whole screen of every panel of a location,
 * or of every location, for a set time (#215), at one of the levels of the
 * Civil Defence colour scale (#217): green, yellow, orange, red or purple.
 * The level sets its colours, its name and its alert tone on the panel, how
 * often the tone plays again, whether the panel speaks it and whether calls
 * go quiet ({@see levels()}); the
 * media and the music pause at every level. A notice stored before levels
 * existed reads as red, which is how it behaved.
 *
 * Notices live in the `waitcast_panel_emergency` option, not autoloaded,
 * scope => notice, where the scope is a location's id or {@see EVERYWHERE};
 * an expired one is dropped on the next write. Kept by location rather than
 * by panel, so a panel paired while it lasts shows it too. A panel reads the
 * newest live notice of its location and of every location. Sending needs
 * {@see Roles::SEND_EMERGENCY}, checked inside {@see send()} whoever calls.
 *
 * The text follows a panel message's rules ({@see Messages::plain()}): plain,
 * short, never a name, because a panel is a public screen.
 *
 * @phpstan-type Notice array{id: string, level: string, title: string, body: string, until: int, sent_at: int, sent_by: int}
 * @phpstan-type NoticeView array{id: string, level: string, label: string, repeat: bool, every: int, speak: bool, quiet: bool, title: string, body: string, seconds: int}
 * @phpstan-type Level array{label: string, meaning: string, repeat: bool, every: int, speak: bool, quiet: bool}
 */
final class Emergency {

	public const OPTION = 'waitcast_panel_emergency';

	/**
	 * The scope of a notice to every location.
	 */
	public const EVERYWHERE = 0;

	/**
	 * The level a notice stored without one reads as.
	 */
	public const DEFAULT_LEVEL = 'red';

	/**
	 * The levels, mildest first: what a panel calls each, what it asks of
	 * people (the send form explains it), how often its alert tone plays again
	 * (`every`, seconds, 0 for once; `repeat` says whether it does), whether
	 * the panel speaks the level and the title after the tone, and whether
	 * calls go quiet on the panel (#253). Each level has its own tone, drawn
	 * by `assets/js/alert-tones.js` from the slug, never the call's chime.
	 * The slugs are stored and name the panel's colour class and its tone;
	 * they never rename.
	 *
	 * @return array<string, Level>
	 */
	public static function levels(): array {
		return array(
			'green'  => array(
				'label'   => __( 'Observation', 'waitcast' ),
				'meaning' => __( 'Normal, or under observation: the risk is low and monitoring goes on. One soft tone plays once and calls go on.', 'waitcast' ),
				'repeat'  => false,
				'every'   => 0,
				'speak'   => false,
				'quiet'   => false,
			),
			'yellow' => array(
				'label'   => __( 'Attention', 'waitcast' ),
				'meaning' => __( 'Moderate risk: follow the official bulletins and watch for changes. Two rising tones play once and calls go on.', 'waitcast' ),
				'repeat'  => false,
				'every'   => 0,
				'speak'   => false,
				'quiet'   => false,
			),
			'orange' => array(
				'label'   => __( 'Alert', 'waitcast' ),
				'meaning' => __( 'High risk: get ready, change the routine and keep away from vulnerable areas; people in risk areas should be ready to leave. Quick beeps, then the level and the title spoken, every minute; calls go on.', 'waitcast' ),
				'repeat'  => true,
				'every'   => 60,
				'speak'   => true,
				'quiet'   => false,
			),
			'red'    => array(
				'label'   => __( 'Emergency', 'waitcast' ),
				'meaning' => __( 'Very high risk, strong danger: follow the authorities\' instructions and seek a safe place at once. A high-low tone, then the level and the title spoken, every minute; calls go quiet.', 'waitcast' ),
				'repeat'  => true,
				'every'   => 60,
				'speak'   => true,
				'quiet'   => true,
			),
			'purple' => array(
				'label'   => __( 'Extreme risk', 'waitcast' ),
				'meaning' => __( 'Severe threat: act at once to leave risk areas and preserve life. A rising sweep, then the level and the title spoken, every 30 seconds; calls go quiet.', 'waitcast' ),
				'repeat'  => true,
				'every'   => 30,
				'speak'   => true,
				'quiet'   => true,
			),
		);
	}

	/**
	 * Send a notice, replacing the one of the same scope.
	 *
	 * @param int    $location A location's id, or {@see EVERYWHERE}.
	 * @param string $level    One of {@see levels()}.
	 * @param string $title    The title, plain text.
	 * @param string $body     The text, plain; may be empty.
	 * @param int    $minutes  How long it shows.
	 * @param int    $now      Unix UTC timestamp.
	 * @return Notice|WP_Error What was stored.
	 */
	public static function send( int $location, string $level, string $title, string $body, int $minutes, int $now ): array|WP_Error {
		if ( ! current_user_can( Roles::SEND_EMERGENCY ) ) {
			return self::error( 'waitcast_emergency_forbidden', 403 );
		}
			$title = Messages::plain( $title, Messages::TITLE_MAX );
			$body  = Messages::plain( $body, Messages::BODY_MAX );
		if ( '' === $title ) {
			return self::error( 'waitcast_emergency_title', 400 );
		}
		if ( $minutes < Messages::MINUTES_MIN || $minutes > Messages::MINUTES_MAX ) {
			return self::error( 'waitcast_emergency_minutes', 400 );
		}
		if ( self::EVERYWHERE !== $location && ! isset( self::locations()[ $location ] ) ) {
			return self::error( 'waitcast_emergency_location', 400 );
		}
		if ( ! isset( self::levels()[ $level ] ) ) {
			return self::error( 'waitcast_emergency_level', 400 );
		}

			$notice           = array(
				'id'      => bin2hex( random_bytes( 8 ) ),
				'level'   => $level,
				'title'   => $title,
				'body'    => $body,
				'until'   => $now + $minutes * MINUTE_IN_SECONDS,
				'sent_at' => $now,
				'sent_by' => get_current_user_id(),
			);
			$all              = self::live( $now );
			$all[ $location ] = $notice;
			update_option( self::OPTION, $all, false );
			return $notice;
	}

		/**
		 * The reasons a notice is refused, code => text. The screen reads the
		 * text again from the code it carries through its redirect.
		 *
		 * @return array<string, string>
		 */
	public static function reasons(): array {
		return array(
			'waitcast_emergency_forbidden' => __( 'You do not have permission to send an emergency notice.', 'waitcast' ),
			'waitcast_emergency_title'     => __( 'Give the notice a title.', 'waitcast' ),
			/* translators: 1: the fewest minutes, 2: the most. */
			'waitcast_emergency_minutes'   => sprintf( __( 'A notice shows for %1$d to %2$d minutes.', 'waitcast' ), Messages::MINUTES_MIN, Messages::MINUTES_MAX ),
			'waitcast_emergency_location'  => __( 'Choose a location, or every location.', 'waitcast' ),
			'waitcast_emergency_level'     => __( 'Choose the level of the notice.', 'waitcast' ),
		);
	}

		/**
		 * End the notice of a scope. The caller checks the capability.
		 *
		 * @param int $scope A location's id, or {@see EVERYWHERE}.
		 * @param int $now   Unix UTC timestamp.
		 * @return bool Whether there was a notice to end.
		 */
	public static function end( int $scope, int $now ): bool {
		$all = self::live( $now );
		if ( ! isset( $all[ $scope ] ) ) {
			return false;
		}
		unset( $all[ $scope ] );
		update_option( self::OPTION, $all, false );
		return true;
	}

		/**
		 * What a location's panels show now: the newest live notice of the
		 * location or of every location.
		 *
		 * @param int $location A location's id.
		 * @param int $now      Unix UTC timestamp.
		 * @return NoticeView|null
		 */
	public static function current( int $location, int $now ): ?array {
		$live   = self::live( $now );
		$notice = null;
		foreach ( array( $location, self::EVERYWHERE ) as $scope ) {
			$found = $live[ $scope ] ?? null;
			if ( null !== $found && ( null === $notice || $found['sent_at'] > $notice['sent_at'] ) ) {
				$notice = $found;
			}
		}
		if ( null === $notice ) {
			return null;
		}
		$level = self::levels()[ $notice['level'] ];
		return array(
			'id'      => $notice['id'],
			'level'   => $notice['level'],
			'label'   => $level['label'],
			'repeat'  => $level['repeat'],
			'every'   => $level['every'],
			'speak'   => $level['speak'],
			'quiet'   => $level['quiet'],
			'title'   => $notice['title'],
			'body'    => $notice['body'],
			'seconds' => $notice['until'] - $now,
		);
	}

		/**
		 * Every notice still showing, scope => notice.
		 *
		 * @param int $now Unix UTC timestamp.
		 * @return array<int, Notice>
		 */
	public static function live( int $now ): array {
		return array_filter( self::stored(), static fn( array $notice ): bool => $notice['until'] > $now );
	}

		/**
		 * The active locations, id => name, the ones a notice can go to.
		 *
		 * @return array<int, string>
		 */
	public static function locations(): array {
		$names = array();
		foreach ( Locations::where( array( 'active' => true ) ) as $location ) {
			$names[ (int) $location['id'] ] = (string) $location['name'];
		}
		return $names;
	}

		/**
		 * A refusal.
		 *
		 * @param string $code   One of {@see self::reasons()}.
		 * @param int    $status The HTTP status a REST caller would answer.
		 */
	private static function error( string $code, int $status ): WP_Error {
		return new WP_Error( $code, self::reasons()[ $code ] ?? $code, array( 'status' => $status ) );
	}

		/**
		 * The option, read leniently: an entry out of shape is left out.
		 *
		 * @return array<int, Notice>
		 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$all = array();
		foreach ( is_array( $raw ) ? $raw : array() as $scope => $notice ) {
			if ( ! is_int( $scope ) || ! is_array( $notice ) ) {
				continue;
			}
			if ( ! is_string( $notice['id'] ?? null ) || ! is_string( $notice['title'] ?? null ) || ! is_string( $notice['body'] ?? null ) || ! is_int( $notice['until'] ?? null ) ) {
				continue;
			}
			$level         = is_string( $notice['level'] ?? null ) && isset( self::levels()[ $notice['level'] ] ) ? $notice['level'] : self::DEFAULT_LEVEL;
			$all[ $scope ] = array(
				'id'      => $notice['id'],
				'level'   => $level,
				'title'   => $notice['title'],
				'body'    => $notice['body'],
				'until'   => $notice['until'],
				'sent_at' => is_int( $notice['sent_at'] ?? null ) ? $notice['sent_at'] : 0,
				'sent_by' => is_int( $notice['sent_by'] ?? null ) ? $notice['sent_by'] : 0,
			);
		}
		return $all;
	}
}
