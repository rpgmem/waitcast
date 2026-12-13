<?php
/**
 * WaitCast → Access records.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Capture;
use WaitCast\Access\Identity;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Privacy\Names;
use WaitCast\Rest\AccessAuditController;

/**
 * The auditor's list of access entries (#378), masked for everyone: the
 * name abbreviated, the CPF or RF and the e-mail as placeholders that hold
 * none of their characters, so the list decrypts nothing but the name.
 * Reveal, per visitor, asks {@see AccessAuditController}, which writes each
 * one to Free Form Certificate's activity log.
 *
 * The filter posts with a nonce and the screen answers the same request, so
 * a searched CPF or RF never reaches an address, a log or the history; it is
 * matched by its keyed hash. There is no download.
 *
 * @phpstan-type Filter array{location: int, document: string, document_hash: string, page: int}
 * @phpstan-type Row array{visitor: int, when: string, location: string, station: string, name: string, document: string, email: string, photo: bool, account: string, creatable: bool}
 */
final class AccessPage {

	public const CAPABILITY = Roles::VIEW_ACCESS;

	/**
	 * The nonce's action.
	 */
	public const NONCE = 'waitcast_access';

	/**
	 * Entries a page.
	 */
	public const PER_PAGE = 50;

	/**
	 * What a masked CPF, RF and e-mail look like, Free Form Certificate's
	 * placeholders, so the two plugins show the same shape.
	 */
	public const MASKS = array(
		'cpf'   => '***.***.***-**',
		'rf'    => '***.***-*',
		'email' => '***@***',
	);

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view access records.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$available = Identity::available();
		$filter    = self::requested();
		$found     = $available ? Records::search( $filter, self::PER_PAGE, ( $filter['page'] - 1 ) * self::PER_PAGE ) : array(
			'rows'  => array(),
			'total' => 0,
		);
		$entries   = array_map( array( self::class, 'row' ), $found['rows'] );
		$total     = $found['total'];
		$pages     = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$locations = Locations::where( array(), 'name' );
		require Plugin::dir() . 'templates/admin/access.php';
	}

	/**
	 * The Reveal script, on this screen only.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'waitcast-admin-access', Plugin::asset( 'js/admin-access.js' ), array(), Plugin::assetVersion( 'js/admin-access.js' ), true );
		wp_localize_script(
			'waitcast-admin-access',
			'waitcastAccess',
			array(
				'root'  => esc_url_raw( rest_url( AccessAuditController::NAMESPACE . '/access/visitors/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * The filter of this request: what the form posted, when its nonce
	 * holds; otherwise every location, the first page.
	 *
	 * @return Filter
	 */
	public static function requested(): array {
		$posted = array();
		if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			$posted = wp_unslash( $_POST );
		}
		return self::filter( is_array( $posted ) ? $posted : array() );
	}

	/**
	 * A filter checked: a location id, a CPF or RF reduced to its digits and
	 * hashed when it is one, a page from 1.
	 *
	 * @param array<mixed> $values What was posted.
	 * @return Filter
	 */
	public static function filter( array $values ): array {
		$digits = is_string( $values['document'] ?? null ) ? (string) preg_replace( '/\D+/', '', $values['document'] ) : '';
		$kind   = Capture::kind( $digits );
		return array(
			'location'      => absint( is_scalar( $values['location'] ?? null ) ? $values['location'] : 0 ),
			'document'      => $digits,
			// A value that is no CPF or RF matches nothing, never everything.
			'document_hash' => '' === $digits ? '' : ( '' === $kind ? str_repeat( '0', 64 ) : Encryption::hash( $digits, Capture::HASH_CONTEXT ) ),
			'page'          => max( 1, absint( is_scalar( $values['page'] ?? null ) ? $values['page'] : 1 ) ),
		);
	}

	/**
	 * An entry as the list shows it: masked.
	 *
	 * @param array{entry: int, entered_at: int, location_id: int, issuer_id: int, operator: int|null, declared_by: string, visitor: int, document_kind: string, name_encrypted: string, has_email: bool, has_photo: bool, account: int|null} $entry The entry.
	 * @return Row
	 */
	public static function row( array $entry ): array {
		$location = Locations::find( $entry['location_id'] );
		$issuer   = Devices::find( $entry['issuer_id'] );
		$name     = Encryption::decrypt( $entry['name_encrypted'] );
		$operator = null === $entry['operator'] ? false : get_userdata( $entry['operator'] );
		$station  = null === $issuer ? '—' : (string) $issuer['label'];
		if ( Records::BY_OPERATOR === $entry['declared_by'] ) {
			/* translators: 1: the issuer's label, 2: the operator's name. */
			$station = sprintf( __( '%1$s, on the console by %2$s', 'waitcast' ), $station, $operator instanceof \WP_User ? $operator->display_name : '—' );
		}
		return array(
			'visitor'   => $entry['visitor'],
			'when'      => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['entered_at'] ),
			'location'  => null === $location ? '—' : (string) $location['name'],
			'station'   => $station,
			'name'      => null === $name || '' === $name ? '—' : Names::abbreviate( $name ),
			'document'  => self::MASKS[ $entry['document_kind'] ] ?? '—',
			'email'     => $entry['has_email'] ? self::MASKS['email'] : '—',
			'photo'     => $entry['has_photo'],
			// Which account would name the person: the list only says there is one.
			'account'   => null === $entry['account'] ? '—' : __( 'Linked', 'waitcast' ),
			// An account can be made only from a record with an e-mail and none linked.
			'creatable' => null === $entry['account'] && $entry['has_email'],
		);
	}
}
