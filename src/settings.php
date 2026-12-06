<?php
/**
 * The plugin's settings.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast;

/**
 * The settings that are not part of a location's configuration, in one
 * option. Every value is clamped on the way in and on the way out, so a value
 * written by hand or by an older version cannot reach the code out of range.
 *
 * @phpstan-type Values array{seen_interval: int, issue_rate: int, panel_names: bool}
 */
final class Settings {

	/**
	 * The option holding every setting.
	 */
	public const OPTION = 'waitcast_settings';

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
	 * The default value of each setting.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'seen_interval' => self::SEEN_INTERVAL_MIN,
			'issue_rate'    => self::ISSUE_RATE_DEFAULT,
			'panel_names'   => false,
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
			'panel_names'   => isset( $values['panel_names'] ) ? in_array( $values['panel_names'], array( true, 1, '1', 'on' ), true ) : $defaults['panel_names'],
		);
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
	 * Whether panels show the abbreviated name by default; each panel can
	 * say otherwise.
	 */
	public static function panelNames(): bool {
		return self::all()['panel_names'];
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
