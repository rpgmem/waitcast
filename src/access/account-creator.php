<?php
/**
 * An account made from one access record.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Privacy\Encryption;
use WP_Error;

/**
 * Creates a `subscriber` account from one access record, or links the record
 * to the account that already holds its e-mail (#378). Only the record's name
 * and e-mail reach the account: never the document or the photo. WordPress
 * sends the person its own e-mail to set a password, so no password passes
 * through anyone's hands. Every refusal is a `WP_Error` whose status the REST
 * route answers.
 *
 * @phpstan-import-type Visitor from Records
 */
final class AccountCreator {

	/**
	 * The role every account made here takes.
	 */
	public const ROLE = 'subscriber';

	/**
	 * Create the account and link the record to it. An e-mail already in use
	 * answers 409 `waitcast_access_email_taken`. The link is
	 * {@see Records::linkAccount()}'s conditional update, so when another
	 * auditor linked the record meanwhile the account just made is deleted
	 * and 409 `waitcast_access_linked` answers.
	 *
	 * @param array<string, mixed> $visitor The record.
	 * @phpstan-param Visitor $visitor
	 * @return int|WP_Error The new account's id.
	 */
	public static function create( array $visitor ): int|WP_Error {
		$person = self::person( $visitor );
		if ( $person instanceof WP_Error ) {
			return $person;
		}
		$existing = get_user_by( 'email', $person['email'] );
		if ( $existing instanceof \WP_User ) {
			return new WP_Error(
				'waitcast_access_email_taken',
				__( 'An account already uses this e-mail. Link the record to it instead.', 'waitcast' ),
				array(
					'status'  => 409,
					'account' => $existing->display_name,
				)
			);
		}

		$parts = preg_split( '/\s+/u', $person['name'], 2 );
		$user  = wp_insert_user(
			array(
				'user_login'   => self::login( $person['email'] ),
				'user_email'   => $person['email'],
				'user_pass'    => wp_generate_password( 32, true, true ),
				'display_name' => $person['name'],
				'first_name'   => is_array( $parts ) ? (string) $parts[0] : $person['name'],
				'last_name'    => is_array( $parts ) && isset( $parts[1] ) ? (string) $parts[1] : '',
				'role'         => self::ROLE,
			)
		);
		if ( $user instanceof WP_Error ) {
			return new WP_Error( 'waitcast_access_account_failed', __( 'The account could not be created. Try again.', 'waitcast' ), array( 'status' => 500 ) );
		}
		if ( ! Records::linkAccount( $visitor['id'], $user ) ) {
			// Another auditor linked the record meanwhile: the account just made goes, before anyone is told of it.
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user );
			return new WP_Error( 'waitcast_access_linked', __( 'This record was linked to an account meanwhile.', 'waitcast' ), array( 'status' => 409 ) );
		}
		wp_new_user_notification( $user, null, 'user' );
		return $user;
	}

	/**
	 * Link the record to the account that holds its e-mail.
	 *
	 * @param array<string, mixed> $visitor The record.
	 * @phpstan-param Visitor $visitor
	 * @return int|WP_Error The account's id.
	 */
	public static function linkByEmail( array $visitor ): int|WP_Error {
		$person = self::person( $visitor );
		if ( $person instanceof WP_Error ) {
			return $person;
		}
		$existing = get_user_by( 'email', $person['email'] );
		if ( ! $existing instanceof \WP_User ) {
			return new WP_Error( 'waitcast_access_no_account', __( 'No account uses this e-mail.', 'waitcast' ), array( 'status' => 404 ) );
		}
		if ( ! Records::linkAccount( $visitor['id'], $existing->ID ) ) {
			return new WP_Error( 'waitcast_access_linked', __( 'This record was linked to an account meanwhile.', 'waitcast' ), array( 'status' => 409 ) );
		}
		return $existing->ID;
	}

	/**
	 * The record's name and e-mail, refused when it is linked or has no
	 * e-mail.
	 *
	 * @param array<string, mixed> $visitor The record.
	 * @phpstan-param Visitor $visitor
	 * @return array{name: string, email: string}|WP_Error
	 */
	private static function person( array $visitor ): array|WP_Error {
		if ( null !== $visitor['user_id'] ) {
			return new WP_Error( 'waitcast_access_linked', __( 'This record is already linked to an account.', 'waitcast' ), array( 'status' => 409 ) );
		}
		$email = '' === $visitor['email_encrypted'] ? '' : (string) Encryption::decrypt( $visitor['email_encrypted'] );
		$name  = trim( (string) Encryption::decrypt( $visitor['name_encrypted'] ) );
		if ( '' === $email || ! is_email( $email ) || '' === $name ) {
			return new WP_Error( 'waitcast_access_no_email', __( 'An account needs the record\'s name and e-mail, and this record has no e-mail.', 'waitcast' ), array( 'status' => 422 ) );
		}
		return array(
			'name'  => $name,
			'email' => $email,
		);
	}

	/**
	 * A login made from the e-mail's local part, free on this site.
	 *
	 * @param string $email The e-mail.
	 */
	private static function login( string $email ): string {
		$local = strstr( $email, '@', true );
		$base  = sanitize_user( false === $local ? '' : $local, true );
		$base  = '' === $base ? 'visitor' : substr( $base, 0, 50 );
		$login = $base;
		$n     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . $n;
			++$n;
		}
		return $login;
	}
}
