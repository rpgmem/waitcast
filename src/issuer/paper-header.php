<?php
/**
 * The text at the top of a printed ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Issuer;

/**
 * A location's paper header (#599): up to {@see self::LINES} lines of up to
 * {@see self::WIDTH} characters, the width a 58 mm receipt prints in its
 * normal font, so the same text fits both papers. Stored in the location's
 * `paper_header` column, one line per row of text; empty prints the
 * location's name.
 */
final class PaperHeader {

	/**
	 * How many lines the header may have.
	 */
	public const LINES = 3;

	/**
	 * How many characters a line may have.
	 */
	public const WIDTH = 32;

	/**
	 * The column's size: the lines and the breaks between them.
	 */
	public const MAX = self::LINES * self::WIDTH + self::LINES - 1;

	/**
	 * A typed header made tidy: line breaks unified, each line trimmed and
	 * its inner spaces collapsed, blank lines dropped.
	 *
	 * @param string $text What was typed.
	 */
	public static function normalize( string $text ): string {
		$lines = array();
		$split = preg_split( '/\R/u', $text );
		foreach ( false === $split ? array() : $split as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Whether a normalized header fits the paper.
	 *
	 * @param string $text A header as {@see self::normalize()} returns it.
	 */
	public static function fits( string $text ): bool {
		if ( '' === $text ) {
			return true;
		}
		$lines = explode( "\n", $text );
		if ( count( $lines ) > self::LINES ) {
			return false;
		}
		foreach ( $lines as $line ) {
			if ( mb_strlen( $line ) > self::WIDTH ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The lines a location's ticket prints at the top: its header, or its
	 * name cut to a line when it has none.
	 *
	 * @param array<string, mixed>|null $location The location's row.
	 * @return list<string>
	 */
	public static function lines( ?array $location ): array {
		$header = self::normalize( (string) ( $location['paper_header'] ?? '' ) );
		if ( '' !== $header && self::fits( $header ) ) {
			return explode( "\n", $header );
		}
		$name = trim( (string) ( $location['name'] ?? '' ) );
		return '' === $name ? array() : array( mb_substr( $name, 0, self::WIDTH ) );
	}
}
