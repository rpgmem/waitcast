<?php
/**
 * How a name is shown.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Privacy;

/**
 * The abbreviated name the console shows, and a panel when it is turned on:
 * the first name and the initials of the surnames ("Maria S. O."). The
 * particles between surnames (`da`, `de`, `dos`…) are left out, because an
 * initial of one says nothing.
 */
final class Names {

	/**
	 * The lowercase words that join surnames.
	 */
	private const PARTICLES = array( 'd', 'da', 'das', 'de', 'des', 'di', 'do', 'dos', 'du', 'e', 'y', 'van', 'von', 'del', 'della', 'la', 'le' );

	/**
	 * The first name and the initials of the surnames.
	 *
	 * @param string $name A full name.
	 */
	public static function abbreviate( string $name ): string {
		$words = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || ! $words ) {
			return '';
		}
		$out = array( (string) array_shift( $words ) );
		foreach ( $words as $word ) {
			$bare = trim( mb_strtolower( $word ), "'’" );
			if ( in_array( $bare, self::PARTICLES, true ) ) {
				continue;
			}
			// "D'Ávila" is filed under its surname, not its particle.
			$word  = (string) preg_replace( "/^\\p{L}['’](?=\\p{L})/u", '', $word );
			$out[] = mb_strtoupper( mb_substr( $word, 0, 1 ) ) . '.';
		}
		return implode( ' ', $out );
	}
}
