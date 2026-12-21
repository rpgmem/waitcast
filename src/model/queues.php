<?php
/**
 * Queues.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WaitCast\Queue\Tickets;
use WP_Error;

/**
 * A queue groups services of one location: the tickets of its services are
 * called in one line. How priority tickets go against general ones, and
 * where a returned ticket goes back, is the call order's
 * ({@see \WaitCast\Queue\CallOrder}, #365), applied per queue.
 *
 * A queue is also a sector (#569): its `code`, 2 to 4 letters unique in the
 * location, opens its tickets' codes when the location numbers by sector
 * ({@see Locations::bySector()}). Every queue has one, suggested from its
 * name when none is given and given by the migration to every queue made
 * before it ({@see \WaitCast\Database\SectorCodeMigration}), so switching
 * a location to sectors never meets a queue without a code.
 */
final class Queues extends TableRepository {

	use DayClosing;

	/**
	 * The error code of a sector code another queue of the location uses.
	 */
	public const CODE_TAKEN = 'waitcast_sector_code_taken';

	/**
	 * Words a suggested code skips: they open no sector's name.
	 */
	private const SKIP = array( 'a', 'as', 'o', 'os', 'de', 'da', 'das', 'do', 'dos', 'e', 'em', 'na', 'no', 'the', 'of', 'and', 'for' );

	protected const TABLE = Schema::QUEUES;

	/**
	 * A queue's leftover rule that follows its location's (#577).
	 */
	public const LEFTOVER_LOCATION = '';

	protected const COLUMNS = array(
		'location_id'           => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'name'                  => array(
			'type'    => 'string',
			'max'     => 100,
			'pattern' => '/\S/',
		),
		'code'                  => array(
			'type'    => 'string',
			'max'     => 4,
			'pattern' => '/^(?:[A-Z]{2,4})?$/',
			'default' => '',
		),
		// Where the queue is (#585): free text a person reads, "2nd floor,
		// room 204"; never spoken.
		'place'                 => array(
			'type'    => 'string',
			'max'     => 40,
			'default' => '',
		),
		'position'              => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
		'own_hours'             => array(
			'type'    => 'bool',
			'default' => false,
		),
		'leftover'              => array(
			'type'    => 'enum',
			'values'  => array( self::LEFTOVER_LOCATION, Locations::LEFTOVER_DISCARD, Locations::LEFTOVER_CARRY ),
			'default' => self::LEFTOVER_LOCATION,
		),
		'accept_forwarded_late' => array(
			'type'    => 'bool',
			'default' => false,
		),
	);

	/**
	 * The location exists, and no other queue of it has the sector code.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		foreach ( self::where( array( 'location_id' => (int) $row['location_id'] ) ) as $other ) {
			if ( '' !== $row['code'] && $other['id'] !== $id && $other['code'] === $row['code'] ) {
				return new WP_Error(
					self::CODE_TAKEN,
					/* translators: %s: the other queue's name. */
					sprintf( __( 'The queue %s of this location already uses this code.', 'waitcast' ), $other['name'] ),
					array(
						'status' => 409,
						'column' => 'code',
					)
				);
			}
		}
		return null;
	}

	/**
	 * Insert a queue; one inserted without a code takes the one suggested
	 * from its name, so a queue added in code always has one.
	 *
	 * @param array<string, mixed> $data The columns.
	 */
	public static function insert( array $data ): int|WP_Error {
		if ( '' === ( $data['code'] ?? '' ) && isset( $data['location_id'] ) && is_numeric( $data['location_id'] ) ) {
			$data['code'] = self::suggest( is_string( $data['name'] ?? null ) ? $data['name'] : '', (int) $data['location_id'] );
		}
		return parent::insert( $data );
	}

	/**
	 * A sector code for a name no other queue of the location uses: the
	 * initials of a name of several words (Recursos Humanos → RH), the first
	 * three letters of a name of one (Financeiro → FIN), then longer, then a
	 * letter added, until one is free.
	 *
	 * @param string   $name     The queue's name.
	 * @param int      $location The location's id.
	 * @param int|null $except   A queue whose own code does not count as taken.
	 */
	public static function suggest( string $name, int $location, ?int $except = null ): string {
		$taken = array();
		foreach ( self::where( array( 'location_id' => $location ) ) as $row ) {
			if ( $row['id'] !== $except ) {
				$taken[ $row['code'] ] = true;
			}
		}
		$plain   = strtoupper( (string) preg_replace( '/[^A-Za-z ]+/', ' ', remove_accents( $name ) ) );
		$split   = preg_split( '/\s+/', $plain, -1, PREG_SPLIT_NO_EMPTY );
		$words   = array_values(
			array_filter(
				false === $split ? array() : $split,
				static fn( string $word ): bool => ! in_array( strtolower( $word ), self::SKIP, true )
			)
		);
		$letters = implode( '', $words );
		$tries   = array();
		if ( count( $words ) > 1 ) {
			$tries[] = implode( '', array_map( static fn( string $word ): string => $word[0], array_slice( $words, 0, 4 ) ) );
		}
		$tries[] = substr( $letters, 0, 3 );
		$tries[] = substr( $letters, 0, 4 );
		foreach ( $tries as $code ) {
			if ( strlen( $code ) >= 2 && ! isset( $taken[ $code ] ) ) {
				return $code;
			}
		}
		$base = substr( str_pad( $letters, 2, 'Q' ), 0, 3 );
		if ( ! isset( $taken[ $base ] ) ) {
			return $base;
		}
		foreach ( range( 'A', 'Z' ) as $extra ) {
			foreach ( array( $base . $extra, substr( $base, 0, 2 ) . $extra ) as $code ) {
				if ( ! isset( $taken[ $code ] ) ) {
					return $code;
				}
			}
		}
		foreach ( range( 'A', 'Z' ) as $first ) {
			foreach ( range( 'A', 'Z' ) as $second ) {
				if ( ! isset( $taken[ 'Q' . $first . $second ] ) ) {
					return 'Q' . $first . $second;
				}
			}
		}
		return 'QQQQ';
	}

	/**
	 * Delete a queue no service belongs to and no ticket waits in today, and
	 * take it off every desk. A service moved away leaves its waiting tickets
	 * in the queue they were issued to, which is why both are checked.
	 *
	 * @param int $id Queue id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		if ( Services::where( array( 'queue_id' => $id ) ) ) {
			return new WP_Error( 'waitcast_in_use', __( 'Move the services of this queue to another queue before deleting it.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$row = self::find( $id );
		$day = LocationDay::day( null === $row ? 0 : (int) $row['location_id'], time() );
		if ( Tickets::waitingFor( array( $id ), $day, array() )['total'] > 0 ) {
			return new WP_Error( 'waitcast_in_use', __( 'Tickets still wait in this queue today. Delete it once they are called.', 'waitcast' ), array( 'status' => 409 ) );
		}
		self::deleteWhere( Schema::DESK_QUEUES, 'queue_id', $id );
		// Its own hours go with it (#577).
		self::deleteWhere( Schema::HOURS, 'queue_id', $id );
		return parent::delete( $id );
	}
}
