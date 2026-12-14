<?php
/**
 * The account an access record belongs to.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

/**
 * Links a visitor to an existing account (#378) through Free Form
 * Certificate's `ffc_resolve_identity_user`, which resolves a CPF, an RF or
 * an e-mail by its own hash and never creates an account. The document is
 * asked first, then the e-mail. Only the user id is kept on the record;
 * nothing on the account changes. It is asked when an entry is stored and
 * the visitor has no account yet.
 */
final class AccountLink {

	/**
	 * Free Form Certificate's filter.
	 */
	public const FILTER = 'ffc_resolve_identity_user';

	/**
	 * The account of a document or an e-mail, 0 for none.
	 *
	 * @param string $kind     `cpf` or `rf`, or '' when no document was given.
	 * @param string $document The document's digits, or ''.
	 * @param string $email    The e-mail, or ''.
	 */
	public static function resolve( string $kind, string $document, string $email ): int {
		if ( ! Identity::available() ) {
			return 0;
		}
		$asks = array();
		if ( '' !== $document && in_array( $kind, array( 'cpf', 'rf' ), true ) ) {
			$asks[] = array( $kind, $document );
		}
		if ( '' !== $email ) {
			$asks[] = array( 'email', $email );
		}
		foreach ( $asks as $ask ) {
			$user = apply_filters( 'ffc_resolve_identity_user', 0, $ask[0], $ask[1] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which resolves an identity to an account.
			if ( is_int( $user ) && $user > 0 && false !== get_userdata( $user ) ) {
				return $user;
			}
		}
		return 0;
	}
}
