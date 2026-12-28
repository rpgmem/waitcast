<?php
/**
 * The plugin's settings.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

use WaitCast\Content\Media;
use WaitCast\Model\ContentItems;
use WaitCast\Panel\Voice;

/**
 * The settings that are not part of a location's configuration, in one
 * option. Every value is clamped on the way in and on the way out, so a value
 * written by hand or by an older version cannot reach the code out of range.
 *
 * @phpstan-type Values array{seen_interval: int, issue_rate: int, book_rate: int, revoke_idle: int, panel_names: bool, call_desk: string, call_alone: string, wake_text: string, chime: string, post_image: int, dark_mode: string, logo: int, logo_source: string, pause_reasons: list<Reason>, forward_reasons: list<Reason>, wait_target: int, survey: bool, weather_minutes: int, call_volume: int, content_volume: int, stream_volume: int, loading_logo: bool, follow_accent: string, console_wake: bool}
 * @phpstan-type Reason array{id: string, label: string}
 */
final class Settings {

	/**
	 * The option holding every setting.
	 */
	public const OPTION = 'waitcast_settings';

	/**
	 * The admin's dark mode: off, on, or following the device (`auto`), as
	 * Free Form Certificate's setting reads.
	 */
	public const DARK_MODES = array( 'off', 'on', 'auto' );

	/**
	 * Panels and issuers show the site's logo (#152).
	 */
	public const LOGO_SITE = 'site';

	/**
	 * Panels and issuers show the image chosen in WaitCast (#152).
	 */
	public const LOGO_CUSTOM = 'custom';

	/**
	 * Where the logo comes from, the site's first.
	 */
	public const LOGO_SOURCES = array( self::LOGO_SITE, self::LOGO_CUSTOM );

	/**
	 * Bounds of the device's "last seen" interval, in seconds.
	 */
	public const SEEN_INTERVAL_MIN = 60;
	public const SEEN_INTERVAL_MAX = 3600;

	/**
	 * Bounds and default of the tickets one issuer may issue per minute.
	 */
	public const ISSUE_RATE_MIN     = 1;
	public const ISSUE_RATE_MAX     = 60;
	public const ISSUE_RATE_DEFAULT = 6;

	/**
	 * Bounds and default of the bookings one issuer may make per hour (#305).
	 */
	public const BOOK_RATE_MIN     = 1;
	public const BOOK_RATE_MAX     = 60;
	public const BOOK_RATE_DEFAULT = 10;

	/**
	 * Bounds and default of the days a device may go unseen before the daily
	 * job revokes it (#78).
	 */
	public const REVOKE_IDLE_MIN     = 1;
	public const REVOKE_IDLE_MAX     = 30;
	public const REVOKE_IDLE_DEFAULT = 7;

	/**
	 * The most pause reasons the list holds, and the longest a reason's text
	 * may be (#202).
	 */
	public const PAUSE_REASONS_MAX = 12;
	public const PAUSE_REASON_MAX  = 40;

	/**
	 * The most forward reasons the list holds (#741). A reason's text has
	 * the pause reasons' limit, {@see self::PAUSE_REASON_MAX}.
	 */
	public const FORWARD_REASONS_MAX = 12;

	/**
	 * Bounds and default of the wait target, in minutes: how long a ticket
	 * may wait for its call and count as within target in the reports
	 * (#206). A service may name its own.
	 */
	public const WAIT_TARGET_MIN     = 1;
	public const WAIT_TARGET_MAX     = 240;
	public const WAIT_TARGET_DEFAULT = 15;

	/**
	 * The follow page's accent (#518): the head of a ticket whose service has
	 * no colour, and of the card a link that no longer follows shows. One for
	 * the site, because that card no longer knows its location.
	 */
	public const FOLLOW_ACCENT_DEFAULT = '#8a5a00';

	/**
	 * Bounds and default of the minutes a panel's weather is kept before the
	 * site asks Open-Meteo again (#225).
	 */
	public const WEATHER_MINUTES_MIN     = 10;
	public const WEATHER_MINUTES_MAX     = 180;
	public const WEATHER_MINUTES_DEFAULT = 30;

