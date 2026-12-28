<?php
/**
 * Recording who enters.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

use WaitCast\Admin\TicketsPage;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\Purpose;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\TicketService;
use WP_Error;

/**
 * Records an entry (#377): checks what was typed against the issuer's
 * {@see CaptureSettings}, keeps one visitor per CPF or RF, writes the photo
 * encrypted, adds the entry, and tells Free Form Certificate's activity log,
 * with ids only.
 *
 * Two declarations, never a checkbox: at an issuer the visitor declares being
 * 18 or over by filling in the name ({@see Records::BY_VISITOR}); on the
 * console the operator confirms it by typing the CPF or RF, which the console
 * therefore always asks for ({@see Records::BY_OPERATOR}, the entry naming
 * the operator).
 *
 * Everything is checked before anything is written, and the capture is one
 * request, so a capture abandoned on the screen stores nothing.
 *
 * A visitor already recorded under the CPF or RF (#379) need not type the
 * name again: the record's is kept. Their photo is asked for again when it
 * is a year old ({@see PhotoVersions::stale()}), and always when the
 * operator says it does not match the person (`mismatch`), which keeps the
 * old one beside the new one for the auditor.
 *
 * The name is a contract (#754): Free Form Certificate's integration check
 * (`.github/scripts/waitcast-integration-check.php`) reads `LOG_ENTRY`,
 * `LOG_SOURCE` and `labels()` from `WaitCast\Access\Capture`, so it keeps
 * its name; the content screen's page capture is `Content\PageCapture`.
 *
 * @phpstan-import-type Visitor from Records
 * @phpstan-type Input array{name: string, email: string, document: string, photo: string, mismatch: bool}
 * @phpstan-type Prepared array{name: string, email: string, document: string, kind: string, photo: string, mismatch: bool, notice: string}
 */
final class Capture {

	/**
	 * The hash context of a CPF or RF, apart from every other keyed hash.
	 */
	public const HASH_CONTEXT = 'access-document';

	/**
	 * The context of the e-mail's keyed hash, which finds a person with no
	 * account for WordPress's privacy tools (#380).
	 */
	public const EMAIL_CONTEXT = 'access-email';

	/**
	 * The source this plugin writes under in Free Form Certificate's log.
	 */
	public const LOG_SOURCE = 'waitcast';

	/**
	 * The action of a recorded entry.
	 */
	public const LOG_ENTRY = 'access_entry';

	/**
	 * Register the label of the plugin's log entries on Free Form
	 * Certificate's log screen.
	 */
	public static function register(): void {
		add_filter( 'ffc_external_activity_labels', array( self::class, 'labels' ) );
	}

	/**
	 * The labels of this plugin's log entries.
	 *
	 * @param mixed $labels What the filter carried.
	 * @return array<string, string>
	 */
	public static function labels( mixed $labels ): array {
		$labels                              = is_array( $labels ) ? $labels : array();
		$prefix                              = 'external_' . self::LOG_SOURCE . '_';
		$labels[ $prefix . self::LOG_ENTRY ] = __( 'Access Entry Recorded (WaitCast)', 'waitcast' );
		$labels[ $prefix . \WaitCast\Rest\AccessAuditController::LOG_REVEAL ]  = __( 'Access Record Revealed (WaitCast)', 'waitcast' );
		$labels[ $prefix . \WaitCast\Rest\AccessAuditController::LOG_CREATED ] = __( 'Account Created from an Access Record (WaitCast)', 'waitcast' );
		$labels[ $prefix . \WaitCast\Rest\AccessAuditController::LOG_LINKED ]  = __( 'Access Record Linked to an Account (WaitCast)', 'waitcast' );
		$labels[ $prefix . Lookup::LOG_LOOKUP ]                                = __( 'Visitor Looked Up at an Issuer (WaitCast)', 'waitcast' );
		$labels[ $prefix . EntryReport::LOG_EXPORTED ]                         = __( 'Access Report Downloaded (WaitCast)', 'waitcast' );
		$labels[ $prefix . Lookup::LOG_REFUSED ]                               = __( 'Visitor Lookup Refused by the Hourly Limit (WaitCast)', 'waitcast' );
		$labels[ $prefix . TicketsPage::LOG_EXPORTED ]                         = __( 'Tickets Downloaded (WaitCast)', 'waitcast' );
		$labels[ $prefix . AccessPersonalData::LOG_ERASED ]                    = __( 'Access Record Erased on a Privacy Request (WaitCast)', 'waitcast' );
		return $labels;
	}

