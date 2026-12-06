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
 * @phpstan-type Values array{seen_interval: int}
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
	 * The default value of each setting.
	 *
	 * @return Values
	 */
	public static function defaults(): array {
		return array(
			'seen_interval' => self::SEEN_INTERVAL_MIN,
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
		$interval = $values['seen_interval'] ?? null;
		return array(
			'seen_interval' => is_numeric( $interval ) ? min( self::SEEN_INTERVAL_MAX, max( self::SEEN_INTERVAL_MIN, (int) $interval ) ) : $defaults['seen_interval'],
		);
	}

	/**
	 * Seconds between two writes of a device's "last seen" time.
	 */
	public static function seenInterval(): int {
		return self::all()['seen_interval'];
	}
}
