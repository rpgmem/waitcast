<?php
/**
 * Gives every queue a sector code.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WaitCast\Model\Queues;

/**
 * The step of schema revision 44 (#569): every queue without a sector code
 * takes the one suggested from its name ({@see Queues::suggest()}), so a
 * location switched to sector codes finds every queue ready. It runs on
 * every install, and only touches queues that still have none, so running
 * it again changes nothing.
 */
final class SectorCodeMigration {

	/**
	 * Give each queue without a code its suggested one.
	 *
	 * @return int How many queues took a code.
	 */
	public static function run(): int {
		$done = 0;
		foreach ( Queues::where() as $queue ) {
			if ( '' !== $queue['code'] ) {
				continue;
			}
			$code = Queues::suggest( $queue['name'], $queue['location_id'], $queue['id'] );
			if ( true === Queues::update( $queue['id'], array( 'code' => $code ) ) ) {
				++$done;
			}
		}
		return $done;
	}
}
