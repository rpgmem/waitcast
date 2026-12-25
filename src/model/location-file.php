<?php
/**
 * A location's setup as a file.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Content\ContentFile;
use WaitCast\Queue\CallOrder;
use WP_Error;

/**
 * Exports a location's setup and builds a new location from it (#742): the
 * location's settings and call order, its opening hours and closed days
 * ahead, its queues, services and desks, with what each desk serves.
 *
 * References inside the file are local keys (`queue:1`, `service:3`,
 * `desk:2`), numbered in the order the screens list the rows, never database
 * ids, so a file reads the same whichever site wrote it.
 *
 * What is state, a secret or personal data never leaves: tickets, counters,
 * figures, devices and pairings, the day's close, who holds a desk, users and
 * their access. A service's booking calendar travels as information only:
 * it belongs to the location it came from, so an import leaves it unset and
 * says which to link again.
 *
 * The panels' content travels as far as it works on another site; see
 * {@see ContentFile} for what is left out and why.
 *
 * An import always creates a new location. The file is checked whole first
 * (its shape, its keys, its references); the rows then go through the same
 * insert() the admin forms use, inside a location created switched off. If
 * any row is refused, that location is deleted with everything written into
 * it, so a refused file leaves nothing behind.
 *
 * @phpstan-type FileQueue array{key: string, name: string, code: string, place: string, position: int, own_hours: bool, leftover: string, accept_forwarded_late: bool}
 * @phpstan-type FileService array{key: string, queue: string, name: string, prefix_general: string, position: int, active: bool, booking_calendar: string, wait_target: int, card_color: string}
 * @phpstan-type FileDesk array{key: string, label: string, service: string|null, position: int, queues: list<string>, modes: array<string, string>}
 * @phpstan-type FileHours array{queue: string|null, weekday: int, opens: string, closes: string, last_issue: string}
 * @phpstan-type FileClosure array{day: string, label: string}
 * @phpstan-import-type FileItem from ContentFile
 * @phpstan-import-type LeftOut from ContentFile
 * @phpstan-type File array{format: int, location: array<string, mixed>, call_order: array<mixed>|null, hours: list<FileHours>, closures: list<FileClosure>, queues: list<FileQueue>, services: list<FileService>, desks: list<FileDesk>, content: list<FileItem>, content_left_out: list<LeftOut>}
 * @phpstan-type Counts array{queues: int, services: int, desks: int, hours: int, closures: int, content: int}
 */
final class LocationFile {

	/**
	 * The file's format. A file of another format is refused.
	 */
	public const FORMAT = 1;

	/**
	 * The largest file read, in bytes: far above any real location.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * The most rows of each kind a file may hold.
	 */
	public const MAX_ROWS = 200;

	/**
	 * The location's columns a file carries. The day's close and the call
	 * order are not among them: the first is state, the second travels on
	 * its own.
	 */
	private const LOCATION_COLUMNS = array( 'name', 'active', 'play_order', 'music_order', 'latitude', 'longitude', 'place', 'paper_header', 'paper_follow_note', 'paper_panel_note', 'absent_marking', 'absent_full_names', 'day_turnover', 'close_by_operators', 'close_desk_rule', 'numbering', 'code_mode', 'queue_term', 'follow_alert_ahead' );

