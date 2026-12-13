<?php
/**
 * The Alerts section of the WaitCast page.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WaitCast\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One screen for what goes on the panels over the calls (#286): a message
 * ({@see Messages}, holders of {@see Roles::MANAGE_CONTENT}) and an
 * emergency notice ({@see Emergency}, holders of
 * {@see Roles::SEND_EMERGENCY}), with what is on the air now at the top.
 *
 * Both forms post to `admin-post.php`. Each action checks that the user may
 * open the section and its nonce; the capability of the kind is checked
 * again inside `Messages::send()` and `Emergency::sendTo()`, whoever calls.
 * The redirect back carries `wc_alert` (what happened) or `wc_alert_error`
 * (a code of {@see reasons()}).
 *
 * @phpstan-type Recent array{kind: string, level: string, title: string, body: string, sent: int}
 * @phpstan-type LiveRow array{kind: string, id: string, level: string, label: string, title: string, where: list<string>, until: int, can_end: bool}
 * @phpstan-type TreeLocation array{id: int, name: string, panels: list<array{id: int, label: string}>}
 */
final class AlertsPage {

	/**
	 * Either capability opens the section; each kind needs its own.
	 */
	public const CAPABILITIES = array( Roles::MANAGE_CONTENT, Roles::SEND_EMERGENCY );

	public const SEND_ACTION = 'waitcast_alert';

	public const END_ACTION = 'waitcast_alert_end';

	public const FORGET_ACTION = 'waitcast_alert_forget';

	public const MESSAGE = 'message';

	public const EMERGENCY = 'emergency';

	/**
	 * The alerts sent last, to send again: not autoloaded.
	 */
	public const RECENT_OPTION = 'waitcast_alert_recent';

	public const RECENT_MAX = 5;

	/**
	 * How long an alert stays in Recent after it was last sent: 15 days,
	 * the maintainer's decision, so an old text never lingers to be sent
	 * again by mistake.
	 */
	public const RECENT_DAYS = 15;

	/**
	 * The minutes offered for each kind, the first being the default.
	 */
	public const PRESETS = array(
		self::MESSAGE   => array( 5, 15, 30, 60 ),
		self::EMERGENCY => array( 15, 30, 60, 120 ),
	);

	/**
	 * Hook the two `admin_post_` actions, which WordPress fires only for a
	 * signed-in user posting to `admin-post.php`.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::SEND_ACTION, array( self::class, 'send' ) );
		add_action( 'admin_post_' . self::END_ACTION, array( self::class, 'end' ) );
		add_action( 'admin_post_' . self::FORGET_ACTION, array( self::class, 'forget' ) );
	}

	/**
	 * The kinds the current user may send, in the form's order.
	 *
	 * @return list<string>
	 */
	public static function kinds(): array {
		$kinds = array();
		if ( current_user_can( Roles::MANAGE_CONTENT ) ) {
			$kinds[] = self::MESSAGE;
		}
		if ( current_user_can( Roles::SEND_EMERGENCY ) ) {
			$kinds[] = self::EMERGENCY;
		}
		return $kinds;
	}

