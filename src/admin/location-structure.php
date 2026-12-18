<?php
/**
 * The queues, services and desks of a location, on its edit page (#46).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Bookings\Sources;
use WaitCast\Console\OperatorLocations;
use WaitCast\Console\OperatorQueues;
use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Issuer\Booking;
use WaitCast\Issuer\Mode;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\PriorityTiers;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The forms of the "Queues and services" and "Desks" tabs of
 * {@see LocationsPage}, which checks the capability and the nonce and
 * dispatches here.
 *
 * A tab saves its rows in one form: each row is written on its own, so the
 * valid ones stay saved and a refused one keeps what was typed, its reason
 * under `<kind>.<id>.<column>`. Rows are taken only from the location the
 * form names, whatever ids it posts. Adding and deleting are forms of their
 * own; a deletion the model refuses (#46) says why for the whole form.
 *
 * @phpstan-type QueueView array{id: int, name: string, services: list<ServiceView>}
 * @phpstan-type ServiceView array{id: int, name: string, queue_id: int, prefix_general: string, active: bool, booking_calendar: string, wait_target: string, card_color: string}
 * @phpstan-import-type Pause from Pauses as PauseRow
 * @phpstan-type DeskView array{id: int, label: string, serves: string, service_id: int, queues: list<int>, held_by: string, pause: array{name: string, label: string, since: int}|null}
 */
final class LocationStructure {

	/**
	 * The actions this class handles.
	 */
	public const ACTIONS = array( 'save_queues', 'add_queue', 'delete_queue', 'add_service', 'delete_service', 'save_desks', 'add_desk', 'delete_desk', 'save_operators', 'save_numbering' );

	/**
	 * Run one of {@see ACTIONS} for a location that exists.
	 *
	 * @param string                $action   The action.
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param array<string, string> $errors   Filled with field => reason on a refusal.
	 * @return string|null Where to go on success, or null to show the errors.
	 */
	public static function process( string $action, int $location, array $post, array &$errors ): ?string {
		return match ( $action ) {
			'save_queues'    => self::saveQueues( $location, $post, $errors ),
			'add_queue'      => self::addQueue( $location, $post, $errors ),
			'delete_queue'   => self::delete( $location, LocationsPage::TAB_QUEUES, Queues::find( LocationsPage::int( $post['queue'] ?? 0 ) ), array( Queues::class, 'delete' ), 'queue-deleted', $errors ),
			'add_service'    => self::addService( $location, $post, $errors ),
			'delete_service' => self::delete( $location, LocationsPage::TAB_QUEUES, Services::find( LocationsPage::int( $post['service'] ?? 0 ) ), array( Services::class, 'delete' ), 'service-deleted', $errors ),
			'save_desks'     => self::saveDesks( $location, $post, $errors ),
			'add_desk'       => self::addDesk( $location, $post, $errors ),
			'delete_desk'    => self::deleteDesk( $location, $post, $errors ),
			'save_operators' => self::saveOperators( $location, $post ),
			'save_numbering' => self::saveNumbering( $location, $post, $errors ),
			default          => null,
		};
	}

