<?php
/**
 * Days every location is closed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Plugin;
use WP_Error;

/**
 * The holidays (#200): dates on the wall clock that close every location,
 * beside each location's own closures ({@see Closures}).
 *
 * The list is the plugin's own, in the {@see self::OPTION} option, unless
 * Free Form Certificate is active: then it is FFC's global holidays, read
 * through its public `DateBlockingService::get_global_holidays()`, so a site
 * keeps one list. The plugin's own list is left as it was meanwhile and
 * applies again once FFC is gone. WaitCast never requires FFC.
 *
 * A holiday is a holiday or an optional holiday (*ponto facultativo*), FFC's
 * two kinds. The screens show them apart; for the queue both close the day.
 *
 * @phpstan-type Holiday array{day: string, kind: string, label: string}
 */
final class Holidays {

	/**
	 * The plugin's own list.
	 */
	public const OPTION = 'waitcast_holidays';

	public const KIND_HOLIDAY  = 'holiday';
	public const KIND_OPTIONAL = 'optional';
	public const KINDS         = array( self::KIND_HOLIDAY, self::KIND_OPTIONAL );

	/**
	 * The longest name a holiday takes, as a closure's reason.
	 */
	public const LABEL_MAX = 100;

	/**
	 * Free Form Certificate's service, which holds its global holidays.
	 */
	public const FFC_SERVICE = 'FreeFormCertificate\Scheduling\DateBlockingService';

	/**
	 * The option that service keeps them in, watched only so a change
	 * reaches the panels at once ({@see \WaitCast\Panel\Signal}, #526).
	 * Nothing reads it: the list is always read through the service.
	 */
	public const FFC_OPTION = 'ffc_global_holidays';

	/**
	 * Whether the list is Free Form Certificate's: FFC is active and offers
	 * its global holidays.
	 */
	public static function fromFfc(): bool {
		return Plugin::ffcActive() && is_callable( array( self::FFC_SERVICE, 'get_global_holidays' ) );
	}

	/**
	 * The holidays in force, by date.
	 *
	 * @return list<array<string, string>>
	 * @phpstan-return list<Holiday>
	 */
	public static function all(): array {
		$source = array( self::FFC_SERVICE, 'get_global_holidays' );
		if ( Plugin::ffcActive() && is_callable( $source ) ) {
			$ffc = $source();
			return self::read( is_array( $ffc ) ? $ffc : array(), 'date', 'description' );
		}
		return self::own();
	}

	/**
	 * The plugin's own list, by date, whatever source is in force.
	 *
	 * @return list<array<string, string>>
	 * @phpstan-return list<Holiday>
	 */
	public static function own(): array {
		$stored = get_option( self::OPTION, array() );
		return self::read( is_array( $stored ) ? $stored : array(), 'day', 'label' );
	}

	/**
	 * The holidays from a day on.
	 *
	 * @param string $from A day, `Y-m-d`.
	 * @return list<array<string, string>>
	 * @phpstan-return list<Holiday>
	 */
	public static function from( string $from ): array {
		return array_values( array_filter( self::all(), static fn( array $holiday ): bool => $holiday['day'] >= $from ) );
	}

	/**
	 * Whether a day is a holiday, of either kind.
	 *
	 * @param string $day A day, `Y-m-d`.
	 */
	public static function closes( string $day ): bool {
		return in_array( $day, array_column( self::all(), 'day' ), true );
	}

	/**
	 * Add a holiday to the plugin's own list.
	 *
	 * Refused while the list is FFC's, for a day that is not a real date or
	 * already listed, a kind it does not know or a name that is too long; the
	 * error's data names the field (`field`).
	 *
	 * @param string $day   A day, `Y-m-d`.
	 * @param string $kind  One of {@see self::KINDS}.
	 * @param string $label Its name, optional.
	 * @return true|WP_Error
	 */
	public static function add( string $day, string $kind, string $label ): bool|WP_Error {
		if ( self::fromFfc() ) {
			return new WP_Error(
				'waitcast_holidays_ffc',
				'',
				array(
					'status' => 400,
					'field'  => 'form',
				)
			);
		}
		if ( ! self::isDay( $day ) ) {
			return new WP_Error(
				'waitcast_holiday_day',
				'',
				array(
					'status' => 400,
					'field'  => 'day',
				)
			);
		}
		if ( in_array( $day, array_column( self::own(), 'day' ), true ) ) {
			return new WP_Error(
				'waitcast_holiday_taken',
				'',
				array(
					'status' => 409,
					'field'  => 'day',
				)
			);
		}
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new WP_Error(
				'waitcast_holiday_kind',
				'',
				array(
					'status' => 400,
					'field'  => 'kind',
				)
			);
		}
		if ( mb_strlen( $label ) > self::LABEL_MAX ) {
			return new WP_Error(
				'waitcast_holiday_label',
				'',
				array(
					'status' => 400,
					'field'  => 'label',
				)
			);
		}
		$list   = self::own();
		$list[] = array(
			'day'   => $day,
			'kind'  => $kind,
			'label' => $label,
		);
		self::store( $list );
		return true;
	}

	/**
	 * Remove a day from the plugin's own list; refused while the list is FFC's.
	 *
	 * @param string $day A day, `Y-m-d`.
	 */
	public static function remove( string $day ): bool {
		if ( self::fromFfc() ) {
			return false;
		}
		$list = self::own();
		$kept = array_values( array_filter( $list, static fn( array $holiday ): bool => $holiday['day'] !== $day ) );
		if ( count( $kept ) === count( $list ) ) {
			return false;
		}
		self::store( $kept );
		return true;
	}

	/**
	 * Whether a text is a real date, `Y-m-d`.
	 *
	 * @param string $day The text.
	 */
	public static function isDay( string $day ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Store the plugin's own list, by date.
	 *
	 * @param list<array<string, string>> $holidays The list.
	 */
	private static function store( array $holidays ): void {
		usort( $holidays, static fn( array $a, array $b ): int => strcmp( $a['day'], $b['day'] ) );
		update_option( self::OPTION, $holidays, false );
	}

	/**
	 * A stored list read leniently: an entry without a real date is dropped,
	 * an unknown kind reads as a holiday (FFC's own rule), a name is kept as
	 * plain text, and a date listed twice counts once.
	 *
	 * @param array<mixed> $rows  The stored rows.
	 * @param string       $day   The key of the date.
	 * @param string       $label The key of the name.
	 * @return list<array<string, string>>
	 * @phpstan-return list<Holiday>
	 */
	private static function read( array $rows, string $day, string $label ): array {
		$list = array();
		foreach ( $rows as $row ) {
			$date = is_array( $row ) && is_string( $row[ $day ] ?? null ) ? $row[ $day ] : '';
			if ( ! self::isDay( $date ) || isset( $list[ $date ] ) ) {
				continue;
			}
			$list[ $date ] = array(
				'day'   => $date,
				'kind'  => self::KIND_OPTIONAL === ( $row['kind'] ?? null ) ? self::KIND_OPTIONAL : self::KIND_HOLIDAY,
				'label' => is_string( $row[ $label ] ?? null ) ? sanitize_text_field( $row[ $label ] ) : '',
			);
		}
		ksort( $list );
		return array_values( $list );
	}
}
