<?php
/**
 * A clean asset queue for each test.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Support;

/**
 * Puts fresh `$wp_scripts` and `$wp_styles` in place (#587).
 *
 * Emptying `queue` by assignment is not enough: `WP_Dependencies` caches
 * every queued handle and its dependencies privately, and only `enqueue()`
 * and `dequeue()` clear that cache. A handle a previous test enqueued then
 * still answers `wp_style_is( $handle, 'enqueued' )` with an empty queue.
 */
final class AssetQueues {

	/**
	 * Empty queues with nothing printed, keeping what was registered unless
	 * told otherwise.
	 *
	 * @param bool $keep_registered Keep the registered handles.
	 */
	public static function reset( bool $keep_registered = true ): void {
		$scripts = new \WP_Scripts();
		$styles  = new \WP_Styles();
		if ( $keep_registered ) {
			$scripts->registered = wp_scripts()->registered;
			$styles->registered  = wp_styles()->registered;
		} else {
			$scripts->registered = array();
			$styles->registered  = array();
		}
		$GLOBALS['wp_scripts'] = $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts from its own asset queues.
		$GLOBALS['wp_styles']  = $styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- each test starts from its own asset queues.
	}
}