	/**
	 * A location's setup, or null when it does not exist.
	 *
	 * @param int    $location The location's id.
	 * @param string $today    The first closed day carried, `Y-m-d`; earlier ones are history.
	 * @return File|null
	 */
	public static function export( int $location, string $today ): ?array {
		$row = Locations::find( $location );
		if ( null === $row ) {
			return null;
		}
		$fields = array();
		foreach ( self::LOCATION_COLUMNS as $column ) {
			$fields[ $column ] = $row[ $column ];
		}

		$queue_keys = array();
		$queues     = array();
		foreach ( Queues::where( array( 'location_id' => $location ), 'position' ) as $n => $queue ) {
			$key                              = 'queue:' . ( $n + 1 );
			$queue_keys[ (int) $queue['id'] ] = $key;
			$queues[]                         = array(
				'key'                   => $key,
				'name'                  => (string) $queue['name'],
				'code'                  => (string) $queue['code'],
				'place'                 => (string) $queue['place'],
				'position'              => (int) $queue['position'],
				'own_hours'             => (bool) $queue['own_hours'],
				'leftover'              => (string) $queue['leftover'],
				'accept_forwarded_late' => (bool) $queue['accept_forwarded_late'],
			);
		}

		$service_keys = array();
		$services     = array();
		foreach ( Services::where( array( 'location_id' => $location ), 'position' ) as $n => $service ) {
			$key                                  = 'service:' . ( $n + 1 );
			$service_keys[ (int) $service['id'] ] = $key;
			$services[]                           = array(
				'key'              => $key,
				'queue'            => $queue_keys[ (int) $service['queue_id'] ] ?? '',
				'name'             => (string) $service['name'],
				'prefix_general'   => (string) $service['prefix_general'],
				'position'         => (int) $service['position'],
				'active'           => (bool) $service['active'],
				'booking_calendar' => (string) $service['booking_calendar'],
				'wait_target'      => (int) $service['wait_target'],
				'card_color'       => (string) $service['card_color'],
			);
		}

		$desks = array();
		foreach ( Desks::where( array( 'location_id' => $location ), 'position' ) as $n => $desk ) {
			$modes = array();
			foreach ( Desks::modes( (int) $desk['id'] ) as $service => $mode ) {
				if ( isset( $service_keys[ $service ] ) ) {
					$modes[ $service_keys[ $service ] ] = $mode;
				}
			}
			ksort( $modes, SORT_NATURAL );
			$served = array();
			foreach ( Desks::queues( (int) $desk['id'] ) as $queue ) {
				if ( isset( $queue_keys[ $queue ] ) ) {
					$served[] = $queue_keys[ $queue ];
				}
			}
			sort( $served, SORT_NATURAL );
			$desks[] = array(
				'key'      => 'desk:' . ( $n + 1 ),
				'label'    => (string) $desk['label'],
				'service'  => null === $desk['service_id'] ? null : ( $service_keys[ (int) $desk['service_id'] ] ?? null ),
				'position' => (int) $desk['position'],
				'queues'   => $served,
				'modes'    => $modes,
			);
		}

		$hours = array();
		foreach ( OpeningHours::where( array( 'location_id' => $location ) ) as $line ) {
			$queue = (int) $line['queue_id'];
			if ( 0 !== $queue && ! isset( $queue_keys[ $queue ] ) ) {
				continue;
			}
			$hours[] = array(
				'queue'      => 0 === $queue ? null : $queue_keys[ $queue ],
				'weekday'    => (int) $line['weekday'],
				'opens'      => substr( (string) $line['opens'], 0, 5 ),
				'closes'     => substr( (string) $line['closes'], 0, 5 ),
				'last_issue' => substr( (string) $line['last_issue'], 0, 5 ),
			);
		}
		usort( $hours, static fn( array $a, array $b ): int => array( (string) $a['queue'], $a['weekday'] ) <=> array( (string) $b['queue'], $b['weekday'] ) );

		$closures = array();
		foreach ( Closures::where( array( 'location_id' => $location ), 'day' ) as $closure ) {
			if ( (string) $closure['day'] >= $today ) {
				$closures[] = array(
					'day'   => (string) $closure['day'],
					'label' => (string) $closure['label'],
				);
			}
		}

		$content = ContentFile::export( $location );
		return array(
			'format'           => self::FORMAT,
			'location'         => $fields,
			'call_order'       => CallOrder::own( $location ),
			'hours'            => $hours,
			'closures'         => $closures,
			'queues'           => $queues,
			'services'         => $services,
			'desks'            => $desks,
			'content'          => $content['items'],
			'content_left_out' => $content['left_out'],
		);
	}