	/**
	 * The location's queues in order, each with its services, as the form
	 * shows them: what was posted when the tab's save was refused, else what
	 * is stored.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $old      What a refused form posted.
	 * @return list<QueueView>
	 */
	public static function queues( int $location, array $old = array() ): array {
		$refused         = 'save_queues' === ( $old['waitcast_action'] ?? '' );
		$posted          = $refused && is_array( $old['queues'] ?? null ) ? $old['queues'] : array();
		$posted_services = $refused && is_array( $old['services'] ?? null ) ? $old['services'] : array();
		$services        = array();
		foreach ( self::ordered( Services::where( array( 'location_id' => $location ) ) ) as $row ) {
			$id    = (int) $row['id'];
			$input = is_array( $posted_services[ $id ] ?? null ) ? $posted_services[ $id ] : null;
			$view  = array(
				'id'               => $id,
				'name'             => null !== $input ? LocationsPage::text( $input['name'] ?? '' ) : (string) $row['name'],
				'queue_id'         => null !== $input ? LocationsPage::int( $input['queue_id'] ?? 0 ) : (int) $row['queue_id'],
				'prefix_general'   => null !== $input ? LocationsPage::text( $input['prefix_general'] ?? '' ) : (string) $row['prefix_general'],
				'active'           => null !== $input ? ! empty( $input['active'] ) : (bool) $row['active'],
				'booking_calendar' => null !== $input && isset( $input['booking_calendar'] ) ? LocationsPage::text( $input['booking_calendar'] ) : (string) $row['booking_calendar'],
				'wait_target'      => null !== $input ? LocationsPage::text( $input['wait_target'] ?? '' ) : (string) $row['wait_target'],
				'card_color'       => null !== $input && isset( $input['card_color'] ) ? self::cardColor( $input ) : (string) $row['card_color'],
			);
			// A refused move shows the service under the queue it was stored in.
			$services[ (int) $row['queue_id'] ][] = $view;
		}
		$queues = array();
		foreach ( self::ordered( Queues::where( array( 'location_id' => $location ) ) ) as $row ) {
			$id       = (int) $row['id'];
			$input    = is_array( $posted[ $id ] ?? null ) ? $posted[ $id ] : null;
			$queues[] = array(
				'id'       => $id,
				'name'     => null !== $input ? LocationsPage::text( $input['name'] ?? '' ) : (string) $row['name'],
				'code'     => null !== $input && isset( $input['code'] ) ? strtoupper( LocationsPage::text( $input['code'] ) ) : (string) $row['code'],
				'services' => $services[ $id ] ?? array(),
			);
		}
		return $queues;
	}

	/**
	 * The location's desks in order, as the form shows them, with who holds
	 * each today.
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $old      What a refused form posted.
	 * @param int                  $now      The moment, Unix UTC seconds.
	 * @return list<DeskView>
	 */
	public static function desks( int $location, array $old, int $now ): array {
		$posted = 'save_desks' === ( $old['waitcast_action'] ?? '' ) && is_array( $old['desks'] ?? null ) ? $old['desks'] : array();
		$desks  = array();
		$pauses = array();
		foreach ( Pauses::openAt( $location, Shift::dayStart( $now, $location ) ) as $pause ) {
			$pauses[ $pause['desk_id'] ] = $pause;
		}
		foreach ( self::ordered( Desks::where( array( 'location_id' => $location ) ) ) as $row ) {
			$id      = (int) $row['id'];
			$input   = is_array( $posted[ $id ] ?? null ) ? $posted[ $id ] : null;
			$holder  = self::heldToday( $row, $now ) ? get_userdata( (int) $row['opened_by'] ) : false;
			$desks[] = array(
				'id'         => $id,
				'label'      => null !== $input ? LocationsPage::text( $input['label'] ?? '' ) : (string) $row['label'],
				'serves'     => null !== $input ? LocationsPage::text( $input['serves'] ?? '' ) : (string) $row['serves'],
				'service_id' => null !== $input ? LocationsPage::int( $input['service_id'] ?? 0 ) : (int) $row['service_id'],
				'queues'     => null !== $input ? self::ids( $input['queues'] ?? array() ) : Desks::queues( $id ),
				'held_by'    => false !== $holder ? $holder->display_name : '',
				'pause'      => false === $holder && isset( $pauses[ $id ] ) ? self::pause( $pauses[ $id ] ) : null,
			);
		}
		return $desks;
	}