	/**
	 * The volume of a call's chime, in percent (#283). The voice is the
	 * reference (#320): speech synthesis can only be lowered, so it always
	 * plays at full scale and the device is set by it; the chime follows.
	 * The stored key stays `call_volume`, which once held both.
	 */
	public const CHIME_VOLUME_MIN     = 50;
	public const CHIME_VOLUME_MAX     = 100;
	public const CHIME_VOLUME_DEFAULT = 90;

	/**
	 * The volume of the content, the music and the videos with sound, in
	 * percent; never above the chime's minus CONTENT_GAP points (#283).
	 */
	public const CONTENT_VOLUME_MIN     = 30;
	public const CONTENT_VOLUME_MAX     = 80;
	public const CONTENT_VOLUME_DEFAULT = 70;
	public const CONTENT_GAP            = 20;

	/**
	 * The volume of the streams and embedded videos (YouTube, Vimeo, HLS),
	 * in percent (#1015); never above the chime's minus CONTENT_GAP points.
	 * A stream plays outside the loudness gain and the compressor, and
	 * YouTube brings its own audio to about -14 LUFS, some 4 dB above the
	 * content's target, so its default is 4 dB under the content's.
	 */
	public const STREAM_VOLUME_MIN     = 15;
	public const STREAM_VOLUME_MAX     = 80;
	public const STREAM_VOLUME_DEFAULT = 45;

