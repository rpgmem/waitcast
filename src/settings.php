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
 * @phpstan-type Values array{seen_interval: int, issue_rate: int, revoke_idle: int, panel_names: bool, call_desk: string, call_alone: string, chime: string, post_image: int, dark_mode: string, logo: int, logo_source: string}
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
	 * Bounds and default of the days a device may go unseen before the daily
	 * job revokes it (#78).
	 */
	public const REVOKE_IDLE_MIN     = 1;
	public const REVOKE_IDLE_MAX     = 30;
	public const REVOKE_IDLE_DEFAULT = 7;

	/**
	 * The default value of each setting.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'seen_interval' => self::SEEN_INTERVAL_MIN,
			'issue_rate'    => self::ISSUE_RATE_DEFAULT,
			'revoke_idle'   => self::REVOKE_IDLE_DEFAULT,
			'panel_names'   => false,
			'call_desk'     => '',
			'call_alone'    => '',
			'chime'         => '',
			'post_image'    => 0,
			'dark_mode'     => 'off',
			'logo'          => 0,
			'logo_source'   => self::LOGO_SITE,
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
		return array(
			'seen_interval' => self::clamp( $values['seen_interval'] ?? null, self::SEEN_INTERVAL_MIN, self::SEEN_INTERVAL_MAX, $defaults['seen_interval'] ),
			'issue_rate'    => self::clamp( $values['issue_rate'] ?? null, self::ISSUE_RATE_MIN, self::ISSUE_RATE_MAX, $defaults['issue_rate'] ),
			'revoke_idle'   => self::clamp( $values['revoke_idle'] ?? null, self::REVOKE_IDLE_MIN, self::REVOKE_IDLE_MAX, $defaults['revoke_idle'] ),
			'panel_names'   => isset( $values['panel_names'] ) ? in_array( $values['panel_names'], array( true, 1, '1', 'on' ), true ) : $defaults['panel_names'],
			'call_desk'     => Voice::phrase( $values['call_desk'] ?? '' ),
			'call_alone'    => Voice::phrase( $values['call_alone'] ?? '' ),
			'chime'         => Voice::local( $values['chime'] ?? '' ),
			'post_image'    => self::image( $values['post_image'] ?? 0 ),
			'dark_mode'     => in_array( $values['dark_mode'] ?? null, self::DARK_MODES, true ) ? (string) $values['dark_mode'] : $defaults['dark_mode'],
			'logo'          => self::image( $values['logo'] ?? 0 ),
			'logo_source'   => in_array( $values['logo_source'] ?? null, self::LOGO_SOURCES, true ) ? (string) $values['logo_source'] : $defaults['logo_source'],
		);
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
	 * Days a device may go unseen before the daily job revokes it.
	 */
	public static function revokeIdle(): int {
		return self::all()['revoke_idle'];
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