	/**
	 * What the queue limits of a location's operators leave uncovered
	 * (#363), as the Desks tab's notice says it. Nothing while no operator
	 * who may serve here is limited to queues, so a site that never sets one
	 * sees nothing new. Then, in the location's order: each queue a limited
	 * operator serves but can reach through no desk they may open, and each
	 * queue nobody, or only one operator, can serve.
	 *
	 * @param int $location The location.
	 * @return list<string> One sentence each.
	 */
	public static function queueNotices( int $location ): array {
		$operators = array();
		$limited   = false;
		foreach ( OperatorLocations::operators() as $id => $name ) {
			if ( OperatorLocations::allows( $id, $location ) ) {
				$operators[ $id ] = $name;
				$limited          = $limited || array() !== OperatorQueues::of( $id, $location );
			}
		}
		if ( ! $limited ) {
			return array();
		}

		$desks  = Desks::where( array( 'location_id' => $location ) );
		$served = array();
		foreach ( $desks as $desk ) {
			$served[ (int) $desk['id'] ] = Desks::servedQueues( $desk );
		}
		$queues  = self::ordered( Queues::where( array( 'location_id' => $location ) ) );
		$reach   = array();
		$notices = array();
		foreach ( $operators as $id => $name ) {
			$mine = OperatorQueues::of( $id, $location );
			foreach ( $desks as $desk ) {
				if ( OperatorQueues::opens( $id, $desk ) ) {
					foreach ( $served[ (int) $desk['id'] ] as $queue ) {
						$reach[ $queue ][ $id ] = $name;
					}
				}
			}
			foreach ( $queues as $queue ) {
				$queue_id = (int) $queue['id'];
				if ( in_array( $queue_id, $mine, true ) && ! isset( $reach[ $queue_id ][ $id ] ) ) {
					/* translators: 1: an operator's display name, 2: a queue's name. */
					$notices[] = sprintf( __( '%1$s serves %2$s, but no desk they may open calls from it: every desk that calls from it also calls from a queue that is not theirs, or there is none.', 'waitcast' ), $name, (string) $queue['name'] );
				}
			}
		}
		foreach ( $queues as $queue ) {
			$who = $reach[ (int) $queue['id'] ] ?? array();
			if ( array() === $who ) {
				/* translators: %s: a queue's name. */
				$notices[] = sprintf( __( 'Nobody can serve %s: no operator who may serve here can open a desk that calls from it.', 'waitcast' ), (string) $queue['name'] );
			} elseif ( 1 === count( $who ) ) {
				/* translators: 1: a queue's name, 2: an operator's display name. */
				$notices[] = sprintf( __( 'Only %2$s can serve %1$s. Without them, nobody calls from it.', 'waitcast' ), (string) $queue['name'], (string) reset( $who ) );
			}
		}
		return $notices;
	}

