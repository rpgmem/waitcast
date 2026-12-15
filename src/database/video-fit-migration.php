<?php
/**
 * Moves the videos saved before #494 onto the blurred background.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Model\ContentItems;

/**
 * The one-shot step of schema revision 40 (#494). Until then a video could
 * only play whole, with bars (`contain`, the one value the model allowed),
 * so no stored video chose it: every one moves to `blur`, the new default.
 * Images keep what they chose.
 *
 * It runs from {@see Migrator::install()} only on an install whose stored
 * revision is below 40 and above 0, so a fresh install skips it and a video
 * set back to Whole after the update is never moved again.
 */
final class VideoFitMigration {

	/**
	 * The revision that brought the step.
	 */
	public const REVISION = 40;

	/**
	 * Move the videos, when the install comes from before the revision.
	 *
	 * @param int $from The revision stored before this install.
	 * @return int How many videos moved.
	 */
	public static function run( int $from ): int {
		global $wpdb;
		if ( $from <= 0 || $from >= self::REVISION ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a one-shot write that retires its cache below.
		$moved = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET image_fit = %s WHERE kind = %s AND image_fit = %s',
				Schema::table( Schema::CONTENT ),
				ContentItems::FIT_BLUR,
				ContentItems::KIND_VIDEO,
				ContentItems::FIT_CONTAIN
			)
		);
		wp_cache_set_last_changed( TableRepository::CACHE_GROUP . ':' . Schema::CONTENT );
		return (int) $moved;
	}
}
