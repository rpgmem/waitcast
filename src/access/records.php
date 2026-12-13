<?php
/**
 * The access record's tables.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Database\Schema;

/**
 * Reads and writes the visitors and their entries (#377). Never cached: a
 * record is read when someone enters, and a stale copy would split one
 * person into two.
 *
 * @phpstan-type Visitor array{id: int, document_hash: string|null, document_kind: string, document_encrypted: string, name_encrypted: string, email_encrypted: string, email_hash: string, photo_file: string, photo_at: int|null, photo_by: int|null, previous_photo_file: string, previous_photo_at: int|null, previous_photo_by: int|null, previous_photo_reason: string, previous_photo_until: int|null, user_id: int|null, created_at: int, updated_at: int}
 */
final class Records {

	/**
	 * The age was declared by the visitor, by filling in the name.
	 */
	public const BY_VISITOR = 'visitor';

	/**
	 * The age was confirmed by the operator, by typing the CPF or RF.
	 */
	public const BY_OPERATOR = 'operator';

	/**
	 * The visitor a document's keyed hash belongs to.
	 *
	 * @param string $hash The keyed hash.
	 * @return array<string, mixed>|null
	 * @phpstan-return Visitor|null
	 */
	public static function visitorByDocument( string $hash ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE document_hash = %s', Schema::table( Schema::VISITORS ), $hash ), ARRAY_A );
		return is_array( $row ) ? self::visitor( $row ) : null;
	}