	/**
	 * Why a calendar linked to an active service of a location does not show
	 * on its issuers under "Book another day", one sentence each (#436): no
	 * longer offered, a source that does not book, or one that refuses the
	 * calendar now. With a calendar that can be booked, also whether no
	 * issuer of the location offers bookings. Each calendar is named once,
	 * with the first service that links it.
	 *
	 * @param int                                                                                      $location The location.
	 * @param list<array{services: list<array{name: string, active: bool, booking_calendar: string}>}> $queues   The location's queues, as queues() reads them.
	 * @return list<string>
	 */
	public static function calendarNotices( int $location, array $queues ): array {
		$names    = Sources::calendars();
		$notices  = array();
		$seen     = array();
		$bookable = false;
		foreach ( $queues as $queue ) {
			foreach ( $queue['services'] as $service ) {
				$key = $service['booking_calendar'];
				if ( '' === $key || ! $service['active'] || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$calendar     = $names[ $key ] ?? $key;
				$why          = Booking::unbookable( $key );
				if ( Booking::UNBOOKABLE_GONE === $why ) {
					/* translators: 1: a booking calendar, 2: a service's name. */
					$notices[] = sprintf( __( '%1$s, linked to %2$s, is no longer offered by its source. Choose another calendar for the service, or none.', 'waitcast' ), $calendar, $service['name'] );
				} elseif ( Booking::UNBOOKABLE_READS_ONLY === $why ) {
					/* translators: 1: a booking calendar, 2: a service's name. */
					$notices[] = sprintf( __( '%1$s, linked to %2$s: its source reads booking codes but does not book, so the issuers offer "I have a booking" for it and never "Book another day".', 'waitcast' ), $calendar, $service['name'] );
				} elseif ( Booking::UNBOOKABLE_REFUSED === $why ) {
					/* translators: 1: a booking calendar, 2: a service's name. */
					$notices[] = sprintf( __( '%1$s, linked to %2$s: its source does not let an issuer book it now, so the issuers leave it out of "Book another day". The calendar may be inactive or private, or open to signed-in people only; change that where the calendar is set up.', 'waitcast' ), $calendar, $service['name'] );
				} else {
					$bookable = true;
				}
			}
		}
		if ( $bookable && ! self::issuerBooks( $location ) ) {
			$notices[] = __( 'A calendar here can be booked, but no issuer of this location offers bookings. On Devices, open an issuer\'s Configure and set What this issuer offers to Bookings or Tickets and bookings.', 'waitcast' );
		}
		return $notices;
	}

	/**
	 * Whether an active issuer of a location serves the queue and books.
	 *
	 * @param int $location The location.
	 */
	private static function issuerBooks( int $location ): bool {
		foreach ( Devices::where(
			array(
				'location_id' => $location,
				'kind'        => Devices::KIND_ISSUER,
			)
		) as $device ) {
			if ( null === $device['revoked_at'] && Purpose::queues( Purpose::of( $device ) ) && Mode::books( Mode::of( $device ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Who left a free desk for a pause, why and since when (#202).
	 *
	 * @param array<string, int|string|null> $pause An open pause.
	 * @phpstan-param PauseRow $pause
	 * @return array{name: string, label: string, since: int}
	 */
	private static function pause( array $pause ): array {
		$user = get_userdata( $pause['user_id'] );
		return array(
			'name'  => false !== $user ? $user->display_name : '',
			'label' => $pause['reason_label'],
			'since' => $pause['started_at'],
		);
	}

	/**
	 * The location's services, id => name, for a desk narrowed to one.
	 *
	 * @param int $location The location.
	 * @return array<int, string>
	 */
	public static function serviceNames( int $location ): array {
		$names = array();
		foreach ( self::ordered( Services::where( array( 'location_id' => $location ) ) ) as $row ) {
			$names[ (int) $row['id'] ] = (string) $row['name'];
		}
		return $names;
	}

	/**
	 * Whether an operator holds a desk today: its location's working day
	 * (#348).
	 *
	 * @param array<string, mixed> $desk The desk's row.
	 * @param int                  $now  The moment.
	 */
	public static function heldToday( array $desk, int $now ): bool {
		return (bool) $desk['is_open'] && null !== $desk['opened_at'] && (int) $desk['opened_at'] >= Shift::dayStart( $now, (int) $desk['location_id'] );
	}

	/**
	 * The calendars a service may be linked to (#56): every registered
	 * source's, and a link stored on a service of this location whose
	 * calendar is no longer offered, so saving the form does not drop it
	 * unseen. Empty while no source is registered and no link is stored,
	 * which hides the column.
	 *
	 * @param array<int, mixed> $queues The location's queues, as the form shows them.
	 * @phpstan-param list<QueueView> $queues
	 * @return array<string, string> `<source>:<calendar>` => label.
	 */
	public static function calendars( array $queues ): array {
		$calendars = Sources::calendars();
		foreach ( $queues as $queue ) {
			foreach ( $queue['services'] as $service ) {
				$link = $service['booking_calendar'];
				if ( '' !== $link && ! isset( $calendars[ $link ] ) ) {
					/* translators: %s: a stored link to a booking calendar, such as "ffc:12". */
					$calendars[ $link ] = sprintf( __( 'No longer offered (%s)', 'waitcast' ), $link );
				}
			}
		}
		return $calendars;
	}

	/**
	 * The reason a column was refused, as a person reads it.
	 *
	 * @param WP_Error $error The model's error.
	 */
	public static function reason( WP_Error $error ): string {
		if ( Services::LETTER_TAKEN === $error->get_error_code() ) {
			return $error->get_error_message();
		}
		$data = $error->get_error_data();
		return match ( is_array( $data ) ? (string) ( $data['column'] ?? '' ) : '' ) {
			'name'                              => __( 'Give it a name, up to 100 characters.', 'waitcast' ),
			'label'                             => __( 'Give it a name, up to 50 characters.', 'waitcast' ),
			'position'                          => __( 'Use a whole number from 0 to 65535.', 'waitcast' ),
			'prefix_general'                    => __( 'Use one letter, A to Z.', 'waitcast' ),
			'queue_id'                          => __( 'Choose one of this location\'s queues.', 'waitcast' ),
			'service_id'                        => __( 'Choose one of this location\'s services.', 'waitcast' ),
			'booking_calendar'                  => __( 'Choose one of the listed calendars.', 'waitcast' ),
			'card_color'                        => __( 'Choose a card colour, or the panel colour.', 'waitcast' ),
			default                             => __( 'Choose one of the options.', 'waitcast' ),
		};
	}

	/**
	 * Save every queue and service the form posted.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function saveQueues( int $location, array $post, array &$errors ): ?string {
		$queues = is_array( $post['queues'] ?? null ) ? $post['queues'] : array();
		$locked = PriorityTiers::locked( PriorityTiers::lock( $location ) );
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $row ) {
			$input = $queues[ (int) $row['id'] ] ?? null;
			if ( ! is_array( $input ) ) {
				continue;
			}
			$data = array( 'name' => LocationsPage::text( $input['name'] ?? '' ) );
			// The sector code (#569) changes only while nothing is pending
			// here, like the numbering; the field is disabled then, so it
			// posts nothing and the stored code stays.
			if ( isset( $input['code'] ) && ! $locked ) {
				$code = strtoupper( LocationsPage::text( $input['code'] ) );
				if ( 1 !== preg_match( '/^[A-Z]{2,4}$/', $code ) ) {
					$errors[ 'queue.' . (int) $row['id'] . '.code' ] = __( 'Give the queue a code of 2 to 4 letters.', 'waitcast' );
					continue;
				}
				$data['code'] = $code;
			}
			self::record( 'queue', (int) $row['id'], Queues::update( (int) $row['id'], $data ), $errors );
		}
		$services = is_array( $post['services'] ?? null ) ? $post['services'] : array();
		foreach ( Services::where( array( 'location_id' => $location ) ) as $row ) {
			$input = $services[ (int) $row['id'] ] ?? null;
			if ( ! is_array( $input ) ) {
				continue;
			}
			$data = array(
				'name'           => LocationsPage::text( $input['name'] ?? '' ),
				'queue_id'       => LocationsPage::text( $input['queue_id'] ?? '' ),
				'prefix_general' => strtoupper( LocationsPage::text( $input['prefix_general'] ?? '' ) ),
				'active'         => ! empty( $input['active'] ),
			);
			// A form printed before the column existed keeps the stored target.
			if ( isset( $input['wait_target'] ) ) {
				$data['wait_target'] = LocationsPage::text( $input['wait_target'] );
			}
			// A form printed before the column existed keeps the stored colour.
			if ( isset( $input['card_color'] ) ) {
				$data['card_color'] = self::cardColor( $input );
			}
			// The select is printed only while a source offers calendars; a
			// form without it keeps the stored link.
			if ( isset( $input['booking_calendar'] ) ) {
				$calendar = LocationsPage::text( $input['booking_calendar'] );
				if ( '' !== $calendar && $calendar !== $row['booking_calendar'] && ! isset( Sources::calendars()[ $calendar ] ) ) {
					$errors[ 'service.' . (int) $row['id'] . '.booking_calendar' ] = __( 'Choose one of the listed calendars.', 'waitcast' );
					continue;
				}
				$data['booking_calendar'] = $calendar;
			}
			self::record( 'service', (int) $row['id'], Services::update( (int) $row['id'], $data ), $errors );
		}
		return array() === $errors ? LocationsPage::url( $location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ) : null;
	}

	/**
	 * Add a queue at the end.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function addQueue( int $location, array $post, array &$errors ): ?string {
		$id = Queues::insert(
			array(
				'location_id' => $location,
				'name'        => LocationsPage::text( $post['name'] ?? '' ),
				'position'    => self::nextPosition( Queues::where( array( 'location_id' => $location ) ) ),
			)
		);
		if ( $id instanceof WP_Error ) {
			$errors['new_queue.name'] = self::reason( $id );
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::TAB_QUEUES, array( 'done' => 'queue-added' ) );
	}

	/**
	 * Add a service at the end of the location's services.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function addService( int $location, array $post, array &$errors ): ?string {
		$id = Services::insert(
			array(
				'location_id'    => $location,
				'queue_id'       => LocationsPage::text( $post['queue_id'] ?? '' ),
				'name'           => LocationsPage::text( $post['name'] ?? '' ),
				'prefix_general' => strtoupper( LocationsPage::text( $post['prefix_general'] ?? '' ) ),
				'position'       => self::nextPosition( Services::where( array( 'location_id' => $location ) ) ),
			)
		);
		if ( $id instanceof WP_Error ) {
			$data                               = $id->get_error_data();
			$column                             = is_array( $data ) ? (string) ( $data['column'] ?? 'name' ) : 'name';
			$errors[ 'new_service.' . $column ] = self::reason( $id );
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::TAB_QUEUES, array( 'done' => 'service-added' ) );
	}

	/**
	 * Save every desk the form posted, and the queues each calls from.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function saveDesks( int $location, array $post, array &$errors ): ?string {
		$desks = is_array( $post['desks'] ?? null ) ? $post['desks'] : array();
		foreach ( Desks::where( array( 'location_id' => $location ) ) as $row ) {
			$id    = (int) $row['id'];
			$input = $desks[ $id ] ?? null;
			if ( ! is_array( $input ) ) {
				continue;
			}
			$serves = LocationsPage::text( $input['serves'] ?? '' );
			$saved  = Desks::update(
				$id,
				array(
					'label'      => LocationsPage::text( $input['label'] ?? '' ),
					'serves'     => $serves,
					// Only a desk narrowed to one service, or taking one first (#367), names one.
					'service_id' => Desks::namesService( $serves ) ? LocationsPage::text( $input['service_id'] ?? '' ) : null,
				)
			);
			if ( true === $saved ) {
				$saved = Desks::setQueues( $id, self::ids( $input['queues'] ?? array() ) );
			}
			self::record( 'desk', $id, $saved, $errors );
		}
		return array() === $errors ? LocationsPage::url( $location, LocationsPage::TAB_DESKS, array( 'done' => 'desks' ) ) : null;
	}

	/**
	 * Add a desk at the end, serving everything from every queue.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function addDesk( int $location, array $post, array &$errors ): ?string {
		$id = Desks::insert(
			array(
				'location_id' => $location,
				'label'       => LocationsPage::text( $post['label'] ?? '' ),
				'position'    => self::nextPosition( Desks::where( array( 'location_id' => $location ) ) ),
			)
		);
		if ( $id instanceof WP_Error ) {
			$errors['new_desk.label'] = self::reason( $id );
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::TAB_DESKS, array( 'done' => 'desk-added' ) );
	}

	/**
	 * Save how the location numbers its tickets and what opens their code
	 * (#569), refused while a desk is open or a ticket is pending there: a
	 * change of count mid-day would repeat or skip codes.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param array<string, string> $errors   Filled on a refusal.
	 */
	private static function saveNumbering( int $location, array $post, array &$errors ): ?string {
		if ( PriorityTiers::locked( PriorityTiers::lock( $location ) ) ) {
			$errors['numbering'] = __( 'The numbering cannot change while a desk is open or a ticket is pending here.', 'waitcast' );
			return null;
		}
		$numbering = Locations::NUMBERING_SEPARATE === ( $post['numbering'] ?? '' ) ? Locations::NUMBERING_SEPARATE : Locations::NUMBERING_SINGLE;
		$data      = array( 'numbering' => $numbering );
		// A form printed before the setting existed keeps the stored mode.
		if ( isset( $post['code_mode'] ) ) {
			$data['code_mode'] = Locations::CODE_SECTOR === $post['code_mode'] ? Locations::CODE_SECTOR : Locations::CODE_SERVICE;
		}
		$saved = Locations::update( $location, $data );
		if ( $saved instanceof WP_Error ) {
			$errors['numbering'] = $saved->get_error_message();
			return null;
		}
		return LocationsPage::url( $location, LocationsPage::TAB_QUEUES, array( 'done' => 'numbering' ) );
	}

	/**
	 * Save which operators work at the location (#210).
	 *
	 * @param int                  $location The location.
	 * @param array<string, mixed> $post     The post.
	 */
	private static function saveOperators( int $location, array $post ): string {
		$ticked = is_array( $post['operators'] ?? null ) ? array_values( array_map( array( LocationsPage::class, 'int' ), $post['operators'] ) ) : array();
		OperatorLocations::assign( $location, $ticked );
		// After the locations, so an operator who stopped working here loses
		// this location's queues (#363).
		OperatorQueues::assign( $location, is_array( $post['queues_served'] ?? null ) ? $post['queues_served'] : array() );
		return LocationsPage::url( $location, LocationsPage::TAB_DESKS, array( 'done' => 'operators' ) );
	}

	/**
	 * Delete a desk nobody holds today.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function deleteDesk( int $location, array $post, array &$errors ): ?string {
		$desk = Desks::find( LocationsPage::int( $post['desk'] ?? 0 ) );
		if ( null !== $desk && $location === (int) $desk['location_id'] && self::heldToday( $desk, time() ) ) {
			$errors['form'] = __( 'An operator holds this desk today. Delete it once the shift ends.', 'waitcast' );
			return null;
		}
		return self::delete( $location, LocationsPage::TAB_DESKS, $desk, array( Desks::class, 'delete' ), 'desk-deleted', $errors );
	}

	/**
	 * Delete a row of this location through its model, which may refuse; a
	 * row of another location, or one already gone, is left alone.
	 *
	 * @param int                            $location The location.
	 * @param string                         $tab      The tab to return to.
	 * @param array<string, mixed>|null      $row      The row.
	 * @param callable(int): (true|WP_Error) $delete The model's delete.
	 * @param string                         $done     The message of the redirect.
	 * @param array<string, string>          $errors   The errors.
	 */
	private static function delete( int $location, string $tab, ?array $row, callable $delete, string $done, array &$errors ): ?string {
		if ( null !== $row && $location === (int) $row['location_id'] ) {
			$deleted = $delete( (int) $row['id'] );
			if ( $deleted instanceof WP_Error ) {
				$errors['form'] = $deleted->get_error_message();
				return null;
			}
		}
		return LocationsPage::url( $location, $tab, array( 'done' => $done ) );
	}

	/**
	 * The card colour a service row posted (#345): a swatch's colour, '' for
	 * the panel's, or with `custom` the colour field's, in lowercase. The
	 * model refuses anything that is not `#rrggbb` then.
	 *
	 * @param array<mixed> $input The service's posted fields.
	 */
	private static function cardColor( array $input ): string {
		$choice = LocationsPage::text( $input['card_color'] ?? '' );
		if ( 'custom' === $choice ) {
			$choice = LocationsPage::text( $input['card_color_custom'] ?? '' );
		}
		return strtolower( $choice );
	}

	/**
	 * Keep a row's refusal under `<kind>.<id>.<column>`.
	 *
	 * @param string                $kind   `queue`, `service` or `desk`.
	 * @param int                   $id     The row.
	 * @param true|WP_Error         $saved  The model's answer.
	 * @param array<string, string> $errors The errors.
	 */
	private static function record( string $kind, int $id, true|WP_Error $saved, array &$errors ): void {
		if ( $saved instanceof WP_Error ) {
			$data                                        = $saved->get_error_data();
			$column                                      = is_array( $data ) ? (string) ( $data['column'] ?? 'form' ) : 'form';
			$errors[ $kind . '.' . $id . '.' . $column ] = self::reason( $saved );
		}
	}

	/**
	 * Rows by position, then by id.
	 *
	 * @param list<array<string, mixed>> $rows The rows.
	 * @return list<array<string, mixed>>
	 */
	private static function ordered( array $rows ): array {
		usort( $rows, static fn( array $a, array $b ): int => array( (int) $a['position'], (int) $a['id'] ) <=> array( (int) $b['position'], (int) $b['id'] ) );
		return $rows;
	}

	/**
	 * The position after the last row's.
	 *
	 * @param list<array<string, mixed>> $rows The rows.
	 */
	private static function nextPosition( array $rows ): int {
		$last = array() === $rows ? -1 : max( array_map( static fn( array $row ): int => (int) $row['position'], $rows ) );
		return min( 65535, $last + 1 );
	}

	/**
	 * Posted ids, positive and once each.
	 *
	 * @param mixed $values The input.
	 * @return list<int>
	 */
	private static function ids( mixed $values ): array {
		$ids = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			$id = LocationsPage::int( $value );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}
}
