<?php
/**
 * Reads and writes one of the plugin's tables.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Database;

use WP_Error;

/**
 * The CRUD every configuration table shares, driven by a column list.
 *
 * A subclass names its table and declares its columns. Every value written is
 * checked against its column, so a row that reaches the table is one the rest
 * of the plugin can trust; every value read comes back typed. A subclass adds
 * the rules that span columns in {@see check()}.
 *
 * Reads are kept in the object cache, keyed on the table's last change, so a
 * write invalidates them without knowing which keys exist.
 *
 * @phpstan-type Column array{type: string, max?: int, values?: list<string>, range?: array{int, int}, pattern?: string, lines?: bool, raw?: bool, null?: bool, default?: mixed, ref?: class-string<TableRepository>}
 * @phpstan-type Row array<string, mixed>
 */
abstract class TableRepository {

	/**
	 * The cache group every read goes in.
	 */
	public const CACHE_GROUP = 'waitcast';

	/**
	 * The table, one of the {@see Schema} constants.
	 */
	protected const TABLE = '';

	/**
	 * The writable columns, `id` aside.
	 *
	 * Types: `int` (unsigned), `bool`, `string` (`max` characters, an optional
	 * `pattern`), `enum` (`values`), `time` (`H:i`, stored `H:i:s`) and `date`
	 * (`Y-m-d`). `null` allows NULL, `default` fills a column left out of an
	 * insert (one without it is required), `range` bounds an int, and `ref`
	 * names the repository a non-null id must exist in.
	 *
	 * @var array<string, Column>
	 */
	protected const COLUMNS = array();

	/**
	 * The writable columns' names, `id` aside.
	 *
	 * @return list<string>
	 */
	public static function columnNames(): array {
		return array_keys( static::COLUMNS );
	}

	/**
	 * One row by id.
	 *
	 * @param int $id Row id.
	 * @return Row|null
	 */
	public static function find( int $id ): ?array {
		$rows = static::where( array( 'id' => $id ) );
		return $rows[0] ?? null;
	}

