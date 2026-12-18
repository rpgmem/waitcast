<?php
/**
 * Whether a location's tickets name their sector, and which one.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Model\Queues;
use WaitCast\Model\Services;

/**
 * A location where more than one queue has an active service (#591) tells
 * the person which sector their ticket is in and where it is: the issued
 * ticket, the follow page and the forward at a desk say the queue's name
 * and its place, and the code shows its sector as the panel calls it. A
 * location of one queue says neither, because there is nothing to tell
 * apart.
 */
final class Sectors {

	/**
	 * Whether more than one queue of a location has an active service.
	 *
	 * @param int $location Location id.
	 */
	public static function several( int $location ): bool {
		$queues = array();
		foreach ( Services::where(
			array(
				'location_id' => $location,
				'active'      => true,
			)
		) as $service ) {
			$queues[ (int) $service['queue_id'] ] = true;
			if ( count( $queues ) > 1 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A queue's name and place as the person reads them; '' for both when
	 * the queue is gone.
	 *
	 * @param int $queue Queue id.
	 * @return array{name: string, place: string}
	 */
	public static function of( int $queue ): array {
		$row = Queues::find( $queue );
		return array(
			'name'  => null === $row ? '' : (string) $row['name'],
			'place' => null === $row ? '' : (string) $row['place'],
		);
	}
}
