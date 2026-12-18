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
	 * Apply the schema, run the one-shot steps a revision brings, and record
	 * the revision. Also the activation hook.
	 */
	public static function install(): void {
		$from = (int) get_option( self::REVISION_OPTION, 0 );
		// Revision 41 (#502): the keys dbDelta cannot change go first.
		PriorityTiersMigration::before();
		// Revision 45 (#577): the hours' key names the queue.
		QueueHoursMigration::before();
		Schema::install();
		// Revision 30 (#365): the call order leaves the queues and locations.
		CallOrderMigration::run();
		// Revision 40 (#494): the videos move onto the blurred background.
		VideoFitMigration::run( $from );
		// Revision 41 (#502): one letter per service, waiting tickets on the last level.
		PriorityTiersMigration::run( $from );
		// Revision 44 (#569): every queue has a sector code.
		SectorCodeMigration::run();
		// Revision 47 (#581): a desk serves each service in its own way.
		DeskServicesMigration::run();
		// Revision 50 (#589): the panels that existed keep the service.
		ShowServiceMigration::run( $from );
		update_option( self::REVISION_OPTION, Schema::REVISION, true );
	}
}
