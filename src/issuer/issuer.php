<?php
/**
 * What a paired issuer shows and issues.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

use WaitCast\Follow\Page as FollowPage;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Services;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_Error;

/**
 * The issuer's two questions: what it may issue now, and issue one.
 *
 * A device issues only for its own location, at most {@see Settings::issueRate()}
 * tickets a minute, and only under a full name: two words or more of letters,
 * apostrophes and hyphens. The name rule belongs to the issuer's form, not to
 * {@see TicketService}, which the console and bookings call with other names.
 *
 * @phpstan-import-type Device from Devices
 * @phpstan-import-type Wait from Estimate
 */
final class Issuer {

	/**
	 * A full name: two words or more, each starting with a letter.
	 */
	public const NAME_PATTERN = "/^\\p{L}[\\p{L}'’-]*(?: \\p{L}[\\p{L}'’-]*)+$/u";

	/**
	 * Prefix of the transient that counts a device's tickets in the current
	 * minute; the device id follows.
	 */
	public const RATE_PREFIX = 'waitcast_issue_';

	/**
	 * What the issuer shows: its location, whether it issues now and, when
	 * not, when it next does, and each active service with the wait for each
	 * type.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param int                  $now    The moment, Unix UTC seconds.
	 * @return array{location: array{id: int, name: string}|null, issuing: bool, next_opening: int|null, services: list<array{id: int, name: string, waits: array{general: Wait, priority: Wait}}>}
	 */
	public static function state( array $device, int $now ): array {
		$location = Locations::find( $device['location_id'] );
		if ( null === $location || ! $location['active'] ) {
			return array(
				'location'     => null,
				'issuing'      => false,
				'next_opening' => null,
				'services'     => array(),
			);
		}
		$id       = (int) $location['id'];
		$issuing  = OpeningHours::issuing( $id, $now );
		$services = array();
		foreach ( Services::where(
			array(
				'location_id' => $id,
				'active'      => true,
			),
			'position'
		) as $row ) {
			$service    = self::service( $row );
			$services[] = array(
				'id'    => $service['id'],
				'name'  => (string) $row['name'],
				'waits' => array(
					TicketService::TYPE_GENERAL  => Estimate::wait( $service, TicketService::TYPE_GENERAL, $now ),
					TicketService::TYPE_PRIORITY => Estimate::wait( $service, TicketService::TYPE_PRIORITY, $now ),
				),
			);
		}
		return array(
			'location'     => array(
				'id'   => $id,
				'name' => (string) $location['name'],
			),
			'issuing'      => $issuing,
			'next_opening' => $issuing ? null : OpeningHours::nextOpening( $id, $now ),
			'services'     => $services,
		);
	}

	/**
	 * Issue a ticket from the issuer.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @phpstan-param Device $device
	 * @param int                  $service Service id.
	 * @param string               $type    `general` or `priority`.
	 * @param string               $name    The full name typed.
	 * @param int                  $now     The moment, Unix UTC seconds.
	 * @return array{code: string, type: string, service: string, ahead: int, minutes: int|null, follow: string}|WP_Error
	 */
	public static function issue( array $device, int $service, string $type, string $name, int $now ): array|WP_Error {
		if ( ! self::withinRate( $device['id'], $now ) ) {
			return new WP_Error( 'waitcast_rate_limited', __( 'Wait a moment before issuing another ticket.', 'waitcast' ), array( 'status' => 429 ) );
		}
		$row = Services::find( $service );
		if ( null === $row || (int) $row['location_id'] !== $device['location_id'] ) {
			return new WP_Error( 'waitcast_unavailable', __( 'This service is not available.', 'waitcast' ), array( 'status' => 400 ) );
		}
		if ( ! self::fullName( $name ) ) {
			return new WP_Error( 'waitcast_name_invalid', __( 'Type your full name, with at least a first and a last name.', 'waitcast' ), array( 'status' => 400 ) );
		}

		$issued = TicketService::issue( $service, $type, $name, TicketService::SOURCE_ISSUER, array( 'source_ref' => 'device:' . $device['id'] ), $now );
		if ( $issued instanceof WP_Error ) {
			$issued->add_data( array( 'status' => 'waitcast_db' === $issued->get_error_code() ? 500 : 400 ) );
			return $issued;
		}
		$ticket = $issued['ticket'];
		$wait   = Estimate::wait( self::service( $row ), $ticket['type'], $now, $ticket['id'] );
		return array(
			'code'    => $ticket['code'],
			'type'    => $ticket['type'],
			'service' => (string) $row['name'],
			'ahead'   => $wait['ahead'],
			'minutes' => $wait['minutes'],
			'follow'  => FollowPage::url( $issued['token'] ),
		);
	}

	/**
	 * Whether a name is a full name, once cleaned as a ticket keeps it.
	 *
	 * @param string $name The name as typed.
	 */
	public static function fullName( string $name ): bool {
		return 1 === preg_match( self::NAME_PATTERN, TicketService::cleanName( $name ) );
	}

	/**
	 * Count one attempt for a device, and whether it is within the minute's
	 * limit. Every attempt counts, a refused one too, so a device cannot probe
	 * names faster than it could issue.
	 *
	 * @param int $device Device id.
	 * @param int $now    The moment, Unix UTC seconds.
	 */
	private static function withinRate( int $device, int $now ): bool {
		$key    = self::RATE_PREFIX . $device;
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= MINUTE_IN_SECONDS ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $key, $window, MINUTE_IN_SECONDS );
		return $window['count'] <= Settings::issueRate();
	}

	/**
	 * The columns of a service row the estimate reads.
	 *
	 * @param array<string, mixed> $row The service row.
	 * @return array{id: int, location_id: int, queue_id: int}
	 */
	private static function service( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'location_id' => (int) $row['location_id'],
			'queue_id'    => (int) $row['queue_id'],
		);
	}
}
