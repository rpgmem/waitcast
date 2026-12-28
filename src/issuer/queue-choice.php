<?php
/**
 * The queues an issuer issues for.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Model\Devices;
use WaitCast\Model\Queues;
use WP_Error;

/**
 * An issuer's queues (#799): the queues of its location whose services it
 * offers and issues for.
 *
 * Kept as `queues` in the device's `settings` JSON, the key a panel keeps its
 * own in. An empty list is every queue of the location, which is how every
 * issuer behaved before, so an issuer never saved offers them all.
 *
 * @phpstan-import-type Device from Devices
 */
final class QueueChoice {

	/**
	 * The settings key, and the field the form posts.
	 */
	public const KEY = 'queues';

	/**
	 * The queues an issuer chose, read leniently; empty for every queue.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @return list<int>
	 */
	public static function of( array $device ): array {
		$stored = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		$queues = is_array( $stored ) && is_array( $stored[ self::KEY ] ?? null ) ? $stored[ self::KEY ] : array();
		return array_values( array_unique( array_filter( array_map( 'intval', $queues ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * Whether an issuer issues for a queue.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @param int                  $queue  The queue.
	 */
	public static function serves( array $device, int $queue ): bool {
		$chosen = self::of( $device );
		return array() === $chosen || in_array( $queue, $chosen, true );
	}

	/**
	 * The queues of a location, id => name, in their order.
	 *
	 * @param int $location The location.
	 * @return array<int, string>
	 */
	public static function offered( int $location ): array {
		$queues = array();
		foreach ( Queues::where( array( 'location_id' => $location ), 'position' ) as $queue ) {
			$queues[ (int) $queue['id'] ] = (string) $queue['name'];
		}
		return $queues;
	}

	/**
	 * Save an issuer's queues, keeping whatever else its settings hold. Each
	 * must be a queue of the issuer's location.
	 *
	 * @param int             $id     The device's id.
	 * @param array<int, int> $queues The queues; empty for every queue.
	 * @return true|WP_Error
	 */
	public static function save( int $id, array $queues ): true|WP_Error {
		$device = Devices::active( $id, Devices::KIND_ISSUER );
		if ( null === $device ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$offered = self::offered( $device['location_id'] );
		foreach ( $queues as $queue ) {
			if ( ! isset( $offered[ $queue ] ) ) {
				return self::invalid();
			}
		}
		$stored              = is_string( $device['settings'] ) ? json_decode( $device['settings'], true ) : null;
		$stored              = is_array( $stored ) ? $stored : array();
		$stored[ self::KEY ] = array_values( array_unique( $queues ) );
		return Devices::update( $id, array( 'settings' => Devices::encodeSettings( $stored ) ) );
	}

	/**
	 * The refusal of a queue that is not the location's.
	 */
	public static function invalid(): WP_Error {
		return new WP_Error( 'waitcast_queues_invalid', __( 'Choose only queues of this issuer\'s location.', 'waitcast' ), array( 'status' => 400 ) );
	}

	/**
	 * The refusal of a service whose queue the issuer does not issue for.
	 * 400, like a service of another location.
	 */
	public static function refused(): WP_Error {
		return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 400 ) );
	}
}
