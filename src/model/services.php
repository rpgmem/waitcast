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
use WaitCast\Color;

/**
 * What a person comes for. Under Per service, a ticket's code is the
 * service's one letter (`prefix_general`, unique among the services of its
 * location) followed by the location's number of the day; a priority
 * ticket's code opens with its level's letter first (`SA001`,
 * {@see \WaitCast\Queue\PriorityTiers}, #502). Per sector the queue's code
 * opens it instead, so the letter is neither shown nor held unique there.
 */
final class Services extends TableRepository {

	protected const TABLE = Schema::SERVICES;

	/**
	 * The error code of a letter another service of the location uses.
	 */
	public const LETTER_TAKEN = 'waitcast_letter_taken';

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
			'max'     => 1,
			'pattern' => '/^[A-Z]$/',
			'default' => 'A',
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
			'pattern' => Color::PATTERN_OR_EMPTY,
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
	 * Delete a service that is not the only one a desk serves (#581) and no
	 * ticket of which waits today. Its daily figures stay; switching it off keeps it from the issuer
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
		if ( Desks::onlyService( $id ) ) {
			return new WP_Error( 'waitcast_in_use', __( 'A desk serves only this service. Change that desk first, or switch the service off.', 'waitcast' ), array( 'status' => 409 ) );
		}
		if ( Tickets::waitingFor( array( (int) $row['queue_id'] ), LocationDay::day( (int) $row['location_id'], time() ), array( 'service_id' => $id ) )['total'] > 0 ) {
			return new WP_Error( 'waitcast_in_use', __( 'Tickets of this service still wait today. Switch it off now and delete it tomorrow.', 'waitcast' ), array( 'status' => 409 ) );
		}
		// A desk that took it first takes none first; its modes go (#581).
		Desks::forgetService( $id );
		return parent::delete( $id );
	}

	/**
	 * The queue belongs to the service's location, and no other service of
	 * the location has its letter (#502).
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		$queue = Queues::find( (int) $row['queue_id'] );
		if ( null === $queue || $queue['location_id'] !== $row['location_id'] ) {
			return self::invalid( 'queue_id' );
		}
		// Per sector the letter opens no code, so it holds no limit of 26.
		if ( Locations::bySector( Locations::find( (int) $row['location_id'] ) ) ) {
			return null;
		}
		foreach ( self::where( array( 'location_id' => (int) $row['location_id'] ) ) as $other ) {
			if ( $other['id'] !== $id && $other['prefix_general'] === $row['prefix_general'] ) {
				return new WP_Error(
					self::LETTER_TAKEN,
					/* translators: %s: the other service's name. */
					sprintf( __( 'The service %s of this location already uses this letter.', 'waitcast' ), $other['name'] ),
					array(
						'status' => 409,
						'column' => 'prefix_general',
					)
				);
			}
		}
		return null;
	}

	/**
	 * Insert a service; one inserted without a letter takes its location's
	 * first free one, so a service added in code never clashes by default.
	 *
	 * @param array<string, mixed> $data The columns.
	 */
	public static function insert( array $data ): int|WP_Error {
		if ( ! array_key_exists( 'prefix_general', $data ) && isset( $data['location_id'] ) && is_numeric( $data['location_id'] ) ) {
			$data['prefix_general'] = self::freeLetter( (int) $data['location_id'] );
		}
		return parent::insert( $data );
	}

	/**
	 * The first letter, A to Z, no service of a location uses yet.
	 *
	 * @param int $location The location's id.
	 * @return string The letter, or "A" when all 26 are taken.
	 */
	public static function freeLetter( int $location ): string {
		$taken = array_map( static fn( array $row ): string => (string) $row['prefix_general'], self::where( array( 'location_id' => $location ) ) );
		foreach ( range( 'A', 'Z' ) as $letter ) {
			if ( ! in_array( $letter, $taken, true ) ) {
				return $letter;
			}
		}
		return 'A';
	}

	/**
	 * The services of a location that share a letter with another one: an
	 * install updated from before #502, whose prefixes kept their first
	 * letter, may have them until a manager changes one.
	 *
	 * @param int|null $location One location, or null for every one.
	 * @return list<array{location_id: int, letter: string, names: list<string>}>
	 */
	public static function letterClashes( ?int $location = null ): array {
		$by = array();
		foreach ( self::where( null === $location ? array() : array( 'location_id' => $location ) ) as $row ) {
			$by[ (int) $row['location_id'] ][ (string) $row['prefix_general'] ][] = (string) $row['name'];
		}
		$clashes = array();
		foreach ( $by as $at => $letters ) {
			foreach ( $letters as $letter => $names ) {
				if ( count( $names ) > 1 ) {
					$clashes[] = array(
						'location_id' => (int) $at,
						'letter'      => (string) $letter,
						'names'       => $names,
					);
				}
			}
		}
		return $clashes;
	}
}
