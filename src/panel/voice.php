<?php
/**
 * What a panel says when it calls a ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Settings;

/**
 * The spoken call and the chime before it (#30).
 *
 * The voice is the device's own, through Site PWA's `SitePwa.speak()`; this
 * class only gives the panel's script the words and the sound. The phrases are
 * translatable defaults with the `{{ticket}}`, `{{counter}}`, `{{service}}` and `{{sector}}`
 * tokens, one for a call with a desk and one without; WaitCast → Settings
 * replaces them (#52), and `waitcast_call_phrases` has the last word. The
 * chime is drawn by the script with Web Audio, so no audio file ships; the
 * settings' address, then `waitcast_panel_chime`, replace it with an audio
 * file on this site.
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
		$chosen   = array(
			'desk'  => '' !== Settings::callDesk() ? Settings::callDesk() : $defaults['desk'],
			'alone' => '' !== Settings::callAlone() ? Settings::callAlone() : $defaults['alone'],
		);
		$filtered = apply_filters( 'waitcast_call_phrases', $chosen );
		$phrases  = $chosen;
		foreach ( array_keys( $chosen ) as $key ) {
			// A filter's phrase is cut to the limit; the settings screen refuses a long one instead.
			$given = is_array( $filtered ) && is_string( $filtered[ $key ] ?? null ) ? mb_substr( trim( sanitize_text_field( $filtered[ $key ] ) ), 0, self::PHRASE_MAX ) : '';
			$value = self::phrase( $given );
			if ( '' !== $value ) {
				$phrases[ $key ] = $value;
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
		return self::local( apply_filters( 'waitcast_panel_chime', Settings::chime() ) );
	}

	/**
	 * A phrase as a panel may speak it: plain text, at most
	 * {@see PHRASE_MAX} characters, with the `{{ticket}}` token; anything
	 * else is empty.
	 *
	 * @param mixed $value The phrase.
	 */
	public static function phrase( mixed $value ): string {
		$value = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		return '' !== $value && str_contains( $value, '{{ticket}}' ) && mb_strlen( $value ) <= self::PHRASE_MAX ? $value : '';
	}

	/**
	 * What the new-ticket alert shows and says (#545): the text set in
	 * Devices → Panel defaults, or the default.
	 */
	public static function wakeText(): string {
		$text = Settings::wakeText();
		return '' !== $text ? $text : self::wakeDefault();
	}

	/**
	 * The new-ticket alert's default text.
	 */
	public static function wakeDefault(): string {
		/* translators: shown and spoken by a panel when a ticket arrives after its queues were idle. */
		return __( 'New ticket in the queue. Please wait to be called.', 'waitcast' );
	}

	/**
	 * Plain text a panel may show and speak, cut to {@see PHRASE_MAX}
	 * characters; anything else is empty.
	 *
	 * @param mixed $value The text.
	 */
	public static function text( mixed $value ): string {
		return is_string( $value ) ? mb_substr( trim( sanitize_text_field( $value ) ), 0, self::PHRASE_MAX ) : '';
	}

	/**
	 * An address on this site, or empty.
	 *
	 * @param mixed $value The address.
	 */
	public static function local( mixed $value ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}
		$url  = esc_url_raw( trim( $value ), array( 'http', 'https' ) );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $url && is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home ) ? $url : '';
	}
}
