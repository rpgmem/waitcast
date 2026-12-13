<?php
/**
 * Whether Free Form Certificate lends access control what it needs.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

/**
 * Access control (#375) records who enters a building, and every record is
 * audited and tied to an account through Free Form Certificate: its activity
 * log keeps the audit, and its identity lookup finds the account a CPF, an RF
 * or an e-mail belongs to (rpgmem/ffcertificate#3243). WaitCast keeps no
 * audit trail or identity register of its own, so access control is offered
 * only while that contract answers; queues never depend on it.
 *
 * The contract is read through `ffc_identity_api`, which Free Form
 * Certificate answers with the version it speaks; nothing here names one of
 * its classes, so either plugin runs without the other.
 */
final class Identity {

	/**
	 * The filter Free Form Certificate answers with its contract's version.
	 */
	public const FILTER = 'ffc_identity_api';

	/**
	 * The version this plugin speaks.
	 */
	public const API = 1;

	/**
	 * Whether the contract answers in a version this plugin speaks.
	 */
	public static function available(): bool {
		return self::API <= self::version();
	}

	/**
	 * The version Free Form Certificate answers, 0 without it.
	 */
	public static function version(): int {
		$version = apply_filters( 'ffc_identity_api', 0 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's filter, which answers its contract's version.
		return is_int( $version ) || ( is_string( $version ) && ctype_digit( $version ) ) ? (int) $version : 0;
	}
}
