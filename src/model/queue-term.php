<?php
/**
 * What a location calls its queues.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

/**
 * The name a location gives its queues (#583): Queue by default, or Sector,
 * Department or Area, chosen per location from this closed list.
 *
 * A free text would break the languages that agree an article or an
 * adjective with the noun ("Nova fila", "Novo setor"), so each term carries
 * its short labels written whole, each one its own source string. Only the
 * labels that name the unit change: "queue" as the waiting line ("back in
 * the queue"), the long help texts, the documentation and the screens that
 * span locations keep the word Queue.
 */
final class QueueTerm {

	public const QUEUE      = 'queue';
	public const SECTOR     = 'sector';
	public const DEPARTMENT = 'department';
	public const AREA       = 'area';

	/**
	 * The terms, in the order the select lists them.
	 */
	public const VALUES = array( self::QUEUE, self::SECTOR, self::DEPARTMENT, self::AREA );

	/**
	 * The keys the console reads from its state, the rest being the admin's.
	 */
	public const CONSOLE = array( 'closeTitle', 'closed', 'isClosed', 'noneOpen', 'which', 'closeNote' );

	/**
	 * The keys the issuer reads from its state (#585).
	 */
	public const ISSUER = array( 'ask' );

	/**
	 * The location's term, Queue when it has none or an unknown one.
	 *
	 * @param array<string, mixed>|null $location The location row.
	 */
	public static function of( ?array $location ): string {
		$term = (string) ( $location['queue_term'] ?? self::QUEUE );
		return in_array( $term, self::VALUES, true ) ? $term : self::QUEUE;
	}

	/**
	 * The term of a location by its id.
	 *
	 * @param int $location The location.
	 */
	public static function ofLocation( int $location ): string {
		return self::of( Locations::find( $location ) );
	}

	/**
	 * One label of a term.
	 *
	 * @param string $term The term.
	 * @param string $key  The label's key, one of {@see self::labels()}'s.
	 */
	public static function text( string $term, string $key ): string {
		return self::labels( $term )[ $key ] ?? '';
	}

	/**
	 * The labels the console reads, for its state.
	 *
	 * @param string $term The term.
	 * @return array<string, string>
	 */
	public static function console( string $term ): array {
		return array_intersect_key( self::labels( $term ), array_flip( self::CONSOLE ) );
	}

	/**
	 * The labels the issuer reads (#585).
	 *
	 * @param string $term The term.
	 * @return array<string, string>
	 */
	public static function issuer( string $term ): array {
		return array_intersect_key( self::labels( $term ), array_flip( self::ISSUER ) );
	}