	/**
	 * A file read and checked whole, without writing anything.
	 *
	 * @param string $body The file's text.
	 * @return File|WP_Error The file in its checked shape, or why it is refused.
	 */
	public static function read( string $body ): array|WP_Error {
		if ( '' === trim( $body ) ) {
			return self::refused( __( 'The file is empty.', 'waitcast' ) );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::refused( __( 'The file is too large to be a location export.', 'waitcast' ) );
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return self::refused( __( 'The file is not a WaitCast location export: it is not valid JSON.', 'waitcast' ) );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) ) {
			return self::refused( __( 'The file is not a WaitCast location export of a format this version reads.', 'waitcast' ) );
		}
		if ( ! is_array( $data['location'] ?? null ) ) {
			return self::refused( __( 'The file holds no location.', 'waitcast' ) );
		}
		$location = array();
		foreach ( self::LOCATION_COLUMNS as $column ) {
			if ( array_key_exists( $column, $data['location'] ) ) {
				if ( ! is_scalar( $data['location'][ $column ] ) ) {
					return self::bad( 'location' );
				}
				$location[ $column ] = $data['location'][ $column ];
			}
		}
		$call_order = $data['call_order'] ?? null;
		if ( null !== $call_order && ! is_array( $call_order ) ) {
			return self::bad( 'call_order' );
		}