	/**
	 * The raw input of a request, as strings.
	 *
	 * @param array<string, mixed> $params The request's parameters.
	 * @return array{name: string, email: string, document: string, photo: string, mismatch: bool}
	 * @phpstan-return Input
	 */
	public static function input( array $params ): array {
		$text     = static fn( mixed $value ): string => is_string( $value ) ? $value : '';
		$mismatch = $params['mismatch'] ?? false;
		return array(
			'name'     => $text( $params['name'] ?? '' ),
			'email'    => $text( $params['email'] ?? '' ),
			'document' => $text( $params['document'] ?? '' ),
			'photo'    => $text( $params['photo'] ?? '' ),
			'mismatch' => true === $mismatch || 1 === $mismatch || '1' === $mismatch || 'true' === $mismatch,
		);
	}

	/**
	 * Whether an issuer records access now: its purpose does, and the
	 * contract with Free Form Certificate answers.
	 *
	 * @param array<string, mixed> $issuer The issuer's row.
	 */
	public static function records( array $issuer ): bool {
		return Purpose::records( Purpose::of( $issuer ) );
	}

	/**
	 * Check a capture against an issuer's settings, writing nothing.
	 *
	 * @param array<string, mixed>       $issuer   The issuer's row.
	 * @param array<string, string|bool> $input What was typed.
	 * @phpstan-param Input $input
	 * @param bool                       $operator Whether an operator registers it (the console).
	 * @param int|null                   $now      The moment, Unix UTC seconds; null for now.
	 * @return array<string, string|bool>|WP_Error
	 * @phpstan-return Prepared|WP_Error
	 */
	public static function prepare( array $issuer, array $input, bool $operator, ?int $now = null ): array|WP_Error {
		if ( ! self::records( $issuer ) ) {
			return new WP_Error( 'waitcast_access_unavailable', __( 'This issuer does not record access.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$fields = CaptureSettings::fields( $issuer );
		if ( $operator ) {
			$fields[ CaptureSettings::DOCUMENT ] = CaptureSettings::REQUIRED;
		}

		$document = '';
		$kind     = '';
		if ( CaptureSettings::OFF !== $fields[ CaptureSettings::DOCUMENT ] ) {
			$digits = (string) preg_replace( '/\D/', '', $input['document'] );
			if ( '' === $digits ) {
				if ( CaptureSettings::REQUIRED === $fields[ CaptureSettings::DOCUMENT ] ) {
					return self::refused( 'document', __( 'Type the CPF or the RF.', 'waitcast' ) );
				}
			} else {
				$kind = self::kind( $digits );
				if ( '' === $kind ) {
					return self::refused( 'document', __( 'This CPF or RF is not valid. Check the digits.', 'waitcast' ) );
				}
				$document = $digits;
			}
		}
		$known = '' === $document ? null : Records::visitorByDocument( Encryption::hash( $document, self::HASH_CONTEXT ) );

		$name = TicketService::cleanName( $input['name'] );
		if ( '' === $name && null !== $known ) {
			$name = (string) Encryption::decrypt( $known['name_encrypted'] );
		}
		if ( ! Issuer::fullName( $name ) ) {
			return self::refused( 'name', __( 'Type the full name, with at least a first and a last name.', 'waitcast' ) );
		}

		$email = '';
		if ( CaptureSettings::OFF !== $fields[ CaptureSettings::EMAIL ] ) {
			$email = strtolower( trim( sanitize_email( $input['email'] ) ) );
			if ( '' === trim( $input['email'] ) ) {
				if ( CaptureSettings::REQUIRED === $fields[ CaptureSettings::EMAIL ] && ( null === $known || '' === $known['email_encrypted'] ) ) {
					return self::refused( 'email', __( 'Type the e-mail address.', 'waitcast' ) );
				}
			} elseif ( ! is_email( $email ) ) {
				return self::refused( 'email', __( 'Type a valid e-mail address.', 'waitcast' ) );
			}
		}

		// A recurring visitor's photo is asked for again when it is a year
		// old or does not match them (#379).
		$mismatch = null !== $known && $input['mismatch'];
		$rule     = $fields[ CaptureSettings::PHOTO ];
		if ( CaptureSettings::OFF !== $rule && null !== $known && ( $mismatch || PhotoVersions::stale( $known, $now ?? time() ) ) ) {
			$rule = CaptureSettings::REQUIRED;
		}
		$photo = '';
		if ( CaptureSettings::OFF !== $rule ) {
			if ( '' === $input['photo'] ) {
				if ( CaptureSettings::REQUIRED === $rule ) {
					return self::refused( 'photo', __( 'Take the photo.', 'waitcast' ) );
				}
			} else {
				$photo = self::photo( $input['photo'] );
				if ( '' === $photo ) {
					return self::refused( 'photo', __( 'The photo could not be read. Take it again.', 'waitcast' ) );
				}
			}
		}
		if ( $mismatch && '' === $photo ) {
			return self::refused( 'photo', __( 'Take the new photo.', 'waitcast' ) );
		}

		return array(
			'name'     => $name,
			'email'    => $email,
			'document' => $document,
			'kind'     => $kind,
			'photo'    => $photo,
			'mismatch' => $mismatch,
			'notice'   => CaptureSettings::notice( $issuer ),
		);
	}

	/**
	 * Store a prepared capture: the visitor, the photo and the entry.
	 *
	 * @param array<string, mixed>       $issuer   The issuer's row.
	 * @param array<string, string|bool> $prepared What {@see prepare()} returned.
	 * @phpstan-param Prepared $prepared
	 * @param int                        $operator The operator's account, 0 at an issuer.
	 * @param int                        $now      The moment, Unix UTC seconds.
	 * @param int|null                   $ticket   The ticket issued with the entry, if any.
	 * @return array{entry: int, visitor: int}|WP_Error
	 */
	public static function store( array $issuer, array $prepared, int $operator, int $now, ?int $ticket = null ): array|WP_Error {
		$photo = '';
		if ( '' !== $prepared['photo'] ) {
			$photo = (string) PhotoStore::write( $prepared['photo'] );
			if ( '' === $photo ) {
				return new WP_Error( 'waitcast_access_store', __( 'The entry could not be recorded. Try again.', 'waitcast' ), array( 'status' => 500 ) );
			}
		}

		$visitor = self::visitor( $prepared, $photo, $operator, $now );
		if ( $visitor instanceof WP_Error ) {
			if ( '' !== $photo ) {
				PhotoStore::delete( $photo );
			}
			return $visitor;
		}

		$entry = Records::insertEntry(
			array(
				'visitor_id'  => $visitor['id'],
				'location_id' => (int) $issuer['location_id'],
				'issuer_id'   => (int) $issuer['id'],
				'user_id'     => $operator > 0 ? $operator : null,
				'declared_by' => $operator > 0 ? Records::BY_OPERATOR : Records::BY_VISITOR,
				'notice'      => $prepared['notice'],
				'ticket_id'   => $ticket,
				'entered_at'  => $now,
			)
		);
		if ( 0 === $entry ) {
			if ( $visitor['created'] ) {
				Records::deleteVisitor( $visitor['id'] );
				if ( '' !== $photo ) {
					PhotoStore::delete( $photo );
				}
			}
			return new WP_Error( 'waitcast_access_store', __( 'The entry could not be recorded. Try again.', 'waitcast' ), array( 'status' => 500 ) );
		}

		// Ids only: the log is read by other staff, and the person's data
		// stays behind this plugin's own audited Reveal (#378).
		do_action(
			'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
			self::LOG_SOURCE,
			self::LOG_ENTRY,
			array(
				'entry'       => $entry,
				'visitor'     => $visitor['id'],
				'location'    => (int) $issuer['location_id'],
				'issuer'      => (int) $issuer['id'],
				'declared_by' => $operator > 0 ? Records::BY_OPERATOR : Records::BY_VISITOR,
			),
			$operator
		);

		return array(
			'entry'   => $entry,
			'visitor' => $visitor['id'],
		);
	}

	/**
	 * Prepare and store in one call, for a capture with no ticket.
	 *
	 * @param array<string, mixed>       $issuer   The issuer's row.
	 * @param array<string, string|bool> $input What was typed.
	 * @phpstan-param Input $input
	 * @param int                        $operator The operator's account, 0 at an issuer.
	 * @param int                        $now      The moment, Unix UTC seconds.
	 * @return array{entry: int, visitor: int}|WP_Error
	 */
	public static function record( array $issuer, array $input, int $operator, int $now ): array|WP_Error {
		$prepared = self::prepare( $issuer, $input, $operator > 0, $now );
		return $prepared instanceof WP_Error ? $prepared : self::store( $issuer, $prepared, $operator, $now );
	}

	/**
	 * The kind of a CPF or RF, by its digits: `cpf` for eleven with matching
	 * check digits, `rf` for seven whose check digit matches (#797), '' for
	 * anything else.
	 *
	 * The RF's check digit is Free Form Certificate's rule
	 * (`DocumentFormatter::rf_check_digit()`): the first six digits weighted
	 * 7 to 2, `dv = (11 - sum mod 11) mod 10`.
	 *
	 * @param string $digits The digits.
	 */
	public static function kind( string $digits ): string {
		if ( 1 !== preg_match( '/^\d+$/', $digits ) || 1 === preg_match( '/^(\d)\1+$/', $digits ) ) {
			return '';
		}
		if ( 7 === strlen( $digits ) ) {
			$sum = 0;
			for ( $c = 0; $c < 6; $c++ ) {
				$sum += (int) $digits[ $c ] * ( 7 - $c );
			}
			return ( 11 - $sum % 11 ) % 10 === (int) $digits[6] ? 'rf' : '';
		}
		if ( 11 !== strlen( $digits ) ) {
			return '';
		}
		for ( $t = 9; $t < 11; $t++ ) {
			$sum = 0;
			for ( $c = 0; $c < $t; $c++ ) {
				$sum += (int) $digits[ $c ] * ( $t + 1 - $c );
			}
			if ( ( ( 10 * $sum ) % 11 ) % 10 !== (int) $digits[ $t ] ) {
				return '';
			}
		}
		return 'cpf';
	}

	/**
	 * A photo sent as a JPEG data URL or bare base64, decoded, or '' when it
	 * is not one the store accepts.
	 *
	 * @param string $sent What the screen sent.
	 */
	public static function photo( string $sent ): string {
		$data  = (string) preg_replace( '#^data:image/jpeg;base64,#', '', trim( $sent ) );
		$bytes = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a photo's transport form, not obfuscation.
		return is_string( $bytes ) && PhotoStore::acceptable( $bytes ) ? $bytes : '';
	}

	/**
	 * The visitor for a capture: the one its document belongs to, brought up
	 * to date, or a new one.
	 *
	 * @param array<string, string|bool> $prepared What {@see prepare()} returned.
	 * @phpstan-param Prepared $prepared
	 * @param string                     $photo    The stored photo's file name, '' for none.
	 * @param int                        $operator The operator's account, 0 at an issuer.
	 * @param int                        $now      The moment, Unix UTC seconds.
	 * @return array{id: int, created: bool}|WP_Error
	 */
	private static function visitor( array $prepared, string $photo, int $operator, int $now ): array|WP_Error {
		$hash = '' === $prepared['document'] ? null : Encryption::hash( $prepared['document'], self::HASH_CONTEXT );

		$changes = array(
			'name_encrypted' => Encryption::encrypt( $prepared['name'] ),
			'updated_at'     => $now,
		);
		if ( '' !== $prepared['email'] ) {
			$changes['email_encrypted'] = Encryption::encrypt( $prepared['email'] );
			$changes['email_hash']      = Encryption::hash( $prepared['email'], self::EMAIL_CONTEXT );
		}
		$fresh = array();
		if ( '' !== $photo ) {
			$fresh = array(
				'photo_file' => $photo,
				'photo_at'   => $now,
				'photo_by'   => $operator > 0 ? $operator : null,
			);
		}

		// Two tries: a visitor recorded at the same moment by another issuer
		// makes the insert fail on the unique hash, and is then found.
		for ( $try = 0; $try < 2; $try++ ) {
			$found = null === $hash ? null : Records::visitorByDocument( $hash );
			if ( null !== $found ) {
				// An account created since the last entry is linked now; a link
				// already made is kept.
				$account  = null === $found['user_id'] ? AccountLink::resolve( $prepared['kind'], $prepared['document'], $prepared['email'] ) : 0;
				$versions = '' === $photo ? array(
					'changes' => array(),
					'delete'  => array(),
				) : PhotoVersions::replace( $found, $photo, $operator, $prepared['mismatch'], $now );
				if ( ! Records::updateVisitor( $found['id'], $versions['changes'] + $changes + ( $account > 0 ? array( 'user_id' => $account ) : array() ) ) ) {
					return new WP_Error( 'waitcast_access_store', __( 'The entry could not be recorded. Try again.', 'waitcast' ), array( 'status' => 500 ) );
				}
				foreach ( $versions['delete'] as $file ) {
					PhotoStore::delete( $file );
				}
				return array(
					'id'      => $found['id'],
					'created' => false,
				);
			}
			$account = AccountLink::resolve( $prepared['kind'], $prepared['document'], $prepared['email'] );
			$id      = Records::insertVisitor(
				array_merge(
					array(
						'user_id'            => $account > 0 ? $account : null,
						'document_hash'      => $hash,
						'document_kind'      => $prepared['kind'],
						'document_encrypted' => '' === $prepared['document'] ? '' : Encryption::encrypt( $prepared['document'] ),
						'email_encrypted'    => '',
						'photo_file'         => '',
						'created_at'         => $now,
					),
					$fresh,
					$changes
				)
			);
			if ( $id > 0 ) {
				return array(
					'id'      => $id,
					'created' => true,
				);
			}
			if ( null === $hash ) {
				break;
			}
		}
		return new WP_Error( 'waitcast_access_store', __( 'The entry could not be recorded. Try again.', 'waitcast' ), array( 'status' => 500 ) );
	}

	/**
	 * A refusal naming its field.
	 *
	 * @param string $field   The field.
	 * @param string $message What to say.
	 */
	private static function refused( string $field, string $message ): WP_Error {
		return new WP_Error(
			'waitcast_access_' . $field,
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