	/**
	 * Every label of a term, each the same set of keys.
	 *
	 * @param string $term The term.
	 * @return array<string, string>
	 */
	public static function labels( string $term ): array {
		switch ( $term ) {
			case self::SECTOR:
				return array(
					'name'       => __( 'Sector', 'waitcast' ),
					'tab'        => __( 'Sectors and services', 'waitcast' ),
					'saved'      => __( 'Sectors and services saved.', 'waitcast' ),
					'add'        => __( 'Add a sector', 'waitcast' ),
					'new'        => __( 'New sector', 'waitcast' ),
					'delete'     => __( 'Delete sector', 'waitcast' ),
					/* translators: %s: the sector's name. */
					'heading'    => __( 'Sector: %s', 'waitcast' ),
					'whoServes'  => __( 'Who serves this sector', 'waitcast' ),
					'every'      => __( 'All sectors', 'waitcast' ),
					'none'       => __( 'This location has no sector. Add one below; a service waits in a sector.', 'waitcast' ),
					'empty'      => __( 'No service waits in this sector yet.', 'waitcast' ),
					'thin'       => __( 'Some sectors are thinly covered', 'waitcast' ),
					'open'       => __( 'Open Sectors and services', 'waitcast' ),
					'shown'      => __( 'Sectors shown', 'waitcast' ),
					'panelNone'  => __( 'This location has no sector yet.', 'waitcast' ),
					'panelAll'   => __( 'With none on the right, the panel shows every sector of its location.', 'waitcast' ),
					'issued'     => __( 'Sectors this issuer issues for', 'waitcast' ),
					'issuerAll'  => __( 'With none on the right, the issuer offers every sector of its location. Its screen offers only the services of the ones on the right, and the site refuses a ticket for any other.', 'waitcast' ),
					'closeTitle' => __( 'Close the sector\'s day', 'waitcast' ),
					/* translators: %s: the sector's name. */
					'closed'     => __( 'Day of the sector %s closed', 'waitcast' ),
					/* translators: %s: the names of the sectors, separated by commas. */
					'isClosed'   => __( 'The day of the sector %s is closed', 'waitcast' ),
					'noneOpen'   => __( 'Every sector of this desk is closed for the day.', 'waitcast' ),
					'which'      => __( 'Which sector', 'waitcast' ),
					'ask'        => __( 'Which sector will serve you?', 'waitcast' ),
					/* translators: %d: seconds. */
					'closeNote'  => __( 'Issuing and calling stop at once for this sector. For %d seconds you can undo it.', 'waitcast' ),
				);
			case self::DEPARTMENT:
				return array(
					'name'       => __( 'Department', 'waitcast' ),
					'tab'        => __( 'Departments and services', 'waitcast' ),
					'saved'      => __( 'Departments and services saved.', 'waitcast' ),
					'add'        => __( 'Add a department', 'waitcast' ),
					'new'        => __( 'New department', 'waitcast' ),
					'delete'     => __( 'Delete department', 'waitcast' ),
					/* translators: %s: the department's name. */
					'heading'    => __( 'Department: %s', 'waitcast' ),
					'whoServes'  => __( 'Who serves this department', 'waitcast' ),
					'every'      => __( 'All departments', 'waitcast' ),
					'none'       => __( 'This location has no department. Add one below; a service waits in a department.', 'waitcast' ),
					'empty'      => __( 'No service waits in this department yet.', 'waitcast' ),
					'thin'       => __( 'Some departments are thinly covered', 'waitcast' ),
					'open'       => __( 'Open Departments and services', 'waitcast' ),
					'shown'      => __( 'Departments shown', 'waitcast' ),
					'panelNone'  => __( 'This location has no department yet.', 'waitcast' ),
					'panelAll'   => __( 'With none on the right, the panel shows every department of its location.', 'waitcast' ),
					'issued'     => __( 'Departments this issuer issues for', 'waitcast' ),
					'issuerAll'  => __( 'With none on the right, the issuer offers every department of its location. Its screen offers only the services of the ones on the right, and the site refuses a ticket for any other.', 'waitcast' ),
					'closeTitle' => __( 'Close the department\'s day', 'waitcast' ),
					/* translators: %s: the department's name. */
					'closed'     => __( 'Day of the department %s closed', 'waitcast' ),
					/* translators: %s: the names of the departments, separated by commas. */
					'isClosed'   => __( 'The day of the department %s is closed', 'waitcast' ),
					'noneOpen'   => __( 'Every department of this desk is closed for the day.', 'waitcast' ),
					'which'      => __( 'Which department', 'waitcast' ),
					'ask'        => __( 'Which department will serve you?', 'waitcast' ),
					/* translators: %d: seconds. */
					'closeNote'  => __( 'Issuing and calling stop at once for this department. For %d seconds you can undo it.', 'waitcast' ),
				);
			case self::AREA:
				return array(
					'name'       => __( 'Area', 'waitcast' ),
					'tab'        => __( 'Areas and services', 'waitcast' ),
					'saved'      => __( 'Areas and services saved.', 'waitcast' ),
					'add'        => __( 'Add an area', 'waitcast' ),
					'new'        => __( 'New area', 'waitcast' ),
					'delete'     => __( 'Delete area', 'waitcast' ),
					/* translators: %s: the area's name. */
					'heading'    => __( 'Area: %s', 'waitcast' ),
					'whoServes'  => __( 'Who serves this area', 'waitcast' ),
					'every'      => __( 'All areas', 'waitcast' ),
					'none'       => __( 'This location has no area. Add one below; a service waits in an area.', 'waitcast' ),
					'empty'      => __( 'No service waits in this area yet.', 'waitcast' ),
					'thin'       => __( 'Some areas are thinly covered', 'waitcast' ),
					'open'       => __( 'Open Areas and services', 'waitcast' ),
					'shown'      => __( 'Areas shown', 'waitcast' ),
					'panelNone'  => __( 'This location has no area yet.', 'waitcast' ),
					'panelAll'   => __( 'With none on the right, the panel shows every area of its location.', 'waitcast' ),
					'issued'     => __( 'Areas this issuer issues for', 'waitcast' ),
					'issuerAll'  => __( 'With none on the right, the issuer offers every area of its location. Its screen offers only the services of the ones on the right, and the site refuses a ticket for any other.', 'waitcast' ),
					'closeTitle' => __( 'Close the area\'s day', 'waitcast' ),
					/* translators: %s: the area's name. */
					'closed'     => __( 'Day of the area %s closed', 'waitcast' ),
					/* translators: %s: the names of the areas, separated by commas. */
					'isClosed'   => __( 'The day of the area %s is closed', 'waitcast' ),
					'noneOpen'   => __( 'Every area of this desk is closed for the day.', 'waitcast' ),
					'which'      => __( 'Which area', 'waitcast' ),
					'ask'        => __( 'Which area will serve you?', 'waitcast' ),
					/* translators: %d: seconds. */
					'closeNote'  => __( 'Issuing and calling stop at once for this area. For %d seconds you can undo it.', 'waitcast' ),
				);
			default:
				return array(
					'name'       => __( 'Queue', 'waitcast' ),
					'tab'        => __( 'Queues and services', 'waitcast' ),
					'saved'      => __( 'Queues and services saved.', 'waitcast' ),
					'add'        => __( 'Add a queue', 'waitcast' ),
					'new'        => __( 'New queue', 'waitcast' ),
					'delete'     => __( 'Delete queue', 'waitcast' ),
					/* translators: %s: the queue's name. */
					'heading'    => __( 'Queue: %s', 'waitcast' ),
					'whoServes'  => __( 'Who serves this queue', 'waitcast' ),
					'every'      => __( 'All queues', 'waitcast' ),
					'none'       => __( 'This location has no queue. Add one below; a service waits in a queue.', 'waitcast' ),
					'empty'      => __( 'No service waits in this queue yet.', 'waitcast' ),
					'thin'       => __( 'Some queues are thinly covered', 'waitcast' ),
					'open'       => __( 'Open Queues and services', 'waitcast' ),
					'shown'      => __( 'Queues shown', 'waitcast' ),
					'panelNone'  => __( 'This location has no queue yet.', 'waitcast' ),
					'panelAll'   => __( 'With none on the right, the panel shows every queue of its location.', 'waitcast' ),
					'issued'     => __( 'Queues this issuer issues for', 'waitcast' ),
					'issuerAll'  => __( 'With none on the right, the issuer offers every queue of its location. Its screen offers only the services of the ones on the right, and the site refuses a ticket for any other.', 'waitcast' ),
					'closeTitle' => __( 'Close the queue\'s day', 'waitcast' ),
					/* translators: %s: the queue's name. */
					'closed'     => __( 'Day of the queue %s closed', 'waitcast' ),
					/* translators: %s: the names of the queues, separated by commas. */
					'isClosed'   => __( 'The day of the queue %s is closed', 'waitcast' ),
					'noneOpen'   => __( 'Every queue of this desk is closed for the day.', 'waitcast' ),
					'which'      => __( 'Which queue', 'waitcast' ),
					'ask'        => __( 'Which queue will serve you?', 'waitcast' ),
					/* translators: %d: seconds. */
					'closeNote'  => __( 'Issuing and calling stop at once for this queue. For %d seconds you can undo it.', 'waitcast' ),
				);
		}
	}
}
