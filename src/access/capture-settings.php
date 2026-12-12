<?php
/**
 * What an issuer that records access asks for.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Model\Devices;
use WP_Error;

/**
 * An issuer's capture settings (#377), in its `settings` JSON beside the
 * purpose: for each field after the name, off, optional or required, and the
 * purpose notice shown before capture and kept with each entry.
 *
 * The name is always asked for, because filling it in is the visitor's
 * declaration of age. The console asks for the CPF or RF whatever the setting
 * says, because typing it is the operator's confirmation.
 */
final class CaptureSettings {

	public const OFF      = 'off';
	public const OPTIONAL = 'optional';
	public const REQUIRED = 'required';
	public const STATES   = array( self::OFF, self::OPTIONAL, self::REQUIRED );

	public const EMAIL    = 'email';
	public const DOCUMENT = 'document';
	public const PHOTO    = 'photo';

	/**
	 * Each field and the state a new issuer starts with: the CPF or RF
	 * required, since it is what keeps one record per person.
	 */
	public const DEFAULTS = array(
		self::DOCUMENT => self::REQUIRED,
		self::EMAIL    => self::OFF,
		self::PHOTO    => self::OFF,
	);

	/**
	 * The settings key of the fields.
	 */
	public const FIELDS_KEY = 'access_fields';

	/**
	 * The settings key of the purpose notice.
	 */
	public const NOTICE_KEY = 'access_notice';

	/**
	 * The longest purpose notice, in characters.
	 */
	public const NOTICE_MAX = 400;

	/**
	 * The fields in words, in the order the screen shows them.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::DOCUMENT => __( 'CPF or RF', 'waitcast' ),
			self::EMAIL    => __( 'E-mail', 'waitcast' ),
			self::PHOTO    => __( 'Photo', 'waitcast' ),
		);
	}

	/**
	 * The states in words.
	 *
	 * @return array<string, string>
	 */
	public static function stateLabels(): array {
		return array(
			self::OFF      => __( 'Not asked', 'waitcast' ),
			self::OPTIONAL => __( 'Optional', 'waitcast' ),
			self::REQUIRED => __( 'Required', 'waitcast' ),
		);
	}

	/**
	 * An issuer's fields, read leniently: an unknown or missing state is the
	 * default.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @return array<string, string>
	 */
	public static function fields( array $device ): array {
		$stored = self::settings( $device )[ self::FIELDS_KEY ] ?? null;
		$fields = array();
		foreach ( self::DEFAULTS as $field => $default ) {
			$state            = is_array( $stored ) ? ( $stored[ $field ] ?? null ) : null;
			$fields[ $field ] = is_string( $state ) && in_array( $state, self::STATES, true ) ? $state : $default;
		}
		return $fields;
	}

	/**
	 * An issuer's purpose notice, '' for none.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 */
	public static function notice( array $device ): string {
		$notice = self::settings( $device )[ self::NOTICE_KEY ] ?? '';
		return is_string( $notice ) ? $notice : '';
	}

	/**
	 * Clean a posted notice: plain text, line breaks kept.
	 *
	 * @param string $notice The notice as typed.
	 */
	public static function cleanNotice( string $notice ): string {
		return trim( sanitize_textarea_field( $notice ) );
	}

	/**
	 * Save an issuer's capture settings, keeping whatever else its settings
	 * hold. Every value is checked before anything is written.
	 *
	 * @param int                   $id     The device's id.
	 * @param array<string, string> $fields Field => state.
	 * @param string                $notice The purpose notice, cleaned.
	 * @return true|WP_Error
	 */
	public static function save( int $id, array $fields, string $notice ): true|WP_Error {
		$device = Devices::find( $id );
		if ( null === $device || Devices::KIND_ISSUER !== $device['kind'] || null !== $device['revoked_at'] ) {
			return new WP_Error( 'waitcast_not_issuer', __( 'This device is not an active issuer.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$clean = array();
		foreach ( self::DEFAULTS as $field => $default ) {
			$state = $fields[ $field ] ?? $default;
			if ( ! in_array( $state, self::STATES, true ) ) {
				return new WP_Error(
					'waitcast_access_field',
					__( 'Choose whether each field is asked for.', 'waitcast' ),
					array(
						'status' => 400,
						'key'    => $field,
					)
				);
			}
			$clean[ $field ] = $state;
		}
		if ( mb_strlen( $notice ) > self::NOTICE_MAX ) {
			return new WP_Error(
				'waitcast_access_notice',
				/* translators: %d: the most characters the notice may have. */
				sprintf( __( 'Write the notice in %d characters or fewer.', 'waitcast' ), self::NOTICE_MAX ),
				array(
					'status' => 400,
					'key'    => self::NOTICE_KEY,
				)
			);
		}
		$settings                     = self::settings( $device );
		$settings[ self::FIELDS_KEY ] = $clean;
		$settings[ self::NOTICE_KEY ] = $notice;
		return Devices::update( $id, array( 'settings' => (string) wp_json_encode( $settings ) ) );
	}

	/**
	 * What a capture screen needs: the fields and the notice.
	 *
	 * @param array<string, mixed> $device The issuer's row.
	 * @return array{fields: array<string, string>, notice: string}
	 */
	public static function forScreen( array $device ): array {
		return array(
			'fields' => self::fields( $device ),
			'notice' => self::notice( $device ),
		);
	}

	/**
	 * A device's settings as an array.
	 *
	 * @param array<string, mixed> $device The device's row.
	 * @return array<string, mixed>
	 */
	private static function settings( array $device ): array {
		$settings = is_string( $device['settings'] ?? null ) ? json_decode( $device['settings'], true ) : null;
		return is_array( $settings ) ? $settings : array();
	}
}
