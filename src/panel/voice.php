<?php
/**
 * What a panel says when it calls a ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

/**
 * The spoken call and the chime before it (#30).
 *
 * The voice is the device's own, through Site PWA's `SitePwa.speak()`; this
 * class only gives the panel's script the words and the sound. The phrases are
 * translatable defaults with the `{{ticket}}`, `{{counter}}` and `{{service}}`
 * tokens, one for a call with a desk and one without, and a site changes them
 * through `waitcast_call_phrases`. The chime is drawn by the script with Web
 * Audio, so no audio file ships; `waitcast_panel_chime` replaces it with an
 * audio file on this site.
 */
final class Voice {

	/**
	 * The longest phrase kept, so a filter cannot make a panel talk for a
	 * minute.
	 */
	public const PHRASE_MAX = 160;

	/**
	 * The phrases a call is spoken with.
	 *
	 * @return array{desk: string, alone: string} With a desk, and without one.
	 */
	public static function phrases(): array {
		$defaults = array(
			/* translators: spoken by the panel. {{ticket}} is the ticket code, {{counter}} the desk; keep both tokens as they are. */
			'desk'  => __( 'Ticket {{ticket}}, {{counter}}', 'waitcast' ),
			/* translators: spoken by the panel when the call has no desk. {{ticket}} is the ticket code; keep the token as it is. */
			'alone' => __( 'Ticket {{ticket}}', 'waitcast' ),
		);
		/**
		 * Filters the phrases a panel speaks a call with.
		 *
		 * @param array{desk: string, alone: string} $phrases With a desk, and without one.
		 */
		$filtered = apply_filters( 'waitcast_call_phrases', $defaults );
		$phrases  = $defaults;
		foreach ( array_keys( $defaults ) as $key ) {
			$value = is_array( $filtered ) && is_string( $filtered[ $key ] ?? null ) ? trim( sanitize_text_field( $filtered[ $key ] ) ) : '';
			if ( '' !== $value && str_contains( $value, '{{ticket}}' ) ) {
				$phrases[ $key ] = mb_substr( $value, 0, self::PHRASE_MAX );
			}
		}
		return $phrases;
	}

	/**
	 * The address of the chime's audio file, or empty for the drawn one.
	 * An address off this site is refused: a panel plays only the site's own
	 * files.
	 */
	public static function chime(): string {
		/**
		 * Filters the chime played before a call: the address of an audio file
		 * on this site, or empty for the default chime.
		 *
		 * @param string $url The address.
		 */
		$url = apply_filters( 'waitcast_panel_chime', '' );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$url  = esc_url_raw( $url, array( 'http', 'https' ) );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $url && is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home ) ? $url : '';
	}
}
