<?php
/**
 * Access records, for WordPress's privacy tools.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WaitCast\Rest\AccessAuditController;

/**
 * The personal data exporter and eraser for access records (#380). A visitor
 * may have no account, so a request is matched two ways: the e-mail's keyed
 * hash ({@see Capture::EMAIL_CONTEXT}) finds the records that carry that
 * e-mail, and the account with that e-mail finds the records linked to it,
 * which {@see AccountLink} ties by the CPF or RF.
 *
 * The export lists the record (name, CPF or RF, e-mail, the dates of its
 * photos) and each entry. The erasure deletes the record, its entries and both
 * photo files, and writes the visitor's id to Free Form Certificate's log
 * (`access_erased`); nothing is kept, since an access record has no total that
 * needs it.
 *
 * @phpstan-import-type Visitor from Records
 */
final class AccessPersonalData {

	/**
	 * The exporter's and eraser's key.
	 */
	public const KEY = 'waitcast-access';

	/**
	 * The action written to Free Form Certificate's log on an erasure.
	 */
	public const LOG_ERASED = 'access_erased';

	/**
	 * Records a page; WordPress asks for the next page while `done` is false.
	 */
	public const PAGE = 20;

	/**
	 * Add the exporter and the eraser; default priority, since the order of
	 * WordPress's lists means nothing.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array<string, mixed> $exporters The exporters.
	 * @return array<string, mixed>
	 */
	public static function exporters( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'WaitCast access records', 'waitcast' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, mixed> $erasers The erasers.
	 * @return array<string, mixed>
	 */
	public static function erasers( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'WaitCast access records', 'waitcast' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of the records an e-mail belongs to, as the exporter answers.
	 *
	 * @param string $email The address the request names.
	 * @param int    $page  The page, from 1.
	 * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$visitors = self::visitors( $email, self::PAGE * ( max( 1, $page ) - 1 ) );
		$data     = array();
		foreach ( $visitors as $visitor ) {
			$data[] = array(
				'group_id'    => self::KEY,
				'group_label' => __( 'Access records', 'waitcast' ),
				'item_id'     => 'waitcast-visitor-' . $visitor['id'],
				'data'        => self::fields( self::record( $visitor ) ),
			);
			foreach ( Records::entries( $visitor['id'] ) as $entry ) {
				$data[] = array(
					'group_id'    => self::KEY . '-entries',
					'group_label' => __( 'Building entries', 'waitcast' ),
					'item_id'     => 'waitcast-entry-' . (int) $entry['id'],
					'data'        => self::fields( self::entry( $entry ) ),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => count( $visitors ) < self::PAGE,
		);
	}

	/**
	 * Delete the records an e-mail belongs to, with their entries and photos.
	 *
	 * Each pass deletes the first page, so the next pass reads from the start.
	 *
	 * @param string $email The address the request names.
	 * @param int    $page  The page WordPress asks for; unused, see above.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes the page; a deleted record leaves the list, so the first page is always the next.
		$visitors = self::visitors( $email, 0 );
		$removed  = 0;
		foreach ( $visitors as $visitor ) {
			Records::deleteEntries( $visitor['id'] );
			foreach ( array( $visitor['photo_file'], $visitor['previous_photo_file'] ) as $file ) {
				if ( '' !== $file ) {
					PhotoStore::delete( $file );
				}
			}
			Records::deleteVisitor( $visitor['id'] );
			do_action(
				'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
				Capture::LOG_SOURCE,
				self::LOG_ERASED,
				array( 'visitor' => $visitor['id'] ),
				get_current_user_id()
			);
			++$removed;
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $visitors ) < self::PAGE,
		);
	}

	/**
	 * A page of the visitors an e-mail belongs to.
	 *
	 * @param string $email  The address.
	 * @param int    $offset Rows skipped.
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<Visitor>
	 */
	private static function visitors( string $email, int $offset ): array {
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		return Records::visitorsOf( Encryption::hash( $email, Capture::EMAIL_CONTEXT ), $user instanceof \WP_User ? $user->ID : 0, self::PAGE, $offset );
	}

	/**
	 * The record's fields.
	 *
	 * @param array<string, mixed> $visitor The visitor.
	 * @phpstan-param Visitor $visitor
	 * @return array<string, string>
	 */
	private static function record( array $visitor ): array {
		$document = '' === $visitor['document_encrypted'] ? '' : (string) Encryption::decrypt( $visitor['document_encrypted'] );
		$fields   = array(
			__( 'Name', 'waitcast' )      => (string) Encryption::decrypt( $visitor['name_encrypted'] ),
			__( 'CPF or RF', 'waitcast' ) => AccessAuditController::document( $visitor['document_kind'], $document ),
			__( 'E-mail', 'waitcast' )    => '' === $visitor['email_encrypted'] ? '' : (string) Encryption::decrypt( $visitor['email_encrypted'] ),
			__( 'Recorded', 'waitcast' )  => self::when( $visitor['created_at'] ),
		);
		foreach ( AccessAuditController::history( $visitor, time() ) as $photo ) {
			$fields[ $photo['label'] ] = implode( '. ', array_filter( array( $photo['when'], $photo['reason'], $photo['until'] ) ) );
		}
		return $fields;
	}

	/**
	 * An entry's fields.
	 *
	 * @param array<string, mixed> $entry The entry's row.
	 * @return array<string, string>
	 */
	private static function entry( array $entry ): array {
		$location = Locations::find( (int) $entry['location_id'] );
		$issuer   = Devices::find( (int) $entry['issuer_id'] );
		return array(
			__( 'Entered', 'waitcast' )         => self::when( (int) $entry['entered_at'] ),
			__( 'Location', 'waitcast' )        => null === $location ? '' : (string) $location['name'],
			__( 'Station', 'waitcast' )         => null === $issuer ? '' : (string) $issuer['label'],
			__( 'Notice read', 'waitcast' )     => (string) $entry['notice'],
			__( 'Age declared by', 'waitcast' ) => Records::BY_OPERATOR === $entry['declared_by'] ? __( 'The operator', 'waitcast' ) : __( 'The visitor', 'waitcast' ),
		);
	}

	/**
	 * The export's name/value pairs, leaving out the empty ones.
	 *
	 * @param array<string, string> $fields Label => value.
	 * @return list<array{name: string, value: string}>
	 */
	private static function fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $name => $value ) {
			if ( '' !== $value ) {
				$out[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return $out;
	}

	/**
	 * An instant in the site's date and time formats.
	 *
	 * @param int $at Unix UTC seconds.
	 */
	private static function when( int $at ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at );
	}
}