	/**
	 * A visitor by id.
	 *
	 * @param int $id The visitor's id.
	 * @return array<string, mixed>|null
	 * @phpstan-return Visitor|null
	 */
	public static function visitorById( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( Schema::VISITORS ), $id ), ARRAY_A );
		return is_array( $row ) ? self::visitor( $row ) : null;
	}

	/**
	 * Add a visitor.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return int The new id, or 0 when the row was refused (a document already recorded).
	 */
	public static function insertVisitor( array $data ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
		$done = $wpdb->insert( Schema::table( Schema::VISITORS ), $data );
		return false === $done ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Change a visitor.
	 *
	 * @param int                  $id   The visitor's id.
	 * @param array<string, mixed> $data Column => value.
	 */
	public static function updateVisitor( int $id, array $data ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; update() prepares the values.
		return false !== $wpdb->update( Schema::table( Schema::VISITORS ), $data, array( 'id' => $id ) );
	}

	/**
	 * Tie a visitor to an account, only while it has none (#378): a
	 * conditional update, so two auditors acting at once never link one
	 * record twice.
	 *
	 * @param int $id   The visitor's id.
	 * @param int $user The account's id.
	 * @return bool Whether this call linked it.
	 */
	public static function linkAccount( int $id, int $user ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a conditional write, never cached.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET user_id = %d, updated_at = %d WHERE id = %d AND user_id IS NULL', Schema::table( Schema::VISITORS ), $user, time(), $id ) );
		return 1 === $done;
	}

	/**
	 * Delete a visitor row, its entries left to the caller.
	 *
	 * @param int $id The visitor's id.
	 */
	public static function deleteVisitor( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->delete( Schema::table( Schema::VISITORS ), array( 'id' => $id ) );
	}

	/**
	 * Add an entry.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return int The new id, or 0 on failure.
	 */
	public static function insertEntry( array $data ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table; insert() prepares the values.
		$done = $wpdb->insert( Schema::table( Schema::ENTRIES ), $data );
		return false === $done ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * The visitors an e-mail or an account belongs to, for WordPress's
	 * privacy tools (#380): the e-mail's keyed hash finds a person with no
	 * account, and the account finds the records linked to it by the CPF or
	 * RF. Ordered by id, so a page is stable while none is deleted.
	 *
	 * @param string $email_hash The e-mail's keyed hash.
	 * @param int    $user       The account, 0 for none.
	 * @param int    $limit      Rows a page.
	 * @param int    $offset     Rows skipped.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Visitor>
	 */
	public static function visitorsOf( string $email_hash, int $user, int $limit, int $offset ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email_hash = %s OR ( %d > 0 AND user_id = %d ) ORDER BY id LIMIT %d OFFSET %d', Schema::table( Schema::VISITORS ), $email_hash, $user, $user, $limit, $offset ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::visitor( $row );
		}
		return $out;
	}

	/**
	 * Delete a visitor's entries.
	 *
	 * @param int $visitor The visitor's id.
	 * @return int How many were deleted.
	 */
	public static function deleteEntries( int $visitor ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->delete( Schema::table( Schema::ENTRIES ), array( 'visitor_id' => $visitor ), array( '%d' ) );
	}

	/**
	 * A visitor's entries, newest first.
	 *
	 * @param int $visitor The visitor's id.
	 * @return list<array<string, mixed>>
	 */
	public static function entries( int $visitor ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE visitor_id = %d ORDER BY entered_at DESC, id DESC', Schema::table( Schema::ENTRIES ), $visitor ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * A page of entries with their visitor, newest first, for the auditor's
	 * list (#378). Every value goes through a placeholder.
	 *
	 * @param array{location: int, document_hash: string} $filter A location id (0 for all) and a document's hash ('' for any).
	 * @param int                                         $limit  Rows a page.
	 * @param int                                         $offset Rows skipped.
	 * @return array{rows: list<array{entry: int, entered_at: int, location_id: int, issuer_id: int, operator: int|null, declared_by: string, visitor: int, document_kind: string, name_encrypted: string, has_email: bool, has_photo: bool, account: int|null}>, total: int}
	 */
	public static function search( array $filter, int $limit, int $offset ): array {
		global $wpdb;
		$where = array( '1 = 1' );
		$args  = array( Schema::table( Schema::ENTRIES ), Schema::table( Schema::VISITORS ) );
		if ( $filter['location'] > 0 ) {
			$where[] = 'e.location_id = %d';
			$args[]  = $filter['location'];
		}
		if ( '' !== $filter['document_hash'] ) {
			$where[] = 'v.document_hash = %s';
			$args[]  = $filter['document_hash'];
		}
		$from = 'FROM %i e INNER JOIN %i v ON v.id = e.visitor_id WHERE ' . implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own tables; the clauses are fixed pieces whose placeholders the sniff cannot count, and every value goes through one.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $from, $args ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own tables; the clauses are fixed pieces whose placeholders the sniff cannot count, and every value goes through one.
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT e.id AS entry, e.entered_at, e.location_id, e.issuer_id, e.user_id AS operator, e.declared_by, v.id AS visitor, v.document_kind, v.name_encrypted, v.email_encrypted, v.photo_file, v.user_id AS account ' . $from . ' ORDER BY e.entered_at DESC, e.id DESC LIMIT %d OFFSET %d', array_merge( $args, array( $limit, $offset ) ) ), ARRAY_A );

		$rows = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$rows[] = array(
				'entry'          => (int) $row['entry'],
				'entered_at'     => (int) $row['entered_at'],
				'location_id'    => (int) $row['location_id'],
				'issuer_id'      => (int) $row['issuer_id'],
				'operator'       => null === $row['operator'] ? null : (int) $row['operator'],
				'declared_by'    => (string) $row['declared_by'],
				'visitor'        => (int) $row['visitor'],
				'document_kind'  => (string) $row['document_kind'],
				'name_encrypted' => (string) $row['name_encrypted'],
				'has_email'      => '' !== (string) $row['email_encrypted'],
				'has_photo'      => '' !== (string) $row['photo_file'],
				'account'        => null === $row['account'] ? null : (int) $row['account'],
			);
		}
		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * Entries and distinct visitors per day, location and issuer (#380).
	 * `$starts` are the instants the days begin, in order, followed by the
	 * instant the last one ends; the bucket is the day's index from 1, by
	 * MySQL's `INTERVAL()`, so a day that is not 24 hours long on the site's
	 * clock still counts whole. Every value goes through a placeholder.
	 *
	 * @param array<int, int> $starts   Each day's start, then the end of the last.
	 * @param int             $location A location id, 0 for all.
	 * @phpstan-param list<int> $starts
	 * @return list<array{day: int, location_id: int, issuer_id: int, entries: int, visitors: int}>
	 */
	public static function entriesPerDay( array $starts, int $location ): array {
		global $wpdb;
		if ( count( $starts ) < 2 ) {
			return array();
		}
		$days   = array_slice( $starts, 0, -1 );
		$bucket = 'INTERVAL(entered_at, ' . implode( ', ', array_fill( 0, count( $days ), '%d' ) ) . ')';
		$args   = array_merge( $days, array( Schema::table( Schema::ENTRIES ), $starts[0], $starts[ count( $starts ) - 1 ] ) );
		$where  = 'entered_at >= %d AND entered_at < %d';
		if ( $location > 0 ) {
			$where .= ' AND location_id = %d';
			$args[] = $location;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table; the clauses are fixed pieces whose placeholders the sniff cannot count, and every value goes through one.
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $bucket . ' AS bucket, location_id, issuer_id, COUNT(*) AS entries, COUNT(DISTINCT visitor_id) AS visitors FROM %i WHERE ' . $where . ' GROUP BY bucket, location_id, issuer_id ORDER BY bucket, location_id, issuer_id', $args ), ARRAY_A );
		$rows  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$rows[] = array(
				'day'         => (int) $row['bucket'] - 1,
				'location_id' => (int) $row['location_id'],
				'issuer_id'   => (int) $row['issuer_id'],
				'entries'     => (int) $row['entries'],
				'visitors'    => (int) $row['visitors'],
			);
		}
		return $rows;
	}

	/**
	 * The issuers that have entries (#378).
	 *
	 * @return list<int>
	 */
	public static function entryIssuers(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT issuer_id FROM %i', Schema::table( Schema::ENTRIES ) ) );
		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
	}

	/**
	 * Delete up to `$limit` entries of an issuer made before a moment.
	 *
	 * @param int $issuer The issuer's id.
	 * @param int $before Unix UTC seconds; entries before it go.
	 * @param int $limit  The most rows deleted at once.
	 * @return int How many were deleted.
	 */
	public static function deleteEntriesBefore( int $issuer, int $before, int $limit ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, written in bulk.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE issuer_id = %d AND entered_at < %d ORDER BY id LIMIT %d', Schema::table( Schema::ENTRIES ), $issuer, $before, $limit ) );
	}

	/**
	 * Up to `$limit` visitors with no entry left, last written before a
	 * moment: a visitor is written just before its entry, so a recent one
	 * may still be waiting for it.
	 *
	 * @param int $before Unix UTC seconds.
	 * @param int $limit  The most rows read.
	 * @return list<array{id: int, photo_file: string, previous_photo_file: string}>
	 */
	public static function orphanVisitors( int $before, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables; a record is never read from a cache.
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT v.id, v.photo_file, v.previous_photo_file FROM %i v WHERE v.updated_at < %d AND NOT EXISTS (SELECT 1 FROM %i e WHERE e.visitor_id = v.id) ORDER BY v.id LIMIT %d',
				Schema::table( Schema::VISITORS ),
				$before,
				Schema::table( Schema::ENTRIES ),
				$limit
			),
			ARRAY_A
		);
		$visitors = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$visitors[] = array(
				'id'                  => (int) $row['id'],
				'photo_file'          => (string) $row['photo_file'],
				'previous_photo_file' => (string) $row['previous_photo_file'],
			);
		}
		return $visitors;
	}

	/**
	 * Up to `$limit` previous photos whose time is over (#379), still with
	 * their file.
	 *
	 * @param int $now   Unix UTC seconds.
	 * @param int $limit The most rows read.
	 * @return list<array{id: int, file: string}>
	 */
	public static function expiredPreviousPhotos( int $now, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a record is never read from a cache.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, previous_photo_file FROM %i WHERE previous_photo_file <> '' AND previous_photo_until <= %d ORDER BY id LIMIT %d", Schema::table( Schema::VISITORS ), $now, $limit ), ARRAY_A );
		$photos = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$photos[] = array(
				'id'   => (int) $row['id'],
				'file' => (string) $row['previous_photo_file'],
			);
		}
		return $photos;
	}

	/**
	 * Forget a previous photo's file, keeping its date, operator, reason and
	 * deletion date: a conditional update on the file it names, so a photo
	 * taken meanwhile is never forgotten in its place.
	 *
	 * @param int    $id   The visitor's id.
	 * @param string $file The file the row still names.
	 */
	public static function forgetPreviousPhoto( int $id, string $file ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a conditional write, never cached.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE %i SET previous_photo_file = '' WHERE id = %d AND previous_photo_file = %s", Schema::table( Schema::VISITORS ), $id, $file ) );
		return 1 === $done;
	}

	/**
	 * A visitor row with its numbers typed.
	 *
	 * @param array<string, mixed> $row The row as read.
	 * @return array<string, mixed>
	 * @phpstan-return Visitor
	 */
	private static function visitor( array $row ): array {
		$nullable = static fn( mixed $value ): ?int => null === $value ? null : (int) $value;
		return array(
			'id'                    => (int) $row['id'],
			'document_hash'         => null === $row['document_hash'] ? null : (string) $row['document_hash'],
			'document_kind'         => (string) $row['document_kind'],
			'document_encrypted'    => (string) $row['document_encrypted'],
			'name_encrypted'        => (string) $row['name_encrypted'],
			'email_encrypted'       => (string) $row['email_encrypted'],
			'email_hash'            => (string) ( $row['email_hash'] ?? '' ),
			'photo_file'            => (string) $row['photo_file'],
			'photo_at'              => $nullable( $row['photo_at'] ),
			'photo_by'              => $nullable( $row['photo_by'] ),
			'previous_photo_file'   => (string) $row['previous_photo_file'],
			'previous_photo_at'     => $nullable( $row['previous_photo_at'] ),
			'previous_photo_by'     => $nullable( $row['previous_photo_by'] ),
			'previous_photo_reason' => (string) $row['previous_photo_reason'],
			'previous_photo_until'  => $nullable( $row['previous_photo_until'] ),
			'user_id'               => $nullable( $row['user_id'] ),
			'created_at'            => (int) $row['created_at'],
			'updated_at'            => (int) $row['updated_at'],
		);
	}
}
