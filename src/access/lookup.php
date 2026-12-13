<?php
/**
 * Finding a recurring visitor at an issuer.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Privacy\Encryption;
use WP_Error;

/**
 * An issuer that records access finds a visitor by the CPF or RF (#379), so
 * a recurring visitor does not type their data again. The tablet has no
 * signed-in user, so it must not become a tool to look people up: the answer
 * holds the first name and the current photo only, for the operator to
 * compare, every lookup is written to Free Form Certificate's log as
 * "lookup by issuer X", and an issuer makes at most {@see PER_HOUR} an hour.
 * A refused lookup counts and is logged too.
 */
final class Lookup {

	/**
	 * The most lookups an issuer makes in an hour.
	 */
	public const PER_HOUR = 30;

	/**
	 * The prefix of each issuer's count, a transient per device.
	 */
	public const RATE_PREFIX = 'waitcast_lookup_';

	/**
	 * The log action of a lookup.
	 */
	public const LOG_LOOKUP = 'access_lookup';

	/**
	 * The log action of a lookup refused by the hourly limit.
	 */
	public const LOG_REFUSED = 'access_lookup_refused';

	/**
	 * Find the visitor of a CPF or RF.
	 *
	 * @param array<string, mixed> $issuer   The issuer's row.
	 * @param string               $document The CPF or RF as typed.
	 * @param int                  $now      Unix UTC seconds.
	 * @return array{found: bool, first_name?: string, photo?: string|null, photo_due?: bool}|WP_Error
	 */
	public static function find( array $issuer, string $document, int $now ): array|WP_Error {
		if ( ! Capture::records( $issuer ) || CaptureSettings::OFF === CaptureSettings::fields( $issuer )[ CaptureSettings::DOCUMENT ] ) {
			return new WP_Error( 'waitcast_access_lookup_off', __( 'This issuer does not look visitors up.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$id       = (int) $issuer['id'];
		$location = (int) $issuer['location_id'];
		if ( ! self::withinRate( $id, $now ) ) {
			self::log( self::LOG_REFUSED, $id, $location, null );
			return new WP_Error( 'waitcast_access_lookup_limit', __( 'This issuer has looked up too many visitors in the last hour. Type the data instead.', 'waitcast' ), array( 'status' => 429 ) );
		}

		$digits = (string) preg_replace( '/\D/', '', $document );
		if ( '' === Capture::kind( $digits ) ) {
			return new WP_Error(
				'waitcast_access_document',
				__( 'This CPF or RF is not valid. Check the digits.', 'waitcast' ),
				array(
					'status' => 400,
					'field'  => 'document',
				)
			);
		}

		$visitor = Records::visitorByDocument( Encryption::hash( $digits, Capture::HASH_CONTEXT ) );
		self::log( self::LOG_LOOKUP, $id, $location, null === $visitor ? null : $visitor['id'] );
		if ( null === $visitor ) {
			return array( 'found' => false );
		}

		$name  = (string) Encryption::decrypt( $visitor['name_encrypted'] );
		$photo = CaptureSettings::OFF === CaptureSettings::fields( $issuer )[ CaptureSettings::PHOTO ] || '' === $visitor['photo_file'] ? null : PhotoStore::read( $visitor['photo_file'] );
		return array(
			'found'      => true,
			'first_name' => (string) strtok( $name, ' ' ),
			'photo'      => null === $photo ? null : 'data:image/jpeg;base64,' . base64_encode( $photo ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a photo's transport form, not obfuscation.
			'photo_due'  => PhotoVersions::due( $visitor, $now ),
		);
	}

	/**
	 * Count one lookup, and whether it is within the hour's limit.
	 *
	 * @param int $issuer The issuer's id.
	 * @param int $now    Unix UTC seconds.
	 */
	private static function withinRate( int $issuer, int $now ): bool {
		$key    = self::RATE_PREFIX . $issuer;
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= HOUR_IN_SECONDS ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $key, $window, HOUR_IN_SECONDS );
		return $window['count'] <= self::PER_HOUR;
	}

	/**
	 * Write a lookup to Free Form Certificate's log, ids only.
	 *
	 * @param string   $action   The action.
	 * @param int      $issuer   The issuer's id.
	 * @param int      $location The issuer's location.
	 * @param int|null $visitor  The visitor found, or null.
	 */
	private static function log( string $action, int $issuer, int $location, ?int $visitor ): void {
		do_action(
			'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
			Capture::LOG_SOURCE,
			$action,
			array(
				'issuer'   => $issuer,
				'location' => $location,
				'visitor'  => $visitor,
			),
			0
		);
	}
}
