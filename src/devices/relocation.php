<?php
/**
 * Moving a device to another location.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Devices;

use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * Move an issuer or a panel to another location (#799), from its
 * configuration screen, without pairing it again.
 *
 * The device's key stays: it identifies the device, and the location is read
 * on the server at every request, so the move takes effect at the next one.
 * Its queue choice is cleared, because queues belong to a location, and a
 * panel leaves its sync group, whose members share one location. Every other
 * setting stays. Tickets and access records already written keep the
 * location they were written at.
 */
final class Relocation {

	/**
	 * Move an active device; staying put changes nothing.
	 *
	 * @param int $id       The device's id.
	 * @param int $location The location it moves to.
	 * @return true|WP_Error
	 */
	public static function move( int $id, int $location ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_device', __( 'This device is not active.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( null === Locations::find( $location ) ) {
			return self::invalid();
		}
		if ( $location === $device['location_id'] ) {
			return true;
		}
		$stored = is_string( $device['settings'] ) ? json_decode( $device['settings'], true ) : null;
		$stored = is_array( $stored ) ? $stored : array();
		if ( array_key_exists( 'queues', $stored ) ) {
			$stored['queues'] = array();
		}
		return Devices::update(
			$id,
			array(
				'location_id'   => $location,
				'settings'      => array() === $stored ? $device['settings'] : Devices::encodeSettings( $stored ),
				'sync_group_id' => null,
			)
		);
	}

	/**
	 * The refusal of a location that does not exist.
	 */
	public static function invalid(): WP_Error {
		return new WP_Error( 'waitcast_location_invalid', __( 'Choose one of the locations.', 'waitcast' ), array( 'status' => 400 ) );
	}
}