	/**
	 * The default value of each setting.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'seen_interval'   => self::SEEN_INTERVAL_MIN,
			'issue_rate'      => self::ISSUE_RATE_DEFAULT,
			'book_rate'       => self::BOOK_RATE_DEFAULT,
			'revoke_idle'     => self::REVOKE_IDLE_DEFAULT,
			'panel_names'     => false,
			'call_desk'       => '',
			'call_alone'      => '',
			'wake_text'       => '',
			'chime'           => '',
			'post_image'      => 0,
			'dark_mode'       => 'off',
			'logo'            => 0,
			'logo_source'     => self::LOGO_SITE,
			'pause_reasons'   => self::defaultPauseReasons(),
			'forward_reasons' => array(),
			'wait_target'     => self::WAIT_TARGET_DEFAULT,
			'survey'          => false,
			'weather_minutes' => self::WEATHER_MINUTES_DEFAULT,
			'call_volume'     => self::CHIME_VOLUME_DEFAULT,
			'content_volume'  => self::CONTENT_VOLUME_DEFAULT,
			'stream_volume'   => self::STREAM_VOLUME_DEFAULT,
			'loading_logo'    => false,
			'follow_accent'   => self::FOLLOW_ACCENT_DEFAULT,
			'console_wake'    => false,
		);
	}

	/**
	 * The pause reasons a site starts with, in the site's language.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public static function defaultPauseReasons(): array {
		return array(
			array(
				'id'    => 'break',
				'label' => __( 'Break', 'waitcast' ),
			),
			array(
				'id'    => 'lunch',
				'label' => __( 'Lunch', 'waitcast' ),
			),
			array(
				'id'    => 'meeting',
				'label' => __( 'Meeting', 'waitcast' ),
			),
			array(
				'id'    => 'training',
				'label' => __( 'Training', 'waitcast' ),
			),
			array(
				'id'    => 'other',
				'label' => __( 'Other', 'waitcast' ),
			),
		);
	}

	/**
	 * Every setting, stored values over the defaults.
	 *
	 * @return Values
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Save some settings, keeping the others.
	 *
	 * @param array<string, mixed> $values Setting => value.
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, self::sanitize( array_merge( self::all(), $values ) ), false );
	}

	/**
	 * Settings as they may be stored: known keys only, each in its range, a
	 * missing or unreadable value replaced by its default.
	 *
	 * @param array<string, mixed> $values Setting => value.
	 * @return Values
	 */
	public static function sanitize( array $values ): array {
		$defaults = self::defaults();
		$chime    = self::clamp( $values['call_volume'] ?? null, self::CHIME_VOLUME_MIN, self::CHIME_VOLUME_MAX, $defaults['call_volume'] );
		return array(
			'seen_interval'   => self::clamp( $values['seen_interval'] ?? null, self::SEEN_INTERVAL_MIN, self::SEEN_INTERVAL_MAX, $defaults['seen_interval'] ),
			'issue_rate'      => self::clamp( $values['issue_rate'] ?? null, self::ISSUE_RATE_MIN, self::ISSUE_RATE_MAX, $defaults['issue_rate'] ),
			'book_rate'       => self::clamp( $values['book_rate'] ?? null, self::BOOK_RATE_MIN, self::BOOK_RATE_MAX, $defaults['book_rate'] ),
			'revoke_idle'     => self::clamp( $values['revoke_idle'] ?? null, self::REVOKE_IDLE_MIN, self::REVOKE_IDLE_MAX, $defaults['revoke_idle'] ),
			'panel_names'     => isset( $values['panel_names'] ) ? in_array( $values['panel_names'], array( true, 1, '1', 'on' ), true ) : $defaults['panel_names'],
			'call_desk'       => Voice::phrase( $values['call_desk'] ?? '' ),
			'call_alone'      => Voice::phrase( $values['call_alone'] ?? '' ),
			'wake_text'       => Voice::text( $values['wake_text'] ?? '' ),
			'chime'           => Voice::local( $values['chime'] ?? '' ),
			'post_image'      => self::image( $values['post_image'] ?? 0 ),
			'dark_mode'       => in_array( $values['dark_mode'] ?? null, self::DARK_MODES, true ) ? (string) $values['dark_mode'] : $defaults['dark_mode'],
			'logo'            => self::image( $values['logo'] ?? 0 ),
			'logo_source'     => in_array( $values['logo_source'] ?? null, self::LOGO_SOURCES, true ) ? (string) $values['logo_source'] : $defaults['logo_source'],
			'pause_reasons'   => self::reasons( $values['pause_reasons'] ?? null ) ?? $defaults['pause_reasons'],
			'forward_reasons' => self::reasons( $values['forward_reasons'] ?? null, self::FORWARD_REASONS_MAX ) ?? array(),
			'wait_target'     => self::clamp( $values['wait_target'] ?? null, self::WAIT_TARGET_MIN, self::WAIT_TARGET_MAX, $defaults['wait_target'] ),
			'survey'          => isset( $values['survey'] ) ? in_array( $values['survey'], array( true, 1, '1', 'on' ), true ) : $defaults['survey'],
			'weather_minutes' => self::clamp( $values['weather_minutes'] ?? null, self::WEATHER_MINUTES_MIN, self::WEATHER_MINUTES_MAX, $defaults['weather_minutes'] ),
			'call_volume'     => $chime,
			'content_volume'  => min( self::contentCap( $chime ), self::clamp( $values['content_volume'] ?? null, self::CONTENT_VOLUME_MIN, self::CONTENT_VOLUME_MAX, $defaults['content_volume'] ) ),
			'stream_volume'   => min( self::contentCap( $chime ), self::clamp( $values['stream_volume'] ?? null, self::STREAM_VOLUME_MIN, self::STREAM_VOLUME_MAX, $defaults['stream_volume'] ) ),
			'loading_logo'    => isset( $values['loading_logo'] ) ? in_array( $values['loading_logo'], array( true, 1, '1', 'on' ), true ) : $defaults['loading_logo'],
			'follow_accent'   => Color::hex( $values['follow_accent'] ?? null ) ?? $defaults['follow_accent'],
			'console_wake'    => isset( $values['console_wake'] ) ? in_array( $values['console_wake'], array( true, 1, '1', 'on' ), true ) : $defaults['console_wake'],
		);
	}

