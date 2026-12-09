<?php
/**
 * Messages shown on a panel for a while.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Access\Roles;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * A short announcement that takes a panel's content area for a set time
 * (#88): the media and the music pause, the chime plays once, and the
 * message leaves on its own when its time is up. A new message replaces the
 * one a panel shows.
 *
 * Messages live in the `waitcast_panel_messages` option, not autoloaded,
 * panel id => message; an expired one is dropped on the next write. They
 * are plain text, short, and never carry a name: a panel is a public screen.
 * Sending needs {@see Roles::MANAGE_CONTENT}, whoever asks, the WaitCast
 * screen or another plugin through the filters registered here
 * (`docs/panel-messages.md`).
 *
 * Writes are a read-modify-write of one option. Two sends in the same
 * instant can lose one; a manager sends a handful a day, so a table would
 * buy nothing.
 *
 * @phpstan-type Message array{id: string, title: string, body: string, until: int, sent_at: int, sent_by: int, source: string}
 * @phpstan-type MessageView array{id: string, title: string, body: string, seconds: int}
 * @phpstan-type PanelChoice array{id: int, label: string, location: string, location_id: int}
 */
final class Messages {

	public const OPTION = 'waitcast_panel_messages';

	/**
	 * The contract's version. Raised only for a change that breaks a
	 * consumer of the previous one.
	 */
	public const API_VERSION = 1;

	public const TITLE_MAX = 80;

	public const BODY_MAX = 280;

	public const MINUTES_MIN = 1;

	public const MINUTES_MAX = 240;

	public const SOURCE_PATTERN = '/^[a-z0-9_]{1,20}$/';

	/**
	 * The filter that lists the panels a message can go to.
	 */
	public const PANELS_FILTER = 'waitcast_panel_message_panels';

	/**
	 * The filter that sends a message.
	 */
	public const SEND_FILTER = 'waitcast_send_panel_message';

	/**
	 * Answer the two filters of the contract. Priority 10, the default: a
	 * consumer reads the answer with `apply_filters()` and has nothing to
	 * order against; a later callback that changes it is a site's own choice.
	 */
	public static function register(): void {
		add_filter( self::PANELS_FILTER, array( self::class, 'panelsFilter' ) );
		add_filter( self::SEND_FILTER, array( self::class, 'sendFilter' ), 10, 2 );
	}

	/**
	 * The panels filter: `null` in, `{api, panels}` out. Without the
	 * capability the list is empty, so a consumer hides its choice.
	 *
	 * @param mixed $value What earlier callbacks answered; ignored.
	 * @return array{api: int, panels: list<PanelChoice>}
	 */
	public static function panelsFilter( mixed $value = null ): array {
		unset( $value );
		return array(
			'api'    => self::API_VERSION,
			'panels' => current_user_can( Roles::MANAGE_CONTENT ) ? self::panels() : array(),
		);
	}

	/**
	 * The send filter: `null` and the message in, the panels it reached
	 * or a `WP_Error` out.
	 *
	 * @param mixed $value   What earlier callbacks answered; ignored.
	 * @param mixed $message `{panels, title, body, minutes, source}`.
	 * @return list<int>|WP_Error
	 */
	public static function sendFilter( mixed $value, mixed $message ): array|WP_Error {
		unset( $value );
		$message = is_array( $message ) ? $message : array();
		$panels  = isset( $message['panels'] ) && is_array( $message['panels'] ) ? $message['panels'] : array();
		return self::send(
			array_map( 'intval', array_filter( $panels, 'is_numeric' ) ),
			is_string( $message['title'] ?? null ) ? $message['title'] : '',
			is_string( $message['body'] ?? null ) ? $message['body'] : '',
			is_numeric( $message['minutes'] ?? null ) ? (int) $message['minutes'] : 0,
			is_string( $message['source'] ?? null ) ? $message['source'] : '',
			time()
		);
	}

	/**
	 * The active panels, by location and label.
	 *
	 * @return list<PanelChoice>
	 */
	public static function panels(): array {
		$names = array();
		foreach ( Locations::where( array( 'active' => true ) ) as $location ) {
			$names[ (int) $location['id'] ] = (string) $location['name'];
		}
		$panels = array();
		foreach ( Devices::where( array( 'kind' => Devices::KIND_PANEL ), 'label' ) as $device ) {
			if ( null !== $device['revoked_at'] || ! isset( $names[ $device['location_id'] ] ) ) {
				continue;
			}
			$panels[] = array(
				'id'          => $device['id'],
				'label'       => $device['label'],
				'location'    => $names[ $device['location_id'] ],
				'location_id' => $device['location_id'],
			);
		}
		usort(
			$panels,
			static fn( array $a, array $b ): int => array( $a['location'], $a['label'] ) <=> array( $b['location'], $b['label'] )
		);
		return $panels;
	}

