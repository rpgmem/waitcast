<?php
/**
 * Keeps the service on the panels saved before #589.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Model\Devices;

/**
 * The one-shot step of schema revision 50 (#589). Until then every panel
 * printed the service on the call and the next list; the switch that
 * came with the revision is off for a new panel, so each panel that
 * already existed stores it on, and nothing changes on its screen.
 *
 * It runs from {@see Migrator::install()} only on an install whose stored
 * revision is below 50 and above 0, so a fresh install skips it and a
 * panel turned off after the update is never turned on again.
 */
final class ShowServiceMigration {

	/**
	 * The revision that brought the step.
	 */
	public const REVISION = 50;

	/**
	 * Turn the service on for the panels, when the install comes from
	 * before the revision.
	 *
	 * @param int $from The revision stored before this install.
	 * @return int How many panels it was turned on for.
	 */
	public static function run( int $from ): int {
		if ( $from <= 0 || $from >= self::REVISION ) {
			return 0;
		}
		$moved = 0;
		foreach ( Devices::where( array( 'kind' => Devices::KIND_PANEL ) ) as $panel ) {
			$stored = is_string( $panel['settings'] ) ? json_decode( $panel['settings'], true ) : null;
			$stored = is_array( $stored ) ? $stored : array();
			if ( array_key_exists( 'show_service', $stored ) ) {
				continue;
			}
			$stored['show_service'] = true;
			if ( true === Devices::update( (int) $panel['id'], array( 'settings' => (string) wp_json_encode( $stored ) ) ) ) {
				++$moved;
			}
		}
		return $moved;
	}
}
