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
use WaitCast\Model\QueueTerm;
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
 * A tab is one form, saved by the side column's Save changes (#575): each
 * row is written on its own, so the valid ones stay saved and a refused one
 * keeps what was typed, its reason under `<kind>.<id>.<column>`. Rows added
 * in the list post as `new_<kind>s[<key>]` and are inserted at the end, a
 * refused one under `new_<kind>.<key>.<column>`; rows marked for deletion
 * post their ids as `delete_<kind>s[]` and are deleted after the others are
 * saved, a deletion the model refuses (#46) under `<kind>.<id>.form`. Rows
 * are taken only from the location the form names, whatever ids it posts.
 *
 * @phpstan-type QueueView array{id: int, name: string, code: string, place: string, services: list<ServiceView>, own_hours: bool, hours: array<int, array{open: bool, opens: string, last_issue: string, closes: string}>, leftover: string, accept_forwarded_late: bool}
 * @phpstan-type ServiceView array{id: int, name: string, queue_id: int, prefix_general: string, active: bool, booking_calendar: string, wait_target: string, card_color: string}
 * @phpstan-import-type Pause from Pauses as PauseRow
 * @phpstan-type DeskView array{id: int, label: string, modes: array<int, string>, first: int, queues: list<int>, held_by: string, pause: array{name: string, label: string, since: int}|null}
 */
final class LocationStructure {

	/**
	 * The actions this class handles.
	 */
	public const ACTIONS = array( 'save_queues', 'save_desks' );

	/**
	 * The most rows one save may add of a kind, so a crafted post cannot
	 * insert without end.
	 */
	public const NEW_ROWS_MAX = 50;

	/**
	 * How many services Per service can tell apart: one letter each, A to Z.
	 */
	private const LETTERS = 26;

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
			'save_queues' => self::saveQueues( $location, $post, $errors ),
			'save_desks'  => self::saveDesks( $location, $post, $errors ),
			default       => null,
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
				'prefix_general'   => isset( $input['prefix_general'] ) ? LocationsPage::text( $input['prefix_general'] ) : (string) $row['prefix_general'],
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
			$day      = null !== $input && ! empty( $input['day_posted'] );
			$week     = $day && is_array( $old['queue_hours'][ $id ] ?? null ) ? $old['queue_hours'][ $id ] : null;
			$queues[] = array(
				'id'                    => $id,
				'name'                  => null !== $input ? LocationsPage::text( $input['name'] ?? '' ) : (string) $row['name'],
				'code'                  => null !== $input && isset( $input['code'] ) ? strtoupper( LocationsPage::text( $input['code'] ) ) : (string) $row['code'],
				'place'                 => null !== $input && isset( $input['place'] ) ? LocationsPage::text( $input['place'] ) : (string) $row['place'],
				'services'              => $services[ $id ] ?? array(),
				// Its hours and end of day (#577), as a refused save posted them.
				'own_hours'             => $day ? ! empty( $input['own_hours'] ) : (bool) $row['own_hours'],
				'hours'                 => LocationHours::week( $location, $id, $week ),
				'leftover'              => $day ? LocationsPage::text( $input['leftover'] ?? '' ) : (string) $row['leftover'],
				'accept_forwarded_late' => $day ? ! empty( $input['accept_forwarded_late'] ) : (bool) $row['accept_forwarded_late'],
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
				'id'      => $id,
				'label'   => null !== $input ? LocationsPage::text( $input['label'] ?? '' ) : (string) $row['label'],
				'modes'   => null !== $input ? self::modes( $input['modes'] ?? array() ) : Desks::modes( $id ),
				'first'   => null !== $input ? LocationsPage::int( $input['first'] ?? 0 ) : (int) $row['service_id'],
				'queues'  => null !== $input ? self::ids( $input['queues'] ?? array() ) : Desks::queues( $id ),
				'held_by' => false !== $holder ? $holder->display_name : '',
				'pause'   => false === $holder && isset( $pauses[ $id ] ) ? self::pause( $pauses[ $id ] ) : null,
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
	 * Save the Queues and services tab: every queue and service the form
	 * posted, the rows it added, the rows it marked for deletion, the ticket
	 * code and numbering, and who serves each queue.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function saveQueues( int $location, array $post, array &$errors ): ?string {
		$queues          = is_array( $post['queues'] ?? null ) ? $post['queues'] : array();
		$delete_queues   = self::ids( $post['delete_queues'] ?? array() );
		$delete_services = self::ids( $post['delete_services'] ?? array() );
		$locked          = PriorityTiers::locked( PriorityTiers::lock( $location ) );
		foreach ( Queues::where( array( 'location_id' => $location ) ) as $row ) {
			$input = $queues[ (int) $row['id'] ] ?? null;
			if ( ! is_array( $input ) || in_array( (int) $row['id'], $delete_queues, true ) ) {
				continue;
			}
			$data = self::queueData( $input, $locked, 'queue.' . (int) $row['id'] . '.code', $errors );
			if ( null !== $data ) {
				self::record( 'queue', (int) $row['id'], Queues::update( (int) $row['id'], $data + self::queueDay( $input ) ), $errors );
			}
			if ( ! empty( $input['day_posted'] ) ) {
				$week = is_array( $post['queue_hours'][ (int) $row['id'] ] ?? null ) ? $post['queue_hours'][ (int) $row['id'] ] : array();
				foreach ( LocationHours::saveWeek( $location, (int) $row['id'], $week ) as $weekday => $error ) {
					$errors[ 'queue_hours.' . (int) $row['id'] . '.' . $weekday ] = $error;
				}
			}
		}
		$services = is_array( $post['services'] ?? null ) ? $post['services'] : array();
		foreach ( Services::where( array( 'location_id' => $location ) ) as $row ) {
			$input = $services[ (int) $row['id'] ] ?? null;
			if ( ! is_array( $input ) || in_array( (int) $row['id'], $delete_services, true ) ) {
				continue;
			}
			$data = self::serviceData( $input, (string) $row['booking_calendar'], 'service.' . (int) $row['id'] . '.booking_calendar', $errors );
			if ( null !== $data ) {
				self::record( 'service', (int) $row['id'], Services::update( (int) $row['id'], $data ), $errors );
			}
		}
		// Before the queues added now, which every operator ticked on all of
		// today's queues serves too.
		if ( ! empty( $post['queue_operators_posted'] ) ) {
			self::saveQueueOperators( $location, $post, $delete_queues, $errors );
		}
		self::addQueues( $location, $post, $locked, $errors );
		self::addServices( $location, $post, $errors );
		// Services before queues: a queue is deleted only once it holds none.
		foreach ( $delete_services as $id ) {
			self::deleteRow( 'service', $location, Services::find( $id ), array( Services::class, 'delete' ), $errors );
		}
		foreach ( $delete_queues as $id ) {
			self::deleteRow( 'queue', $location, Queues::find( $id ), array( Queues::class, 'delete' ), $errors );
		}
		if ( isset( $post['numbering'] ) ) {
			self::saveNumbering( $location, $post, $locked, $errors );
		}
		// Apart from the numbering, which a desk open today locks: the term
		// only renames the screens (#583). A form printed before it keeps it.
		if ( isset( $post['queue_term'] ) ) {
			$saved = Locations::update( $location, array( 'queue_term' => QueueTerm::of( array( 'queue_term' => (string) $post['queue_term'] ) ) ) );
			if ( $saved instanceof WP_Error ) {
				$errors['queue_term'] = $saved->get_error_message();
			}
		}
		return array() === $errors ? LocationsPage::url( $location, LocationsPage::TAB_QUEUES, array( 'done' => 'queues' ) ) : null;
	}

	/**
	 * A queue's hours and end of day as posted (#577), only when its card
	 * posted them, so a form without them keeps what is stored. The model
	 * checks the leftover rule against its values.
	 *
	 * @param array<mixed> $input The queue's posted fields.
	 * @return array<string, mixed>
	 */
	private static function queueDay( array $input ): array {
		if ( empty( $input['day_posted'] ) ) {
			return array();
		}
		return array(
			'own_hours'             => ! empty( $input['own_hours'] ),
			'leftover'              => LocationsPage::text( $input['leftover'] ?? '' ),
			'accept_forwarded_late' => ! empty( $input['accept_forwarded_late'] ),
		);
	}

	/**
	 * A queue's columns as posted, or null when its sector code is refused.
	 * The sector code (#569) changes only while nothing is pending here,
	 * like the numbering; the field is disabled then, so it posts nothing
	 * and the stored code stays.
	 *
	 * @param array<mixed>          $input  The queue's posted fields.
	 * @param bool                  $locked Whether codes are locked now.
	 * @param string                $key    Where a refused code's reason goes.
	 * @param array<string, string> $errors The errors.
	 * @return array<string, string>|null
	 */
	private static function queueData( array $input, bool $locked, string $key, array &$errors ): ?array {
		$data = array( 'name' => LocationsPage::text( $input['name'] ?? '' ) );
		// Where it is (#585) is not part of the code, so the lock leaves it free.
		if ( isset( $input['place'] ) ) {
			$data['place'] = LocationsPage::text( $input['place'] );
		}
		if ( isset( $input['code'] ) && ! $locked ) {
			$code = strtoupper( LocationsPage::text( $input['code'] ) );
			// A queue added with no code takes one suggested from its name.
			if ( ( '' !== $code || ! str_starts_with( $key, 'new_' ) ) && 1 !== preg_match( '/^[A-Z]{2,4}$/', $code ) ) {
				$errors[ $key ] = __( 'Give the queue a code of 2 to 4 letters.', 'waitcast' );
				return null;
			}
			$data['code'] = $code;
		}
		return $data;
	}

	/**
	 * A service's columns as posted, or null when its calendar is refused.
	 *
	 * @param array<mixed>          $input  The service's posted fields.
	 * @param string                $stored The calendar stored on it, '' for a new one.
	 * @param string                $key    Where a refused calendar's reason goes.
	 * @param array<string, string> $errors The errors.
	 * @return array<string, mixed>|null
	 */
	private static function serviceData( array $input, string $stored, string $key, array &$errors ): ?array {
		$data = array(
			'name'     => LocationsPage::text( $input['name'] ?? '' ),
			'queue_id' => LocationsPage::text( $input['queue_id'] ?? '' ),
			'active'   => ! empty( $input['active'] ),
		);
		// Per sector the letter is not printed, so the stored one stays.
		if ( isset( $input['prefix_general'] ) ) {
			$data['prefix_general'] = strtoupper( LocationsPage::text( $input['prefix_general'] ) );
		}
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
			if ( '' !== $calendar && $calendar !== $stored && ! isset( Sources::calendars()[ $calendar ] ) ) {
				$errors[ $key ] = __( 'Choose one of the listed calendars.', 'waitcast' );
				return null;
			}
			$data['booking_calendar'] = $calendar;
		}
		return $data;
	}

	/**
	 * Insert the queues added in the list, at the end; a queue added with
	 * no code takes the one suggested from its name.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param bool                  $locked   Whether codes are locked now.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function addQueues( int $location, array $post, bool $locked, array &$errors ): void {
		foreach ( self::added( $post['new_queues'] ?? null ) as $key => $input ) {
			$data = self::queueData( $input, $locked, 'new_queue.' . $key . '.code', $errors );
			if ( null === $data ) {
				continue;
			}
			$id = Queues::insert(
				$data + array(
					'location_id' => $location,
					'position'    => self::nextPosition( Queues::where( array( 'location_id' => $location ) ) ),
				)
			);
			self::record( 'new_queue', $key, $id, $errors );
		}
	}

	/**
	 * Insert the services added in the list, at the end of the location's
	 * services; one added with no letter takes a free one.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function addServices( int $location, array $post, array &$errors ): void {
		foreach ( self::added( $post['new_services'] ?? null ) as $key => $input ) {
			$data = self::serviceData( $input, '', 'new_service.' . $key . '.booking_calendar', $errors );
			if ( null === $data ) {
				continue;
			}
			if ( '' === ( $data['prefix_general'] ?? '' ) ) {
				unset( $data['prefix_general'] );
			}
			$id = Services::insert(
				$data + array(
					'location_id' => $location,
					'position'    => self::nextPosition( Services::where( array( 'location_id' => $location ) ) ),
				)
			);
			self::record( 'new_service', $key, $id, $errors );
		}
	}

	/**
	 * A desk's posted modes by service id (#581), each one of
	 * {@see Desks::MODES}; anything else is left out, so it is served in
	 * full.
	 *
	 * @param mixed $posted The posted `modes`.
	 * @return array<int, string>
	 */
	private static function modes( mixed $posted ): array {
		$modes = array();
		foreach ( is_array( $posted ) ? $posted : array() as $service => $mode ) {
			$service = LocationsPage::int( $service );
			if ( $service > 0 && is_string( $mode ) && in_array( $mode, Desks::MODES, true ) ) {
				$modes[ $service ] = $mode;
			}
		}
		return $modes;
	}

	/**
	 * The rows a list added, by their key: only arrays with a name typed,
	 * at most {@see NEW_ROWS_MAX}. A row left empty is dropped, the way an
	 * empty "add" line is.
	 *
	 * @param mixed $posted The posted `new_<kind>s`.
	 * @return array<int, array<mixed>>
	 */
	private static function added( mixed $posted ): array {
		$rows = array();
		foreach ( is_array( $posted ) ? $posted : array() as $key => $input ) {
			$key = LocationsPage::int( $key );
			if ( $key > 0 && is_array( $input ) && '' !== LocationsPage::text( $input['name'] ?? $input['label'] ?? '' ) ) {
				$rows[ $key ] = $input;
			}
			if ( count( $rows ) >= self::NEW_ROWS_MAX ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * Save the Desks and operators tab: every desk the form posted and the
	 * queues each calls from, the desks it added, the desks it marked for
	 * deletion, and which operators work at the location.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function saveDesks( int $location, array $post, array &$errors ): ?string {
		$desks  = is_array( $post['desks'] ?? null ) ? $post['desks'] : array();
		$delete = self::ids( $post['delete_desks'] ?? array() );
		foreach ( Desks::where( array( 'location_id' => $location ) ) as $row ) {
			$id    = (int) $row['id'];
			$input = $desks[ $id ] ?? null;
			if ( ! is_array( $input ) || in_array( $id, $delete, true ) ) {
				continue;
			}
			$first = LocationsPage::int( $input['first'] ?? 0 );
			$saved = Desks::update(
				$id,
				array(
					'label'      => LocationsPage::text( $input['label'] ?? '' ),
					// The one service the desk takes first (#367), or none.
					'service_id' => $first > 0 ? $first : null,
				)
			);
			if ( true === $saved ) {
				$saved = Desks::setQueues( $id, self::ids( $input['queues'] ?? array() ) );
			}
			// After the queues, which decide the services it must serve one of (#581).
			if ( true === $saved && is_array( $input['modes'] ?? null ) ) {
				$saved = Desks::setModes( $id, self::modes( $input['modes'] ) );
			}
			self::record( 'desk', $id, $saved, $errors );
		}
		// A desk added in the list serves everything from every queue.
		foreach ( self::added( $post['new_desks'] ?? null ) as $key => $input ) {
			$id = Desks::insert(
				array(
					'location_id' => $location,
					'label'       => LocationsPage::text( $input['label'] ?? '' ),
					'position'    => self::nextPosition( Desks::where( array( 'location_id' => $location ) ) ),
				)
			);
			self::record( 'new_desk', $key, $id, $errors );
		}
		foreach ( $delete as $id ) {
			$desk = Desks::find( $id );
			if ( null !== $desk && $location === (int) $desk['location_id'] && self::heldToday( $desk, time() ) ) {
				$errors[ 'desk.' . $id . '.form' ] = __( 'An operator holds this desk today. Delete it once the shift ends.', 'waitcast' );
				continue;
			}
			self::deleteRow( 'desk', $location, $desk, array( Desks::class, 'delete' ), $errors );
		}
		// The operator list is printed only while some account may call tickets.
		if ( ! empty( $post['operators_posted'] ) ) {
			OperatorLocations::assign( $location, is_array( $post['operators'] ?? null ) ? array_values( array_map( array( LocationsPage::class, 'int' ), $post['operators'] ) ) : array() );
			// After the locations, so an operator who stopped working here
			// loses this location's queues (#363).
			OperatorQueues::prune( $location );
		}
		return array() === $errors ? LocationsPage::url( $location, LocationsPage::TAB_DESKS, array( 'done' => 'desks' ) ) : null;
	}

	/**
	 * Save how the location numbers its tickets and what opens their code
	 * (#569), refused while a desk is open or a ticket is pending there: a
	 * change of count mid-day would repeat or skip codes. The fields are
	 * disabled then, so a form saved while locked posts none of them.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The unslashed post.
	 * @param bool                  $locked   Whether the numbering is locked now.
	 * @param array<string, string> $errors   Filled on a refusal.
	 */
	private static function saveNumbering( int $location, array $post, bool $locked, array &$errors ): void {
		if ( $locked ) {
			$errors['numbering'] = __( 'The numbering cannot change while a desk is open or a ticket is pending here.', 'waitcast' );
			return;
		}
		$numbering = Locations::NUMBERING_SEPARATE === ( $post['numbering'] ?? '' ) ? Locations::NUMBERING_SEPARATE : Locations::NUMBERING_SINGLE;
		$data      = array( 'numbering' => $numbering );
		// A form printed before the setting existed keeps the stored mode.
		if ( isset( $post['code_mode'] ) ) {
			$data['code_mode'] = Locations::CODE_SECTOR === $post['code_mode'] ? Locations::CODE_SECTOR : Locations::CODE_SERVICE;
			// Per service gives each service one of 26 letters.
			$services = count( Services::where( array( 'location_id' => $location ) ) );
			if ( Locations::CODE_SERVICE === $data['code_mode'] && $services > self::LETTERS ) {
				$errors['numbering'] = sprintf(
					/* translators: %d: how many services the location has. */
					__( 'Per service gives each service one letter, A to Z, and this location has %d services. Keep Per sector, or remove services first.', 'waitcast' ),
					$services
				);
				return;
			}
		}
		$saved = Locations::update( $location, $data );
		if ( $saved instanceof WP_Error ) {
			$errors['numbering'] = $saved->get_error_message();
		}
	}

	/**
	 * Save who serves each queue (#363, #575), posted per queue as
	 * `queue_operators[<queue>][]` and stored per operator: an operator
	 * posted on every queue of the location serves every queue, which is
	 * stored as none so a queue added later is theirs too. An operator
	 * posted on none is refused, because none means every queue; to stop
	 * them working here they leave the location on the Desks tab.
	 *
	 * @param int                   $location The location.
	 * @param array<string, mixed>  $post     The post.
	 * @param int[]                 $deleting The queues marked for deletion, which count for nobody.
	 * @param array<string, string> $errors   The errors.
	 */
	private static function saveQueueOperators( int $location, array $post, array $deleting, array &$errors ): void {
		$queues = array_values( array_diff( array_map( static fn( array $row ): int => (int) $row['id'], Queues::where( array( 'location_id' => $location ) ) ), $deleting ) );
		if ( array() === $queues ) {
			return;
		}
		$posted = is_array( $post['queue_operators'] ?? null ) ? $post['queue_operators'] : array();
		$ticked = array();
		foreach ( $queues as $queue ) {
			foreach ( self::ids( $posted[ $queue ] ?? array() ) as $user ) {
				$ticked[ $user ][] = $queue;
			}
		}
		foreach ( self::limitable( $location ) as $user => $name ) {
			$mine = $ticked[ $user ] ?? array();
			if ( array() === $mine ) {
				/* translators: %s: an operator's display name. */
				$errors[ 'operator.' . $user ] = sprintf( __( '%s serves no queue. Move them under Serving on the queues they serve, or back to Available under Operators of this location on the Desks tab so they stop working here.', 'waitcast' ), $name );
				continue;
			}
			OperatorQueues::set( $user, $location, array() === array_diff( $queues, $mine ) ? array() : $mine );
		}
	}

	/**
	 * The operators a queue card lists (#575): those who may serve at the
	 * location and are limited by queues, id => display name; a manager is
	 * never limited.
	 *
	 * @param int $location The location.
	 * @return array<int, string>
	 */
	public static function limitable( int $location ): array {
		$operators = array();
		foreach ( OperatorLocations::operators() as $id => $name ) {
			if ( ! OperatorQueues::unlimited( $id ) && OperatorLocations::allows( $id, $location ) ) {
				$operators[ $id ] = $name;
			}
		}
		return $operators;
	}

	/**
	 * Delete a row of this location through its model, which may refuse,
	 * the reason kept under `<kind>.<id>.form`; a row of another location,
	 * or one already gone, is left alone.
	 *
	 * @param string                         $kind     `queue`, `service` or `desk`.
	 * @param int                            $location The location.
	 * @param array<string, mixed>|null      $row      The row.
	 * @param callable(int): (true|WP_Error) $delete The model's delete.
	 * @param array<string, string>          $errors   The errors.
	 */
	private static function deleteRow( string $kind, int $location, ?array $row, callable $delete, array &$errors ): void {
		if ( null === $row || $location !== (int) $row['location_id'] ) {
			return;
		}
		$deleted = $delete( (int) $row['id'] );
		if ( $deleted instanceof WP_Error ) {
			$errors[ $kind . '.' . (int) $row['id'] . '.form' ] = $deleted->get_error_message();
		}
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
	 * @param string                $kind   `queue`, `service` or `desk`, or `new_` and one of them for a row added in the list.
	 * @param int                   $id     The row, or the added row's key.
	 * @param int|true|WP_Error     $saved  The model's answer.
	 * @param array<string, string> $errors The errors.
	 */
	private static function record( string $kind, int $id, int|true|WP_Error $saved, array &$errors ): void {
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