		$lists = array();
		foreach ( array( 'hours', 'closures', 'queues', 'services', 'desks' ) as $list ) {
			$rows = $data[ $list ] ?? array();
			if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > self::MAX_ROWS ) {
				return self::bad( $list );
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return self::bad( $list );
				}
			}
			$lists[ $list ] = $rows;
		}

		$queues = array();
		$keys   = array();
		foreach ( $lists['queues'] as $row ) {
			$key = self::key( $row['key'] ?? null, 'queue', $keys );
			if ( null === $key || ! self::strings( $row, array( 'name', 'code', 'place', 'leftover' ) ) || ! self::ints( $row, array( 'position' ) ) || ! self::bools( $row, array( 'own_hours', 'accept_forwarded_late' ) ) ) {
				return self::bad( 'queues' );
			}
			$queues[] = array(
				'key'                   => $key,
				'name'                  => (string) ( $row['name'] ?? '' ),
				'code'                  => (string) ( $row['code'] ?? '' ),
				'place'                 => (string) ( $row['place'] ?? '' ),
				'position'              => (int) ( $row['position'] ?? 0 ),
				'own_hours'             => (bool) ( $row['own_hours'] ?? false ),
				'leftover'              => (string) ( $row['leftover'] ?? '' ),
				'accept_forwarded_late' => (bool) ( $row['accept_forwarded_late'] ?? false ),
			);
		}
		if ( array() === $queues ) {
			return self::refused( __( 'The file holds no queue; a location needs at least one.', 'waitcast' ) );
		}

		$services = array();
		foreach ( $lists['services'] as $row ) {
			$key = self::key( $row['key'] ?? null, 'service', $keys );
			if ( null === $key || ! isset( $keys[ $row['queue'] ?? '' ] ) || ! str_starts_with( (string) $row['queue'], 'queue:' ) || ! self::strings( $row, array( 'name', 'prefix_general', 'booking_calendar', 'card_color' ) ) || ! self::ints( $row, array( 'position', 'wait_target' ) ) || ! self::bools( $row, array( 'active' ) ) ) {
				return self::bad( 'services' );
			}
			$services[] = array(
				'key'              => $key,
				'queue'            => (string) $row['queue'],
				'name'             => (string) ( $row['name'] ?? '' ),
				'prefix_general'   => (string) ( $row['prefix_general'] ?? '' ),
				'position'         => (int) ( $row['position'] ?? 0 ),
				'active'           => (bool) ( $row['active'] ?? true ),
				'booking_calendar' => (string) ( $row['booking_calendar'] ?? '' ),
				'wait_target'      => (int) ( $row['wait_target'] ?? 0 ),
				'card_color'       => (string) ( $row['card_color'] ?? '' ),
			);
		}

		$desks = array();
		foreach ( $lists['desks'] as $row ) {
			$key     = self::key( $row['key'] ?? null, 'desk', $keys );
			$service = $row['service'] ?? null;
			$served  = $row['queues'] ?? array();
			$modes   = $row['modes'] ?? array();
			if ( null === $key || ! self::strings( $row, array( 'label' ) ) || ! self::ints( $row, array( 'position' ) )
				|| ( null !== $service && ! self::refersTo( $service, 'service', $keys ) )
				|| ! is_array( $served ) || ! array_is_list( $served ) || ! is_array( $modes ) ) {
				return self::bad( 'desks' );
			}
			foreach ( $served as $queue ) {
				if ( ! self::refersTo( $queue, 'queue', $keys ) ) {
					return self::bad( 'desks' );
				}
			}
			foreach ( $modes as $target => $mode ) {
				if ( ! self::refersTo( $target, 'service', $keys ) || ! is_string( $mode ) ) {
					return self::bad( 'desks' );
				}
			}
			$desks[] = array(
				'key'      => $key,
				'label'    => (string) ( $row['label'] ?? '' ),
				'service'  => null === $service ? null : (string) $service,
				'position' => (int) ( $row['position'] ?? 0 ),
				'queues'   => array_values( array_map( 'strval', $served ) ),
				'modes'    => array_map( 'strval', $modes ),
			);
		}

		$hours = array();
		foreach ( $lists['hours'] as $row ) {
			$queue = $row['queue'] ?? null;
			if ( ( null !== $queue && ! self::refersTo( $queue, 'queue', $keys ) ) || ! self::ints( $row, array( 'weekday' ) ) || ! self::strings( $row, array( 'opens', 'closes', 'last_issue' ) ) ) {
				return self::bad( 'hours' );
			}
			$hours[] = array(
				'queue'      => null === $queue ? null : (string) $queue,
				'weekday'    => (int) ( $row['weekday'] ?? -1 ),
				'opens'      => (string) ( $row['opens'] ?? '' ),
				'closes'     => (string) ( $row['closes'] ?? '' ),
				'last_issue' => (string) ( $row['last_issue'] ?? '' ),
			);
		}

		$closures = array();
		foreach ( $lists['closures'] as $row ) {
			if ( ! self::strings( $row, array( 'day', 'label' ) ) ) {
				return self::bad( 'closures' );
			}
			$closures[] = array(
				'day'   => (string) ( $row['day'] ?? '' ),
				'label' => (string) ( $row['label'] ?? '' ),
			);
		}

		$content = ContentFile::read( $data['content'] ?? null, $data['content_left_out'] ?? null, self::MAX_ROWS );
		if ( $content instanceof WP_Error ) {
			return $content;
		}
		return array(
			'format'           => self::FORMAT,
			'location'         => $location,
			'call_order'       => $call_order,
			'hours'            => $hours,
			'closures'         => $closures,
			'queues'           => $queues,
			'services'         => $services,
			'desks'            => $desks,
			'content'          => $content['items'],
			'content_left_out' => $content['left_out'],
		);
	}

	/**
	 * What an import of a checked file creates.
	 *
	 * @param array $file The file, as read() returned it.
	 * @phpstan-param File $file
	 * @return Counts
	 */
	public static function counts( array $file ): array {
		return array(
			'queues'   => count( $file['queues'] ),
			'services' => count( $file['services'] ),
			'desks'    => count( $file['desks'] ),
			'hours'    => count( $file['hours'] ),
			'closures' => count( $file['closures'] ),
			'content'  => count( $file['content'] ),
		);
	}

	/**
	 * What an import of a checked file will not bring, one line each.
	 *
	 * @param array $file The file, as read() returned it.
	 * @phpstan-param File $file
	 * @return list<string>
	 */
	public static function notes( array $file ): array {
		return ContentFile::notes(
			array(
				'items'    => $file['content'],
				'left_out' => $file['content_left_out'],
			)
		);
	}

	/**
	 * The booking calendars the file's services linked, which an import
	 * leaves unset: service name => calendar.
	 *
	 * @param array $file The file, as read() returned it.
	 * @phpstan-param File $file
	 * @return array<string, string>
	 */
	public static function calendars( array $file ): array {
		$linked = array();
		foreach ( $file['services'] as $service ) {
			if ( '' !== $service['booking_calendar'] ) {
				$linked[ $service['name'] ] = $service['booking_calendar'];
			}
		}
		return $linked;
	}

	/**
	 * Create a new location from a checked file.
	 *
	 * @param array  $file The file, as read() returned it.
	 * @phpstan-param File $file
	 * @param string $name The new location's name.
	 * @return int|WP_Error The new location's id, or why a row was refused; nothing is kept then.
	 */
	public static function import( array $file, string $name ): int|WP_Error {
		$active           = (bool) ( $file['location']['active'] ?? true );
		$fields           = $file['location'];
		$fields['name']   = $name;
		$fields['active'] = false;
		$location         = Locations::insert( $fields );
		if ( $location instanceof WP_Error ) {
			return self::rowRefused( __( 'the location', 'waitcast' ), $location );
		}
		$done = self::fill( $location, $file );
		if ( true === $done ) {
			$done = Locations::update( $location, array( 'active' => $active ) );
		}
		if ( $done instanceof WP_Error ) {
			Locations::delete( $location );
			return $done;
		}
		return $location;
	}

	/**
	 * Write the file's rows into a location created for them.
	 *
	 * @param int   $location The new location.
	 * @param array $file     The file.
	 * @phpstan-param File $file
	 * @return true|WP_Error
	 */
	private static function fill( int $location, array $file ): true|WP_Error {
		if ( null !== $file['call_order'] && ! CallOrder::saveOwn( $location, $file['call_order'] ) ) {
			return self::rowRefused( __( 'the call order', 'waitcast' ), new WP_Error( 'waitcast_call_order', '', array( 'status' => 400 ) ) );
		}

		$ids = array();
		foreach ( $file['queues'] as $queue ) {
			$key = $queue['key'];
			unset( $queue['key'] );
			$id = Queues::insert( array( 'location_id' => $location ) + $queue );
			if ( $id instanceof WP_Error ) {
				return self::rowRefused( $queue['name'], $id );
			}
			$ids[ $key ] = $id;
		}
		foreach ( $file['services'] as $service ) {
			$key = $service['key'];
			$row = array(
				'location_id'      => $location,
				'queue_id'         => $ids[ $service['queue'] ],
				'booking_calendar' => '',
			) + $service;
			unset( $row['key'], $row['queue'] );
			$id = Services::insert( $row );
			if ( $id instanceof WP_Error ) {
				return self::rowRefused( $service['name'], $id );
			}
			$ids[ $key ] = $id;
		}
		foreach ( $file['hours'] as $line ) {
			$id = OpeningHours::insert(
				array(
					'location_id' => $location,
					'queue_id'    => null === $line['queue'] ? 0 : $ids[ $line['queue'] ],
					'weekday'     => $line['weekday'],
					'opens'       => $line['opens'],
					'closes'      => $line['closes'],
					'last_issue'  => $line['last_issue'],
				)
			);
			if ( $id instanceof WP_Error ) {
				return self::rowRefused( __( 'the opening hours', 'waitcast' ), $id );
			}
		}
		foreach ( $file['closures'] as $closure ) {
			$id = Closures::insert( array( 'location_id' => $location ) + $closure );
			if ( $id instanceof WP_Error ) {
				return self::rowRefused( $closure['day'], $id );
			}
		}
		foreach ( $file['desks'] as $desk ) {
			$id = Desks::insert(
				array(
					'location_id' => $location,
					'label'       => $desk['label'],
					'service_id'  => null === $desk['service'] ? null : $ids[ $desk['service'] ],
					'position'    => $desk['position'],
				)
			);
			if ( $id instanceof WP_Error ) {
				return self::rowRefused( $desk['label'], $id );
			}
			$modes = array();
			foreach ( $desk['modes'] as $service => $mode ) {
				$modes[ $ids[ $service ] ] = $mode;
			}
			$queues = array_map( static fn( string $queue ): int => $ids[ $queue ], $desk['queues'] );
			foreach ( array( Desks::setQueues( $id, $queues ), Desks::setModes( $id, $modes ) ) as $set ) {
				if ( $set instanceof WP_Error ) {
					return self::rowRefused( $desk['label'], $set );
				}
			}
		}
		$content = ContentFile::import( $location, $file['content'] );
		return $content instanceof WP_Error ? self::rowRefused( __( 'an item of the panels\' content', 'waitcast' ), $content ) : true;
	}

	/**
	 * A row's local key, when it is new, of the expected kind and well
	 * formed; it is then recorded.
	 *
	 * @param mixed              $key  The key.
	 * @param string             $kind `queue`, `service` or `desk`.
	 * @param array<string, int> $keys The keys seen, by reference.
	 */
	private static function key( mixed $key, string $kind, array &$keys ): ?string {
		if ( ! is_string( $key ) || 1 !== preg_match( '/^' . $kind . ':[1-9][0-9]{0,3}$/', $key ) || isset( $keys[ $key ] ) ) {
			return null;
		}
		$keys[ $key ] = 1;
		return $key;
	}

	/**
	 * Whether a value names a row of a kind the file already declared.
	 *
	 * @param mixed              $value The reference.
	 * @param string             $kind  `queue` or `service`.
	 * @param array<string, int> $keys  The keys seen.
	 */
	private static function refersTo( mixed $value, string $kind, array $keys ): bool {
		return is_string( $value ) && str_starts_with( $value, $kind . ':' ) && isset( $keys[ $value ] );
	}

	/**
	 * Whether each field is there and a string.
	 *
	 * @param array<mixed> $row    The row.
	 * @param array        $fields The fields.
	 * @phpstan-param list<string> $fields
	 */
	private static function strings( array $row, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $row ) || ! is_string( $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether each field is there and an integer.
	 *
	 * @param array<mixed> $row    The row.
	 * @param array        $fields The fields.
	 * @phpstan-param list<string> $fields
	 */
	private static function ints( array $row, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $row ) || ! is_int( $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether each field is there and a boolean.
	 *
	 * @param array<mixed> $row    The row.
	 * @param array        $fields The fields.
	 * @phpstan-param list<string> $fields
	 */
	private static function bools( array $row, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $row ) || ! is_bool( $row[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A refusal of the file as a whole.
	 *
	 * @param string $message Why.
	 */
	private static function refused( string $message ): WP_Error {
		return new WP_Error( 'waitcast_import_file', $message, array( 'status' => 400 ) );
	}

	/**
	 * A refusal of a part of the file that is out of shape.
	 *
	 * @param string $part The part, such as `location` or `queues`.
	 */
	private static function bad( string $part ): WP_Error {
		/* translators: %s: a part of the file, such as "queues". */
		return self::refused( sprintf( __( 'The file is damaged: its "%s" part is not in the shape a location export has.', 'waitcast' ), $part ) );
	}

	/**
	 * A refusal of one row by the checks the admin forms use.
	 *
	 * @param string   $what  What the row is: a name, a label, a day.
	 * @param WP_Error $error What the check said.
	 */
	private static function rowRefused( string $what, WP_Error $error ): WP_Error {
		$why = $error->get_error_message();
		return new WP_Error(
			'waitcast_import_row',
			'' === $why
				/* translators: %s: what was refused, such as a queue's name. */
				? sprintf( __( 'Nothing was created: %s holds a value this site refuses.', 'waitcast' ), $what )
				/* translators: 1: what was refused, such as a queue's name, 2: why. */
				: sprintf( __( 'Nothing was created: %1$s was refused. %2$s', 'waitcast' ), $what, $why ),
			array( 'status' => 400 )
		);
	}
}