	/**
	 * Send a message to panels, replacing what each shows.
	 *
	 * @param array<int, int> $panels  Panel ids; each must be an active panel.
	 * @param string          $title   The title, plain text.
	 * @param string          $body    The text, plain; may be empty.
	 * @param int             $minutes How long it shows.
	 * @param string          $source  Who sends it: `waitcast` or a plugin's id.
	 * @param int             $now     Unix UTC timestamp.
	 * @return list<int>|WP_Error The panels it went to.
	 */
	public static function send( array $panels, string $title, string $body, int $minutes, string $source, int $now ): array|WP_Error {
		if ( ! current_user_can( Roles::MANAGE_CONTENT ) ) {
			return self::error( 'waitcast_message_forbidden', 403 );
		}
		$title = self::plain( $title, self::TITLE_MAX );
		$body  = self::plain( $body, self::BODY_MAX );
		if ( '' === $title ) {
			return self::error( 'waitcast_message_title', 400 );
		}
		if ( $minutes < self::MINUTES_MIN || $minutes > self::MINUTES_MAX ) {
			return self::error( 'waitcast_message_minutes', 400 );
		}
		if ( 1 !== preg_match( self::SOURCE_PATTERN, $source ) ) {
			$source = 'waitcast';
		}
		$known  = array_column( self::panels(), 'id' );
		$panels = array_values( array_unique( array_intersect( $panels, $known ) ) );
		if ( array() === $panels ) {
			return self::error( 'waitcast_message_panels', 400 );
		}

		$message = array(
			'id'      => bin2hex( random_bytes( 8 ) ),
			'title'   => $title,
			'body'    => $body,
			'until'   => $now + $minutes * MINUTE_IN_SECONDS,
			'sent_at' => $now,
			'sent_by' => get_current_user_id(),
			'source'  => $source,
		);
		$all     = self::live( $now );
		foreach ( $panels as $panel ) {
			$all[ $panel ] = $message;
		}
		update_option( self::OPTION, $all, false );
		return $panels;
	}

	/**
	 * The reasons a message is refused, code => text. The screen reads the
	 * text again from the code it carries through its redirect.
	 *
	 * @return array<string, string>
	 */
	public static function reasons(): array {
		return array(
			'waitcast_message_forbidden' => __( 'You do not have permission to send messages to panels.', 'waitcast' ),
			'waitcast_message_title'     => __( 'Give the message a title.', 'waitcast' ),
			/* translators: 1: the fewest minutes, 2: the most. */
			'waitcast_message_minutes'   => sprintf( __( 'A message shows for %1$d to %2$d minutes.', 'waitcast' ), self::MINUTES_MIN, self::MINUTES_MAX ),
			'waitcast_message_panels'    => __( 'Choose at least one panel.', 'waitcast' ),
		);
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
	 * End what a panel shows now. The caller checks the capability.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return bool Whether there was a message to end.
	 */
	public static function end( int $panel, int $now ): bool {
		$all = self::live( $now );
		if ( ! isset( $all[ $panel ] ) ) {
			return false;
		}
		unset( $all[ $panel ] );
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * End a message on every panel it went to. The caller checks the
	 * capability.
	 *
	 * @param string $id  The message's id.
	 * @param int    $now Unix UTC timestamp.
	 * @return bool Whether there was a message to end.
	 */
	public static function endMessage( string $id, int $now ): bool {
		$all  = self::live( $now );
		$kept = array_filter( $all, static fn( array $message ): bool => $message['id'] !== $id );
		if ( count( $kept ) === count( $all ) ) {
			return false;
		}
		update_option( self::OPTION, $kept, false );
		return true;
	}

	/**
	 * What a panel shows now, as its board carries it.
	 *
	 * @param int $panel A panel's id.
	 * @param int $now   Unix UTC timestamp.
	 * @return MessageView|null
	 */
	public static function current( int $panel, int $now ): ?array {
		$message = self::stored()[ $panel ] ?? null;
		if ( null === $message || $message['until'] <= $now ) {
			return null;
		}
		return array(
			'id'      => $message['id'],
			'title'   => $message['title'],
			'body'    => $message['body'],
			'seconds' => $message['until'] - $now,
		);
	}

	/**
	 * Every message still showing, panel id => message.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return array<int, Message>
	 */
	public static function live( int $now ): array {
		return array_filter( self::stored(), static fn( array $message ): bool => $message['until'] > $now );
	}

	/**
	 * The option, read leniently: an entry out of shape is left out.
	 *
	 * @return array<int, Message>
	 */
	private static function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$all = array();
		foreach ( is_array( $raw ) ? $raw : array() as $panel => $message ) {
			if ( ! is_int( $panel ) || ! is_array( $message ) ) {
				continue;
			}
			if ( ! is_string( $message['id'] ?? null ) || ! is_string( $message['title'] ?? null ) || ! is_string( $message['body'] ?? null ) || ! is_int( $message['until'] ?? null ) ) {
				continue;
			}
			$all[ $panel ] = array(
				'id'      => $message['id'],
				'title'   => $message['title'],
				'body'    => $message['body'],
				'until'   => $message['until'],
				'sent_at' => is_int( $message['sent_at'] ?? null ) ? $message['sent_at'] : 0,
				'sent_by' => is_int( $message['sent_by'] ?? null ) ? $message['sent_by'] : 0,
				'source'  => is_string( $message['source'] ?? null ) ? $message['source'] : 'waitcast',
			);
		}
		return $all;
	}

	/**
	 * A text as a panel shows it: no markup, one space for any run of
	 * blanks, cut at a length.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most characters.
	 */
	public static function plain( string $text, int $max ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return mb_substr( $text, 0, $max );
	}
}