	/**
	 * The pause reasons, in the order the console offers them (#202).
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public static function pauseReasons(): array {
		return self::all()['pause_reasons'];
	}

	/**
	 * The reasons an operator may give when forwarding a ticket (#741), in
	 * the order the console offers them; none until a manager lists some,
	 * and then a forward may still give none.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public static function forwardReasons(): array {
		return self::all()['forward_reasons'];
	}

	/**
	 * A stored list of reasons, pause or forward, or null when nothing in it
	 * is usable: an entry needs an id of letters and digits and a plain
	 * text, an id or a text listed twice counts once, and the list stops at
	 * `$max`.
	 *
	 * @param mixed $value The stored value.
	 * @param int   $max   The most reasons kept.
	 * @return list<array{id: string, label: string}>|null
	 */
	public static function reasons( mixed $value, int $max = self::PAUSE_REASONS_MAX ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$reasons = array();
		$labels  = array();
		foreach ( $value as $row ) {
			$id    = is_array( $row ) && is_string( $row['id'] ?? null ) ? $row['id'] : '';
			$label = is_array( $row ) && is_string( $row['label'] ?? null ) ? self::reasonText( $row['label'] ) : '';
			if ( 1 !== preg_match( '/^[a-z0-9]{1,20}$/', $id ) || '' === $label || isset( $reasons[ $id ] ) || isset( $labels[ $label ] ) ) {
				continue;
			}
			$reasons[ $id ]   = array(
				'id'    => $id,
				'label' => $label,
			);
			$labels[ $label ] = true;
			if ( count( $reasons ) === $max ) {
				break;
			}
		}
		return array() === $reasons ? null : array_values( $reasons );
	}

	/**
	 * Reasons typed one per line, as a list to store: a line whose
	 * text a current reason has keeps that reason's id, so its pauses stay
	 * together in the reports; any other line is a new reason with a new id.
	 * Blank lines are dropped; null when no line is left.
	 *
	 * @param string                                 $text    What was typed.
	 * @param list<array{id: string, label: string}> $current The reasons stored now.
	 * @param int                                    $max     The most reasons kept.
	 * @return list<array{id: string, label: string}>|null
	 */
	public static function reasonsFromText( string $text, array $current, int $max = self::PAUSE_REASONS_MAX ): ?array {
		$ids = array();
		foreach ( $current as $reason ) {
			$ids[ $reason['label'] ] = $reason['id'];
		}
		$rows  = array();
		$lines = preg_split( '/\R/', $text );
		foreach ( false === $lines ? array() : $lines as $line ) {
			$label = self::reasonText( $line );
			if ( '' === $label ) {
				continue;
			}
			$rows[] = array(
				'id'    => $ids[ $label ] ?? strtolower( wp_generate_password( 8, false ) ),
				'label' => $label,
			);
		}
		return self::reasons( $rows, $max );
	}

	/**
	 * A reason's text: plain, on one line, at most
	 * {@see self::PAUSE_REASON_MAX} characters.
	 *
	 * @param string $text The text.
	 */
	private static function reasonText( string $text ): string {
		return trim( mb_substr( sanitize_text_field( $text ), 0, self::PAUSE_REASON_MAX ) );
	}

	/**
	 * The global wait target, in minutes (#206).
	 */
	public static function waitTarget(): int {
		return self::all()['wait_target'];
	}

	/**
	 * Whether an operator's console shows the new-ticket alert of a panel
	 * that shows the desk's queues (#547). Off until a manager turns it on.
	 */
	public static function consoleWake(): bool {
		return self::all()['console_wake'];
	}

	/**
	 * Whether the follow page asks for a satisfaction score (#221). Off until
	 * a manager turns it on.
	 */
	public static function survey(): bool {
		return self::all()['survey'];
	}

	/**
	 * The follow page's accent, `#rrggbb` (#518).
	 */
	public static function followAccent(): string {
		return self::all()['follow_accent'];
	}

	/**
	 * The admin's own dark mode, one of {@see self::DARK_MODES}.
	 */
	public static function darkMode(): string {
		return self::all()['dark_mode'];
	}

	/**
	 * Seconds between two writes of a device's "last seen" time.
	 */
	public static function seenInterval(): int {
		return self::all()['seen_interval'];
	}

	/**
	 * Tickets one issuer may issue per minute.
	 */
	public static function issueRate(): int {
		return self::all()['issue_rate'];
	}

	/**
	 * Bookings one issuer may make per hour (#305).
	 */
	public static function bookRate(): int {
		return self::all()['book_rate'];
	}