	/**
	 * Print the section, gated like its two actions.
	 */
	public static function render(): void {
		self::allowed();
		$now            = time();
		$alerts_kinds   = self::kinds();
		$alerts_live    = self::live( $now );
		$alerts_tree    = self::tree();
		$alerts_recent  = array_values( array_filter( self::recent( $now ), static fn( array $alert ): bool => in_array( $alert['kind'], $alerts_kinds, true ) ) );
		$alerts_message = self::feedback( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the redirect's message keys, only looked up in fixed lists.
		require Plugin::dir() . 'templates/admin/alerts.php';
	}

	/**
	 * The screen's script, and the alert tones that wire its Listen buttons
	 * (#253).
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'waitcast-alert-tones', Plugin::asset( 'js/alert-tones.js' ), array(), Plugin::assetVersion( 'js/alert-tones.js' ), true );
		wp_enqueue_script( 'waitcast-admin-alerts', Plugin::asset( 'js/admin-alerts.js' ), array(), Plugin::assetVersion( 'js/admin-alerts.js' ), true );
	}

	/**
	 * Send the posted alert, then go back to the screen.
	 */
	public static function send(): void {
		self::guard( self::SEND_ACTION );
		$sent = self::process( wp_unslash( $_POST ), time() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		wp_safe_redirect( self::back( $sent ) );
		exit;
	}

	/**
	 * End the posted alert, then go back to the screen.
	 */
	public static function end(): void {
		self::guard( self::END_ACTION );
		$ended = self::stop( wp_unslash( $_POST ), time() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		wp_safe_redirect( self::back( $ended ) );
		exit;
	}

	/**
	 * Take the posted alert off Recent, then go back to the screen.
	 */
	public static function forget(): void {
		self::guard( self::FORGET_ACTION );
		$forgotten = self::drop( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked the capability and the nonce.
		wp_safe_redirect( self::back( $forgotten ) );
		exit;
	}

	/**
	 * Take one alert off Recent, found by its kind, level, title and text,
	 * so a list that moved since the screen was drawn never loses another
	 * one. Each kind needs its own capability, as Use again shows it.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return array<string, string> The redirect's arguments.
	 */
	public static function drop( array $post ): array {
		$kind = $post['kind'] ?? null;
		if ( ! in_array( $kind, self::kinds(), true ) ) {
			return array( 'wc_alert_error' => self::EMERGENCY === $kind ? 'waitcast_emergency_forbidden' : 'waitcast_message_forbidden' );
		}
		$alert = array(
			'kind'  => $kind,
			'level' => is_string( $post['level'] ?? null ) ? $post['level'] : '',
			'title' => is_string( $post['title'] ?? null ) ? $post['title'] : '',
			'body'  => is_string( $post['body'] ?? null ) ? $post['body'] : '',
		);
		$kept  = array_values( array_filter( self::recent( time() ), static fn( array $old ): bool => ! self::same( $old, $alert ) ) );
		update_option( self::RECENT_OPTION, $kept, false );
		return array( 'wc_alert' => 'forgotten' );
	}

	/**
	 * Send what the form posted: `kind`, `where[]` (`all`, `location:<id>`,
	 * `panel:<id>`), `level`, `title`, `body`, and `minutes` (a number, or
	 * `other` with `minutes_custom`).
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @param int                  $now  Unix UTC timestamp.
	 * @return array<string, string> The redirect's arguments.
	 */
	public static function process( array $post, int $now ): array {
		$kind    = self::EMERGENCY === ( $post['kind'] ?? null ) ? self::EMERGENCY : self::MESSAGE;
		$where   = self::where( $post['where'] ?? array() );
		$level   = is_string( $post['level'] ?? null ) ? sanitize_key( $post['level'] ) : '';
		$title   = is_string( $post['title'] ?? null ) ? sanitize_text_field( $post['title'] ) : '';
		$body    = is_string( $post['body'] ?? null ) ? sanitize_textarea_field( $post['body'] ) : '';
		$minutes = 'other' === ( $post['minutes'] ?? null ) ? absint( $post['minutes_custom'] ?? 0 ) : absint( $post['minutes'] ?? 0 );
		if ( ! $where['all'] && array() === $where['locations'] && array() === $where['panels'] ) {
			return array( 'wc_alert_error' => 'waitcast_alert_where' );
		}

		if ( self::EMERGENCY === $kind ) {
			$sent = Emergency::sendTo( $where['all'], $where['locations'], $where['panels'], $level, $title, $body, $minutes, $now );
		} else {
			$sent  = Messages::send( self::panelsOf( $where ), $title, $body, $minutes, 'waitcast', $now );
			$sent  = is_array( $sent ) ? array(
				'title' => Messages::plain( $title, Messages::TITLE_MAX ),
				'body'  => Messages::plain( $body, Messages::BODY_MAX ),
			) : $sent;
			$level = '';
		}
		if ( is_wp_error( $sent ) ) {
			return array( 'wc_alert_error' => (string) $sent->get_error_code() );
		}
		self::remember(
			array(
				'kind'  => $kind,
				'level' => $level,
				'title' => $sent['title'],
				'body'  => $sent['body'],
			),
			$now
		);
		return array( 'wc_alert' => self::EMERGENCY === $kind ? 'emergency' : 'message' );
	}

	/**
	 * End what the form posted: `kind` and `id`. Each kind needs its own
	 * capability.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @param int                  $now  Unix UTC timestamp.
	 * @return array<string, string> The redirect's arguments.
	 */
	public static function stop( array $post, int $now ): array {
		$id = is_string( $post['id'] ?? null ) ? sanitize_key( $post['id'] ) : '';
		if ( self::EMERGENCY === ( $post['kind'] ?? null ) ) {
			if ( ! current_user_can( Roles::SEND_EMERGENCY ) ) {
				return array( 'wc_alert_error' => 'waitcast_emergency_forbidden' );
			}
			Emergency::endNotice( $id, $now );
		} else {
			if ( ! current_user_can( Roles::MANAGE_CONTENT ) ) {
				return array( 'wc_alert_error' => 'waitcast_message_forbidden' );
			}
			Messages::endMessage( $id, $now );
		}
		return array( 'wc_alert' => 'ended' );
	}

	/**
	 * Why a send was refused, code => text: the section's own reason, the
	 * message's and the notice's.
	 *
	 * @return array<string, string>
	 */
	public static function reasons(): array {
		return array( 'waitcast_alert_where' => __( 'Choose where the alert shows.', 'waitcast' ) ) + Messages::reasons() + Emergency::reasons();
	}

	/**
	 * What the screen prints after a redirect: the notice and the refusal.
	 *
	 * @param array<string, mixed> $get The unslashed query.
	 * @return array{notice: string, error: string}
	 */
	public static function feedback( array $get ): array {
		$notices = array(
			'message'   => __( 'Message sent. The panels show it within a few seconds.', 'waitcast' ),
			'emergency' => __( 'Emergency notice sent. The panels show it within a few seconds.', 'waitcast' ),
			'ended'     => __( 'The alert left the panels.', 'waitcast' ),
			'forgotten' => __( 'The alert left Recent.', 'waitcast' ),
		);
		$notice  = is_string( $get['wc_alert'] ?? null ) ? $get['wc_alert'] : '';
		$error   = is_string( $get['wc_alert_error'] ?? null ) ? $get['wc_alert_error'] : '';
		return array(
			'notice' => $notices[ $notice ] ?? '',
			'error'  => self::reasons()[ $error ] ?? '',
		);
	}

	/**
	 * The locations a notice can go to, each with its active panels, by
	 * name. A location without a panel stays: a notice to it reaches the
	 * panels paired while it lasts.
	 *
	 * @return list<TreeLocation>
	 */
	public static function tree(): array {
		$tree = array();
		foreach ( Emergency::locations() as $id => $name ) {
			$tree[ $id ] = array(
				'id'     => $id,
				'name'   => $name,
				'panels' => array(),
			);
		}
		foreach ( Messages::panels() as $panel ) {
			if ( isset( $tree[ $panel['location_id'] ] ) ) {
				$tree[ $panel['location_id'] ]['panels'][] = array(
					'id'    => $panel['id'],
					'label' => $panel['label'],
				);
			}
		}
		$tree = array_values( $tree );
		usort( $tree, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
		return $tree;
	}

	/**
	 * Every alert on the air now, one row per alert however many panels it
	 * reached: emergencies first, then by when each ends.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<LiveRow>
	 */
	public static function live( int $now ): array {
		$panels = array();
		$counts = array();
		foreach ( Messages::panels() as $panel ) {
			$panels[ $panel['id'] ]          = $panel;
			$counts[ $panel['location_id'] ] = ( $counts[ $panel['location_id'] ] ?? 0 ) + 1;
		}
		$names = Emergency::locations();
		$rows  = array();

		$messages = array();
		foreach ( Messages::live( $now ) as $panel => $message ) {
			if ( ! isset( $panels[ $panel ] ) ) {
				continue;
			}
			$messages[ $message['id'] ]['message']  = $message;
			$messages[ $message['id'] ]['panels'][] = $panels[ $panel ];
		}
		foreach ( $messages as $id => $group ) {
			$rows[] = array(
				'kind'    => self::MESSAGE,
				'id'      => (string) $id,
				'level'   => '',
				'label'   => __( 'Message', 'waitcast' ),
				'title'   => $group['message']['title'],
				'where'   => self::places( $group['panels'], $counts ),
				'until'   => $group['message']['until'],
				'can_end' => current_user_can( Roles::MANAGE_CONTENT ),
			);
		}

		$notices = array();
		foreach ( Emergency::live( $now ) as $scope => $notice ) {
			$panel = Emergency::panelOf( $scope );
			if ( null !== $panel ) {
				$place = isset( $panels[ $panel ] ) ? self::panelName( $panels[ $panel ] ) : '';
			} elseif ( Emergency::EVERYWHERE === $scope ) {
				$place = __( 'Every location', 'waitcast' );
			} else {
				$place = $names[ $scope ] ?? '';
			}
			if ( '' === $place ) {
				continue;
			}
			$notices[ $notice['id'] ]['notice']  = $notice;
			$notices[ $notice['id'] ]['where'][] = $place;
		}
		foreach ( $notices as $id => $group ) {
			$rows[] = array(
				'kind'    => self::EMERGENCY,
				'id'      => (string) $id,
				'level'   => $group['notice']['level'],
				'label'   => Emergency::levels()[ $group['notice']['level'] ]['label'],
				'title'   => $group['notice']['title'],
				'where'   => $group['where'],
				'until'   => $group['notice']['until'],
				'can_end' => current_user_can( Roles::SEND_EMERGENCY ),
			);
		}

		usort( $rows, static fn( array $a, array $b ): int => array( self::MESSAGE === $a['kind'], $a['until'] ) <=> array( self::MESSAGE === $b['kind'], $b['until'] ) );
		return $rows;
	}

	/**
	 * How many alerts are on the air, for the menu's badge.
	 *
	 * @param int $now Unix UTC timestamp.
	 */
	public static function count( int $now ): int {
		return count( self::live( $now ) );
	}

	/**
	 * The alerts sent in the last `RECENT_DAYS`, newest first, read
	 * leniently. One stored without its sending time (before #421) is
	 * past the window, since its age cannot be told.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return list<Recent>
	 */
	public static function recent( int $now ): array {
		$raw   = get_option( self::RECENT_OPTION, array() );
		$since = $now - self::RECENT_DAYS * DAY_IN_SECONDS;
		$out   = array();
		foreach ( is_array( $raw ) ? $raw : array() as $alert ) {
			if ( ! is_array( $alert ) || ! in_array( $alert['kind'] ?? null, array( self::MESSAGE, self::EMERGENCY ), true ) || ! is_string( $alert['title'] ?? null ) ) {
				continue;
			}
			$sent = $alert['sent'] ?? null;
			if ( ! is_int( $sent ) || $sent < $since ) {
				continue;
			}
			$level = is_string( $alert['level'] ?? null ) && isset( Emergency::levels()[ $alert['level'] ] ) ? $alert['level'] : '';
			$out[] = array(
				'kind'  => (string) $alert['kind'],
				'level' => self::EMERGENCY === $alert['kind'] ? ( '' === $level ? Emergency::DEFAULT_LEVEL : $level ) : '',
				'title' => $alert['title'],
				'body'  => is_string( $alert['body'] ?? null ) ? $alert['body'] : '',
				'sent'  => $sent,
			);
		}
		return array_slice( $out, 0, self::RECENT_MAX );
	}

	/**
	 * Keep an alert just sent at the head of the recent ones, once, with
	 * the time it was sent.
	 *
	 * @param array{kind: string, level: string, title: string, body: string} $alert The alert.
	 * @param int                                                             $now   Unix UTC timestamp.
	 */
	private static function remember( array $alert, int $now ): void {
		$kept = array_filter( self::recent( $now ), static fn( array $old ): bool => ! self::same( $old, $alert ) );
		update_option( self::RECENT_OPTION, array_slice( array_merge( array( $alert + array( 'sent' => $now ) ), array_values( $kept ) ), 0, self::RECENT_MAX ), false );
	}

	/**
	 * Whether two alerts are the same one: kind, level, title and text,
	 * whenever each was sent.
	 *
	 * @param array<string, mixed> $one   An alert.
	 * @param array<string, mixed> $other Another.
	 */
	private static function same( array $one, array $other ): bool {
		foreach ( array( 'kind', 'level', 'title', 'body' ) as $key ) {
			if ( ( $one[ $key ] ?? null ) !== ( $other[ $key ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The posted places, read strictly.
	 *
	 * @param mixed $raw The posted `where`.
	 * @return array{all: bool, locations: list<int>, panels: list<int>}
	 */
	private static function where( mixed $raw ): array {
		$where = array(
			'all'       => false,
			'locations' => array(),
			'panels'    => array(),
		);
		foreach ( is_array( $raw ) ? $raw : array() as $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( 'all' === $value ) {
				$where['all'] = true;
			} elseif ( 1 === preg_match( '/^(location|panel):([1-9][0-9]*)$/', $value, $match ) ) {
				$where[ 'location' === $match[1] ? 'locations' : 'panels' ][] = (int) $match[2];
			}
		}
		return $where;
	}

	/**
	 * The panels a message goes to: every active panel for every location,
	 * those of each chosen location, and each chosen panel.
	 *
	 * @param array{all: bool, locations: list<int>, panels: list<int>} $where The places.
	 * @return list<int>
	 */
	private static function panelsOf( array $where ): array {
		$out = array();
		foreach ( Messages::panels() as $panel ) {
			if ( $where['all'] || in_array( $panel['location_id'], $where['locations'], true ) || in_array( $panel['id'], $where['panels'], true ) ) {
				$out[] = $panel['id'];
			}
		}
		return $out;
	}

	/**
	 * Where a message shows, in words: a location whose every panel has it
	 * reads as the location, any other panel by its location and its name.
	 *
	 * @param list<array{id: int, label: string, location: string, location_id: int}> $panels The panels it shows on.
	 * @param array<int, int>                                                         $counts The active panels per location.
	 * @return list<string>
	 */
	private static function places( array $panels, array $counts ): array {
		$by = array();
		foreach ( $panels as $panel ) {
			$by[ $panel['location_id'] ][] = $panel;
		}
		$out = array();
		foreach ( $by as $location => $group ) {
			if ( count( $group ) === ( $counts[ $location ] ?? 0 ) && count( $group ) > 1 ) {
				/* translators: %s: a location's name. */
				$out[] = sprintf( __( '%s, every panel', 'waitcast' ), $group[0]['location'] );
				continue;
			}
			foreach ( $group as $panel ) {
				$out[] = self::panelName( $panel );
			}
		}
		return $out;
	}

	/**
	 * A panel by its location and its name.
	 *
	 * @param array{label: string, location: string} $panel The panel.
	 */
	private static function panelName( array $panel ): string {
		/* translators: 1: a location's name, 2: a panel's name. */
		return sprintf( __( '%1$s · %2$s', 'waitcast' ), $panel['location'], $panel['label'] );
	}

	/**
	 * The capability, then the nonce; either failing ends the request.
	 *
	 * @param string $action The nonce's action.
	 */
	private static function guard( string $action ): void {
		self::allowed();
		check_admin_referer( $action );
	}

	/**
	 * End the request unless the user may open the section.
	 */
	private static function allowed(): void {
		if ( array() === self::kinds() ) {
			wp_die( esc_html__( 'You do not have permission to send alerts to panels.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The screen's address with the redirect's arguments.
	 *
	 * @param array<string, string> $args The arguments.
	 */
	private static function back( array $args ): string {
		return Menu::url( Menu::ALERTS, $args );
	}
}
