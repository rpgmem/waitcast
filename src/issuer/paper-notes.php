<?php
/**
 * The two lines under a printed ticket's QR code.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

/**
 * A location's paper notes (#721): one line about the QR code, printed only
 * under one, and one about the panel, saying where it is. Each is one line
 * of up to {@see self::MAX} characters, two lines of a 58 mm receipt, which
 * the paper wraps. Stored in the location's `paper_follow_note` and
 * `paper_panel_note` columns; empty prints the translated default.
 */
final class PaperNotes {

	/**
	 * The most characters a note may have.
	 */
	public const MAX = 64;

	/**
	 * The location's columns, by the note each holds.
	 */
	public const COLUMNS = array(
		'follow' => 'paper_follow_note',
		'panel'  => 'paper_panel_note',
	);

	/**
	 * What a note prints when the location left it empty.
	 *
	 * @param string $note `follow` or `panel`.
	 */
	public static function fallback( string $note ): string {
		return 'follow' === $note
			? __( 'Follow your ticket with the QR code above.', 'waitcast' )
			: __( 'Wait for your call on the panel.', 'waitcast' );
	}

	/**
	 * The notes a location's ticket prints: each as saved, or its default.
	 *
	 * @param array<string, mixed>|null $location The location's row.
	 * @return array{follow: string, panel: string}
	 */
	public static function of( ?array $location ): array {
		$notes = array();
		foreach ( self::COLUMNS as $note => $column ) {
			$saved          = is_string( $location[ $column ] ?? null ) ? trim( $location[ $column ] ) : '';
			$notes[ $note ] = '' === $saved ? self::fallback( $note ) : $saved;
		}
		return array(
			'follow' => $notes['follow'],
			'panel'  => $notes['panel'],
		);
	}
}
