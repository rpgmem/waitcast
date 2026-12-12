<?php
/**
 * Services.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Queue\Tickets;
use WaitCast\Settings;
use WP_Error;

/**
 * What a person comes for. A ticket's code is the service's prefix for its
 * type (general or priority) followed by the location's number of the day.
 */
final class Services extends TableRepository {

	protected const TABLE = Schema::SERVICES;

	protected const COLUMNS = array(
		'location_id'      => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'queue_id'         => array(
			'type' => 'int',
			'ref'  => Queues::class,
		),
		'name'             => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'prefix_general'   => array(
			'type'    => 'string',
			'max'     => 3,
			'pattern' => '/^[A-Z]{1,3}$/',
			'default' => 'A',
		),
		'prefix_priority'  => array(
			'type'    => 'string',
			'max'     => 3,
			'pattern' => '/^[A-Z]{1,3}$/',
			'default' => 'P',
		),
		'position'         => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
		'active'           => array(
			'type'    => 'bool',
			'default' => true,
		),
		// A booking source's calendar, `<source>:<calendar>` (#56), or ''.
		'booking_calendar' => array(
			'type'    => 'string',
			'max'     => 61,
			'pattern' => '/^(?:[a-z0-9_]{1,20}:[A-Za-z0-9_-]{1,40})?$/',
			'default' => '',
		),
		// Minutes a ticket may wait for its call and count as within target
		// in the reports (#206); 0 follows the global setting.
		'wait_target'      => array(
			'type'    => 'int',
			'range'   => array( 0, Settings::WAIT_TARGET_MAX ),
			'default' => 0,
		),
		// The colour of its tickets' card on the panels (#345), `#rrggbb`
		// in lowercase, or '' for the panel's own accent.
		'card_color'       => array(
			'type'    => 'string',
			'max'     => 7,
			'pattern' => '/^(?:#[0-9a-f]{6})?$/',
			'default' => '',
		),
	);

	/**
	 * The card colours the Services tab offers as swatches (#345), slug =>
	 * colour; any other `#rrggbb` is chosen with the colour field. The slug
	 * names the swatch's class in assets/css/admin.css, which paints it.
	 */
	public const CARD_COLORS = array(
		'blue'   => '#1d4ed8',
		'teal'   => '#0f766e',
		'green'  => '#15803d',
		'purple' => '#7e22ce',
		'pink'   => '#be185d',
		'red'    => '#b91c1c',
		'orange' => '#f97316',
		'yellow' => '#facc15',
		'slate'  => '#475569',
	);

	/**
	 * A swatch's name, as a person reads it.
	 *
	 * @param string $slug A key of {@see CARD_COLORS}.
	 */
	public static function cardColorName( string $slug ): string {
		return match ( $slug ) {
			'blue'   => __( 'Blue', 'waitcast' ),
			'teal'   => __( 'Teal', 'waitcast' ),
			'green'  => __( 'Green', 'waitcast' ),
			'purple' => __( 'Purple', 'waitcast' ),
			'pink'   => __( 'Pink', 'waitcast' ),
			'red'    => __( 'Red', 'waitcast' ),
			'orange' => __( 'Orange', 'waitcast' ),
			'yellow' => __( 'Yellow', 'waitcast' ),
			default  => __( 'Slate', 'waitcast' ),
		};
	}

	/**
	 * Delete a service no desk is narrowed to and no ticket of which waits
	 * today. Its daily figures stay; switching it off keeps it from the issuer
	 * without either condition.
	 *
	 * @param int $id Service id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		$row = self::find( $id );
		if ( null === $row ) {
			return parent::delete( $id );
		}
		if ( Desks::where( array( 'service_id' => $id ) ) ) {
			return new WP_Error( 'waitcast_in_use', __( 'A desk serves only this service, or takes it first. Change that desk first, or switch the service off.', 'waitcast' ) );
		}
		if ( Tickets::waitingFor( array( (int) $row['queue_id'] ), LocationDay::day( (int) $row['location_id'], time() ), array( 'service_id' => $id ) )['total'] > 0 ) {
			return new WP_Error( 'waitcast_in_use', __( 'Tickets of this service still wait today. Switch it off now and delete it tomorrow.', 'waitcast' ) );
		}
		return parent::delete( $id );
	}

	/**
	 * The queue belongs to the service's location.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		$queue = Queues::find( (int) $row['queue_id'] );
		if ( null === $queue || $queue['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'queue_id' );
		}
		return null;
	}
}