	/**
	 * The rows whose columns equal the given values, in the given order.
	 *
	 * @param array<string, int|string|bool> $equals Column => value; only declared columns and `id`.
	 * @param string                         $order  A declared column or `id`, ascending.
	 * @return list<Row>
	 */
	public static function where( array $equals = array(), string $order = 'id' ): array {
		global $wpdb;

		$known = array_merge( array( 'id' ), array_keys( static::COLUMNS ) );
		$order = in_array( $order, $known, true ) ? $order : 'id';
		$key   = static::TABLE . ':' . md5( (string) wp_json_encode( array( $equals, $order ) ) ) . ':' . self::lastChanged();
		$rows  = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $rows ) ) {
			/**
			 * The rows this method cached, typed.
			 *
			 * @var list<Row> $rows
			 */
			return $rows;
		}

		$clauses = array();
		$args    = array( Schema::table( static::TABLE ) );
		foreach ( $equals as $column => $value ) {
			if ( ! in_array( $column, $known, true ) ) {
				continue;
			}
			$clauses[] = '%i = ' . ( is_string( $value ) ? '%s' : '%d' );
			$args[]    = $column;
			$args[]    = is_bool( $value ) ? (int) $value : $value;
		}
		$args[] = $order;
		$args[] = 'id';
		$sql    = 'SELECT * FROM %i' . ( $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '' ) . ' ORDER BY %i, %i';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, cached above; $sql holds placeholders only, every value goes through prepare().
		$raw  = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$rows = array_map( array( static::class, 'typed' ), is_array( $raw ) ? array_values( $raw ) : array() );

		wp_cache_set( $key, $rows, self::CACHE_GROUP );
		return $rows;
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return int|WP_Error The new id, or what was wrong.
	 */
	public static function insert( array $data ): int|WP_Error {
		global $wpdb;

		$row = array();
		foreach ( static::COLUMNS as $column => $spec ) {
			if ( array_key_exists( $column, $data ) ) {
				$row[ $column ] = $data[ $column ];
			} elseif ( array_key_exists( 'default', $spec ) ) {
				$row[ $column ] = $spec['default'];
			} else {
				return self::invalid( $column );
			}
		}
		$row = self::validate( $row, null );
		if ( $row instanceof WP_Error ) {
			return $row;
		}

		// A duplicate key comes back as a WP_Error, not as an error page.
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below; insert() prepares the values.
		$done = $wpdb->insert( Schema::table( static::TABLE ), $row, self::formats( $row ) );
		$wpdb->suppress_errors( $quiet );
		if ( false === $done ) {
			return self::failed();
		}
		self::changed();
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update some columns of a row.
	 *
	 * @param int                  $id   Row id.
	 * @param array<string, mixed> $data Column => value; undeclared keys are ignored.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ): true|WP_Error {
		global $wpdb;

		$current = static::find( $id );
		if ( null === $current ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$changes = array_intersect_key( $data, static::COLUMNS );
		$row     = self::validate( array_merge( array_intersect_key( $current, static::COLUMNS ), $changes ), $id );
		if ( $row instanceof WP_Error ) {
			return $row;
		}
		$row = array_intersect_key( $row, $changes );
		if ( ! $row ) {
			return true;
		}

		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below; update() prepares the values.
		$done = $wpdb->update( Schema::table( static::TABLE ), $row, array( 'id' => $id ), self::formats( $row ), array( '%d' ) );
		$wpdb->suppress_errors( $quiet );
		if ( false === $done ) {
			return self::failed();
		}
		self::changed();
		return true;
	}

	/**
	 * Delete a row.
	 *
	 * @param int $id Row id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		self::deleteWhere( static::TABLE, 'id', $id );
		return true;
	}

	/**
	 * Put the rows of one list in a new order (#340): the ids given come
	 * first, in that order, and the rest of the list follows in the order it
	 * had. A list is the rows matching `$scope`, by position and then id;
	 * an id outside it refuses the whole order, so a request can never move
	 * another location's rows. Only the rows whose position changes are
	 * written.
	 *
	 * @param array<string, int> $scope Column => value naming the list, such as its location.
	 * @param int[]              $ids   Row ids, the new head of the list.
	 * @phpstan-param list<int> $ids
	 * @return true|WP_Error
	 */
	public static function arrange( array $scope, array $ids ): true|WP_Error {
		if ( ! isset( static::COLUMNS['position'] ) || array() === $scope ) {
			return static::invalid( 'position' );
		}
		$rows  = static::where( $scope, 'position' );
		$known = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		if ( array() !== array_diff( $ids, $known ) ) {
			return static::invalid( 'position' );
		}
		$was = array_combine( $known, array_map( static fn( array $row ): int => (int) $row['position'], $rows ) );
		foreach ( array_values( array_unique( array_merge( $ids, $known ) ) ) as $position => $id ) {
			if ( $was[ $id ] === $position ) {
				continue;
			}
			$done = static::update( $id, array( 'position' => $position ) );
			if ( $done instanceof WP_Error ) {
				return $done;
			}
		}
		return true;
	}

	/**
	 * Delete the rows of a table whose column equals a value, and mark the
	 * table changed. For a cascade from a subclass.
	 *
	 * @param string $table  A {@see Schema} constant.
	 * @param string $column Column name.
	 * @param int    $value  Value.
	 */
	protected static function deleteWhere( string $table, string $column, int $value ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below; delete() prepares the value.
		$wpdb->delete( Schema::table( $table ), array( $column => $value ), array( '%d' ) );
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . $table );
	}

	/**
	 * The rules that span columns, run on the whole row before every write.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $row, $id );
		return null;
	}

	/**
	 * A row read from the table, with each value in its column's type.
	 *
	 * @param array<string, mixed> $raw The row as the database returned it.
	 * @return Row
	 */
	protected static function typed( array $raw ): array {
		$row = array();
		foreach ( $raw as $column => $value ) {
			$type = 'id' === $column ? 'int' : ( isset( static::COLUMNS[ $column ] ) ? static::COLUMNS[ $column ]['type'] : 'string' );
			if ( null === $value ) {
				$row[ $column ] = null;
			} elseif ( 'int' === $type ) {
				$row[ $column ] = (int) $value;
			} elseif ( 'bool' === $type ) {
				$row[ $column ] = (bool) $value;
			} else {
				$row[ $column ] = (string) $value;
			}
		}
		return $row;
	}

	/**
	 * Each value checked against its column, then the cross-column rules.
	 *
	 * @param array<string, mixed> $row Column => value, every declared column.
	 * @param int|null             $id  The row's id, null on insert.
	 * @return Row|WP_Error
	 */
	private static function validate( array $row, ?int $id ): array|WP_Error {
		foreach ( $row as $column => $value ) {
			$clean = self::value( static::COLUMNS[ $column ], $value );
			if ( $clean instanceof WP_Error ) {
				return self::invalid( $column );
			}
			$row[ $column ] = $clean;
		}
		return static::check( $row, $id ) ?? $row;
	}

	/**
	 * One value checked against its column.
	 *
	 * @param array<string, mixed> $spec  The column.
	 * @param mixed                $value The value.
	 * @phpstan-param Column $spec
	 * @return mixed|WP_Error The value as stored.
	 */
	private static function value( array $spec, mixed $value ): mixed {
		if ( null === $value ) {
			return ! empty( $spec['null'] ) ? null : new WP_Error( 'null' );
		}
		switch ( $spec['type'] ) {
			case 'int':
				if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
					return new WP_Error( 'int' );
				}
				$value = (int) $value;
				if ( $value < ( $spec['range'][0] ?? 0 ) || ( isset( $spec['range'] ) && $value > $spec['range'][1] ) ) {
					return new WP_Error( 'range' );
				}
				if ( isset( $spec['ref'] ) && null === $spec['ref']::find( $value ) ) {
					return new WP_Error( 'ref' );
				}
				return $value;
			case 'bool':
				if ( ! in_array( $value, array( true, false, 0, 1, '0', '1' ), true ) ) {
					return new WP_Error( 'bool' );
				}
				return (int) (bool) $value;
			case 'enum':
				return in_array( $value, $spec['values'] ?? array(), true ) ? $value : new WP_Error( 'enum' );
			case 'time':
				if ( ! is_string( $value ) || 1 !== preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m ) ) {
					return new WP_Error( 'time' );
				}
				return sprintf( '%s:%s:%s', $m[1], $m[2], $m[3] ?? '00' );
			case 'date':
				if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return new WP_Error( 'date' );
				}
				return $value;
			case 'datetime':
				// A wall-clock date and time a person picks (#196), `T` or a
				// space between them, stored as `Y-m-d H:i:s`.
				if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ]([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
					return new WP_Error( 'datetime' );
				}
				$seconds = $m[6] ?? '';
				return sprintf( '%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], '' === $seconds ? '00' : $seconds );
			default:
				if ( ! is_string( $value ) ) {
					return new WP_Error( 'string' );
				}
				// A column that keeps line breaks (#599) is cleaned as a textarea;
				// a raw one (#648) holds JSON whose addresses the cleaning would
				// break, and its table's check() validates every part of it.
				if ( empty( $spec['raw'] ) ) {
					$value = empty( $spec['lines'] ) ? sanitize_text_field( $value ) : sanitize_textarea_field( $value );
				}
				if ( mb_strlen( $value ) > ( $spec['max'] ?? 255 ) || ( isset( $spec['pattern'] ) && 1 !== preg_match( $spec['pattern'], $value ) ) ) {
					return new WP_Error( 'string' );
				}
				return $value;
		}
	}

	/**
	 * The `%d` / `%s` format of each value, as `$wpdb` takes them.
	 *
	 * @param array<string, mixed> $row Column => value.
	 * @return list<string>
	 */
	private static function formats( array $row ): array {
		$formats = array();
		foreach ( array_keys( $row ) as $column ) {
			$formats[] = in_array( static::COLUMNS[ $column ]['type'], array( 'int', 'bool' ), true ) ? '%d' : '%s';
		}
		return $formats;
	}

	/**
	 * The error for a value its column refuses.
	 *
	 * @param string $column Column name.
	 */
	protected static function invalid( string $column ): WP_Error {
		return new WP_Error(
			'waitcast_invalid',
			/* translators: %s: the column's name, such as "prefix_general". */
			sprintf( __( 'The value of %s is not valid.', 'waitcast' ), $column ),
			array(
				'status' => 400,
				'column' => $column,
			)
		);
	}

	/**
	 * The error for a write the database refused, such as a duplicate key.
	 */
	private static function failed(): WP_Error {
		return new WP_Error( 'waitcast_db', __( 'The record could not be saved.', 'waitcast' ), array( 'status' => 500 ) );
	}

	/**
	 * The table's last change, which every cache key carries.
	 */
	private static function lastChanged(): string {
		return wp_cache_get_last_changed( self::CACHE_GROUP . ':' . static::TABLE );
	}

	/**
	 * Mark the table changed, which retires every cached read of it.
	 */
	protected static function changed(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP . ':' . static::TABLE );
	}
}
