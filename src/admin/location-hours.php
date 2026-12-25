<?php
/**
 * A location's hours, closed days and the holidays.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WP_Error;
use WaitCast\Model\Closures;
use WaitCast\Model\Holidays;
use WaitCast\Model\OpeningHours;

/**
 * A location's opening hours, its closed days and the holidays every
 * location shares, on its Hours and day tab and the locations list (#750).
 * A queue's own hours (#577) read and save through {@see self::week()}
 * and {@see self::saveWeek()}.
 */
final class LocationHours {

	/**
	 * Free Form Certificate's screen that keeps its global holidays.
	 */
	public const FFC_HOLIDAYS_PAGE = 'admin.php?page=ffc-scheduling-settings&tab=general';

	/**
	 * The time a weekday offers when it opens for the first time.
	 */
	public const DEFAULT_HOURS = array(
		'opens'      => '08:00',
		'last_issue' => '16:30',
		'closes'     => '17:00',
	);

	/**
	 * The forms this class answers, dispatched from {@see LocationsPage::process()}.
	 */
	public const ACTIONS = array( 'save_hours', 'add_closure', 'delete_closure', 'add_holiday', 'delete_holiday' );

	/**
	 * Run one of {@see self::ACTIONS}. The page checked the capability, the
	 * nonce and the location first.
	 *
	 * @param string                $action   The action.
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( string $action, int $location, array $post, array &$errors ): ?string {
		return match ( $action ) {
			'save_hours'     => self::saveHours( $location, $post, $errors ),
			'add_closure'    => self::addClosure( $location, $post, $errors ),
			'delete_closure' => self::deleteClosure( $location, $post ),
			'add_holiday'    => self::addHoliday( $post, $errors ),
			'delete_holiday' => self::deleteHoliday( $post, $errors ),
			default          => null,
		};
	}

	/**
	 * The weekdays in the site's week order, `date( 'w' )` => name.
	 *
	 * @return array<int, string>
	 */
	public static function weekdays(): array {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week', 0 );
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day          = ( $start + $i ) % 7;
			$days[ $day ] = (string) $wp_locale->get_weekday( $day );
		}
		return $days;
	}

	/**
	 * Each weekday's hours as the form shows them: what was posted when a
	 * save was refused, else what is stored, else closed with the default
	 * times ready.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $old      What a refused form posted.
	 * @return array<int, array{open: bool, opens: string, last_issue: string, closes: string}>
	 */
	public static function hours( int $location, array $old = array() ): array {
		$posted = 'save_hours' === ( $old['waitcast_action'] ?? '' ) && is_array( $old['hours'] ?? null ) ? $old['hours'] : null;
		return self::week( $location, 0, $posted );
	}

	/**
	 * One week of hours as a grid shows them, the location's or a queue's
	 * own (#577): what was posted, else what is stored, else closed with the
	 * default times ready.
	 *
	 * @param int                      $location The location.
	 * @param int                      $queue    A queue of it, 0 for the location's own.
	 * @param array<mixed, mixed>|null $posted   What a refused form posted for this week.
	 * @return array<int, array{open: bool, opens: string, last_issue: string, closes: string}>
	 */
	public static function week( int $location, int $queue, ?array $posted ): array {
		$stored = array();
		foreach ( OpeningHours::rows( $location, $queue ) as $row ) {
			$stored[ (int) $row['weekday'] ] = $row;
		}
		$hours = array();
		for ( $day = 0; $day < 7; $day++ ) {
			if ( null !== $posted ) {
				$input         = is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array();
				$hours[ $day ] = array(
					'open'       => ! empty( $input['open'] ),
					'opens'      => LocationsPage::text( $input['opens'] ?? '' ),
					'last_issue' => LocationsPage::text( $input['last_issue'] ?? '' ),
					'closes'     => LocationsPage::text( $input['closes'] ?? '' ),
				);
				continue;
			}
			$row           = $stored[ $day ] ?? null;
			$hours[ $day ] = array(
				'open'       => null !== $row,
				'opens'      => null !== $row ? substr( (string) $row['opens'], 0, 5 ) : self::DEFAULT_HOURS['opens'],
				'last_issue' => null !== $row ? substr( (string) $row['last_issue'], 0, 5 ) : self::DEFAULT_HOURS['last_issue'],
				'closes'     => null !== $row ? substr( (string) $row['closes'], 0, 5 ) : self::DEFAULT_HOURS['closes'],
			);
		}
		return $hours;
	}

	/**
	 * A location's closed days from today on, in date order.
	 *
	 * @param int $location The location.
	 * @return list<array{id: int, day: string, label: string}>
	 */
	public static function upcomingClosures( int $location ): array {
		$today = (string) wp_date( 'Y-m-d' );
		$rows  = array();
		foreach ( Closures::where( array( 'location_id' => $location ), 'day' ) as $row ) {
			if ( (string) $row['day'] >= $today ) {
				$rows[] = array(
					'id'    => (int) $row['id'],
					'day'   => (string) $row['day'],
					'label' => (string) $row['label'],
				);
			}
		}
		return $rows;
	}

	/**
	 * The holidays as the list shows them: those from today on, where they
	 * come from, and the address of FFC's screen when the list is FFC's.
	 *
	 * @return array{list: list<array{day: string, kind: string, label: string}>, ffc: bool, ffc_url: string}
	 */
	public static function holidays(): array {
		$ffc = Holidays::fromFfc();
		return array(
			'list'    => Holidays::from( (string) wp_date( 'Y-m-d' ) ),
			'ffc'     => $ffc,
			'ffc_url' => $ffc ? admin_url( self::FFC_HOLIDAYS_PAGE ) : '',
		);
	}

	/**
	 * A holiday's kind as the screens name it.
	 *
	 * @param string $kind One of {@see Holidays::KINDS}.
	 */
	public static function holidayKind( string $kind ): string {
		return Holidays::KIND_OPTIONAL === $kind
			? __( 'Optional holiday', 'waitcast' )
			: __( 'Holiday', 'waitcast' );
	}

	/**
	 * Save each weekday: insert or update an open day, delete a closed one,
	 * then the end of the day ({@see LocationDayEnd::save()}). A refused day keeps
	 * its error and what was typed; the others are saved.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function saveHours( int $location, array $post, array &$errors ): ?string {
		foreach ( self::saveWeek( $location, 0, is_array( $post['hours'] ?? null ) ? $post['hours'] : array() ) as $day => $error ) {
			$errors[ 'hours.' . $day ] = $error;
		}
		LocationDayEnd::save( $location, $post, $errors );
		return array() === $errors ? LocationsPage::url( $location, LocationsPage::TAB_HOURS, array( 'done' => 'hours' ) ) : null;
	}

	/**
	 * Save one week of hours, the location's or a queue's own (#577): insert
	 * or update an open day, delete a closed one. A refused day is left as
	 * it was and named in the answer; the others are saved.
	 *
	 * @param int                 $location The location.
	 * @param int                 $queue    A queue of it, 0 for the location's own.
	 * @param array<mixed, mixed> $posted   The week, by weekday.
	 * @return array<int, string> The error of each refused weekday.
	 */
	public static function saveWeek( int $location, int $queue, array $posted ): array {
		$errors = array();
		$stored = array();
		foreach ( OpeningHours::rows( $location, $queue ) as $row ) {
			$stored[ (int) $row['weekday'] ] = (int) $row['id'];
		}
		for ( $day = 0; $day < 7; $day++ ) {
			$input = is_array( $posted[ $day ] ?? null ) ? $posted[ $day ] : array();
			if ( empty( $input['open'] ) ) {
				if ( isset( $stored[ $day ] ) ) {
					OpeningHours::delete( $stored[ $day ] );
				}
				continue;
			}
			$times = array(
				'opens'      => LocationsPage::text( $input['opens'] ?? '' ),
				'last_issue' => LocationsPage::text( $input['last_issue'] ?? '' ),
				'closes'     => LocationsPage::text( $input['closes'] ?? '' ),
			);
			$saved = isset( $stored[ $day ] )
				? OpeningHours::update( $stored[ $day ], $times )
				: OpeningHours::insert(
					$times + array(
						'location_id' => $location,
						'queue_id'    => $queue,
						'weekday'     => $day,
					)
				);
			if ( $saved instanceof WP_Error ) {
				$errors[ $day ] = self::hoursError( $saved );
			}
		}
		return $errors;
	}

	/**
	 * Add a closed day, refusing a day already closed.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function addClosure( int $location, array $post, array &$errors ): ?string {
		$day = LocationsPage::text( $post['day'] ?? '' );
		if ( '' !== $day && array() !== Closures::where(
			array(
				'location_id' => $location,
				'day'         => $day,
			)
		) ) {
			$errors['day'] = __( 'This day is already closed.', 'waitcast' );
			return null;
		}
		$saved = Closures::insert(
			array(
				'location_id' => $location,
				'day'         => $day,
				'label'       => LocationsPage::text( $post['label'] ?? '' ),
			)
		);
		if ( $saved instanceof WP_Error ) {
			$data = $saved->get_error_data();
			if ( is_array( $data ) && 'label' === ( $data['column'] ?? '' ) ) {
				$errors['label'] = __( 'Use up to 100 characters.', 'waitcast' );
			} else {
				$errors['day'] = __( 'Choose a date.', 'waitcast' );
			}
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::TAB_HOURS, array( 'done' => 'closure-added' ) );
	}

	/**
	 * Remove a closed day of this location; one of another is left alone.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function deleteClosure( int $location, array $post ): string {
		$closure = Closures::find( LocationsPage::int( $post['closure'] ?? 0 ) );
		if ( null !== $closure && $location === (int) $closure['location_id'] ) {
			Closures::delete( (int) $closure['id'] );
		}
		return LocationsPage::url( $location, LocationsPage::TAB_HOURS, array( 'done' => 'closure-deleted' ) );
	}

	/**
	 * Add a holiday to the plugin's own list.
	 *
	 * @param array<string, mixed>  $post The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function addHoliday( array $post, array &$errors ): ?string {
		$saved = Holidays::add(
			LocationsPage::text( $post['day'] ?? '' ),
			LocationsPage::text( $post['kind'] ?? '' ),
			LocationsPage::text( $post['label'] ?? '' )
		);
		if ( $saved instanceof WP_Error ) {
			$data  = $saved->get_error_data();
			$field = is_array( $data ) ? (string) ( $data['field'] ?? 'form' ) : 'form';
			$errors[ 'form' === $field ? 'form' : 'holiday.' . $field ] = match ( $saved->get_error_code() ) {
				'waitcast_holidays_ffc'   => __( 'The holidays are kept in Free Form Certificate while it is active.', 'waitcast' ),
				'waitcast_holiday_taken'  => __( 'This day is already a holiday.', 'waitcast' ),
				'waitcast_holiday_kind'   => __( 'Choose a holiday or an optional holiday.', 'waitcast' ),
				'waitcast_holiday_label'  => __( 'Use up to 100 characters.', 'waitcast' ),
				default                   => __( 'Choose a date.', 'waitcast' ),
			};
			return null;
		}
		return LocationsPage::url( 0, '', array( 'done' => 'holiday-added' ) );
	}

	/**
	 * Remove a holiday from the plugin's own list.
	 *
	 * @param array<string, mixed>  $post The post.
	 * @param array<string, string> $errors   The errors, field => reason.
	 */
	private static function deleteHoliday( array $post, array &$errors ): ?string {
		if ( Holidays::fromFfc() ) {
			$errors['form'] = __( 'The holidays are kept in Free Form Certificate while it is active.', 'waitcast' );
			return null;
		}
		Holidays::remove( LocationsPage::text( $post['day'] ?? '' ) );
		return LocationsPage::url( 0, '', array( 'done' => 'holiday-deleted' ) );
	}

	/**
	 * The reason a day's hours were refused, by the field the model named.
	 *
	 * @param WP_Error $error The model's error.
	 */
	private static function hoursError( WP_Error $error ): string {
		$data   = $error->get_error_data();
		$column = is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '';
		return 'last_issue' === $column
			? __( 'The last issue must come after opening and no later than closing.', 'waitcast' )
			: __( 'Use times such as 08:00.', 'waitcast' );
	}
}