	/**
	 * Days a device may go unseen before the daily job revokes it.
	 */
	public static function revokeIdle(): int {
		return self::all()['revoke_idle'];
	}

	/**
	 * Minutes a panel's weather is kept before it is asked again (#225).
	 */
	public static function weatherMinutes(): int {
		return self::all()['weather_minutes'];
	}

	/**
	 * Whether panels show the abbreviated name by default; each panel can
	 * say otherwise.
	 */
	public static function panelNames(): bool {
		return self::all()['panel_names'];
	}

	/**
	 * The phrase a panel speaks a call with a desk, or empty for the
	 * translated default ({@see Voice::phrases()}).
	 */
	public static function callDesk(): string {
		return self::all()['call_desk'];
	}

	/**
	 * The phrase a panel speaks a call without a desk, or empty for the
	 * default.
	 */
	public static function callAlone(): string {
		return self::all()['call_alone'];
	}

	/**
	 * What a panel shows and says for the new-ticket alert (#545), or empty
	 * for the default.
	 */
	public static function wakeText(): string {
		return self::all()['wake_text'];
	}

	/**
	 * The highest content volume a chime volume allows: CONTENT_GAP points
	 * below it, within the content's range. The ranges meet the rule at both
	 * ends (a chime at 50 allows 30, at 100 allows 80).
	 *
	 * @param int $chime The chime volume, in percent.
	 */
	public static function contentCap( int $chime ): int {
		return max( self::CONTENT_VOLUME_MIN, min( self::CONTENT_VOLUME_MAX, $chime - self::CONTENT_GAP ) );
	}

	/**
	 * The volume of a call's chime, in percent; the voice plays at full
	 * scale (#320).
	 */
	public static function chimeVolume(): int {
		return self::all()['call_volume'];
	}

	/**
	 * The volume of the content (the music and the videos with sound), in
	 * percent.
	 */
	public static function contentVolume(): int {
		return self::all()['content_volume'];
	}

	/**
	 * The volume of the streams and embedded videos, in percent (#1015).
	 */
	public static function streamVolume(): int {
		return self::all()['stream_volume'];
	}

	/**
	 * The chime's address on this site, or empty for the drawn chime.
	 */
	public static function chime(): string {
		return self::all()['chime'];
	}

	/**
	 * The Media Library image a post without a featured image plays on a
	 * panel (#106), or 0 for the plugin's own.
	 */
	public static function postImage(): int {
		return self::all()['post_image'];
	}

	/**
	 * The Media Library image panels and issuers show as the logo (#152), or 0:
	 * the custom image while the source is {@see self::LOGO_CUSTOM}. The site's
	 * own (the theme's logo, then the site icon) shows otherwise, and the
	 * custom image stays stored, so switching back needs no new choice.
	 */
	public static function logo(): int {
		$all = self::all();
		return self::LOGO_CUSTOM === $all['logo_source'] ? $all['logo'] : 0;
	}

	/**
	 * Whether a panel's loading screen shows the logo panels show (#307),
	 * instead of WaitCast's own mark, the default.
	 */
	public static function loadingLogo(): bool {
		return self::all()['loading_logo'];
	}

	/**
	 * An attachment id that is a JPG, PNG or WebP image, the kinds a panel
	 * plays, or 0. A deleted attachment reads as 0, which is the built-in
	 * image.
	 *
	 * @param mixed $value The value.
	 */
	private static function image( mixed $value ): int {
		$id = is_numeric( $value ) ? (int) $value : 0;
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return 0;
		}
		return in_array( get_post_mime_type( $id ), Media::TYPES[ ContentItems::KIND_IMAGE ], true ) ? $id : 0;
	}

	/**
	 * A number held to its bounds, or the default when it is not a number.
	 *
	 * @param mixed $value   The value.
	 * @param int   $min     Lowest.
	 * @param int   $max     Highest.
	 * @param int   $fallback Used when the value is not numeric.
	 */
	private static function clamp( mixed $value, int $min, int $max, int $fallback ): int {
		return is_numeric( $value ) ? min( $max, max( $min, (int) $value ) ) : $fallback;
	}
}
