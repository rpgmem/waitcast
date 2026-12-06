<?php
/**
 * Brings the tables up to the code's schema.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

/**
 * Applies {@see Schema} on activation, and on any request whose stored
 * revision is behind the code's.
 *
 * The second path is the one that matters after an update: WordPress runs no
 * activation hook when it replaces a plugin's files, so a new table or column
 * would otherwise wait for someone to deactivate and reactivate the plugin.
 */
final class Migrator {

	/**
	 * The option holding the last {@see Schema::REVISION} applied.
	 */
	public const REVISION_OPTION = 'waitcast_schema_revision';

	/**
	 * Hook the check. `plugins_loaded` runs before `init`, so the tables
	 * exist before anything of the plugin reads them; default priority.
	 */
	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'maybeMigrate' ) );
	}

	/**
	 * Apply the schema when the stored revision is behind. One autoloaded
	 * option read on every request, and nothing else when it is current.
	 */
	public static function maybeMigrate(): void {
		if ( (int) get_option( self::REVISION_OPTION, 0 ) < Schema::REVISION ) {
			self::install();
		}
	}

	/**
	 * Apply the schema and record its revision. Also the activation hook.
	 */
	public static function install(): void {
		Schema::install();
		update_option( self::REVISION_OPTION, Schema::REVISION, true );
	}
}
