<?php
/**
 * The panel's themes.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

/**
 * A theme is a named set of the panel's `--wc-p-*` tokens (#777): fonts,
 * radii, the badge's and the overlays' colours, the unit and the gap. The
 * panel takes the theme's class, `wc-panel-theme-<id>`, and the script
 * applies its tokens on the panel's root.
 *
 * The accent and the background are the panel's own, picked per panel and
 * checked for contrast by {@see Config}, so a theme cannot set them; nor the
 * tokens the panel script sets while it runs. That keeps one rule: what the
 * administrator picks for a panel always wins over its theme.
 *
 * More themes join through `waitcast_panel_themes`, an id => array{label,
 * tokens} map. An id is lower-case letters, digits and hyphens; a token's
 * name must be a `--wc-p-*` property the panel does not own, and its value a
 * plain CSS value (no `url()`, no braces, no semicolons, no angle brackets),
 * or the token is dropped. The built-in look is {@see self::DEFAULT}, which
 * declares nothing and stays.
 */
final class Themes {

	/**
	 * The built-in theme: the look `panel.css` declares.
	 */
	public const DEFAULT = 'default';

	private const ID_PATTERN = '/^[a-z0-9-]{1,32}$/';

	private const TOKEN_PATTERN = '/^--wc-p-[a-z0-9-]{1,40}$/';

	/**
	 * The longest token value kept.
	 */
	private const VALUE_MAX = 200;

	/**
	 * Tokens a theme cannot set: the panel's own colours, and what the panel
	 * script sets while it runs.
	 */
	public const RESERVED = array(
		'--wc-p-accent',
		'--wc-p-accent-ink',
		'--wc-p-bg',
		'--wc-p-bg-ink',
		'--wc-p-hold',
		'--wc-p-progress',
		'--wc-p-orbit-x',
		'--wc-p-orbit-y',
		'--wc-p-dark-x',
		'--wc-p-dark-y',
	);

	/**
	 * The themes, id => label and tokens, the built-in one first.
	 *
	 * @return array<string, array{label: string, tokens: array<string, string>}>
	 */
	public static function all(): array {
		$builtin  = array(
			self::DEFAULT => array(
				'label'  => __( 'Standard', 'waitcast' ),
				'tokens' => array(),
			),
		);
		$filtered = apply_filters( 'waitcast_panel_themes', $builtin );
		$themes   = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $id => $theme ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) || ! is_array( $theme ) ) {
				continue;
			}
			$label = is_string( $theme['label'] ?? null ) ? sanitize_text_field( $theme['label'] ) : '';
			if ( '' === $label ) {
				/* translators: %s: a theme's id, added by another plugin. */
				$label = sprintf( __( 'Theme "%s"', 'waitcast' ), $id );
			}
			$themes[ $id ] = array(
				'label'  => $label,
				'tokens' => self::DEFAULT === $id ? array() : self::tokensOf( $theme['tokens'] ?? null ),
			);
		}
		// The built-in look is every panel's fallback; it stays, first.
		$default = $themes[ self::DEFAULT ] ?? $builtin[ self::DEFAULT ];
		unset( $themes[ self::DEFAULT ] );
		return array( self::DEFAULT => $default ) + $themes;
	}

	/**
	 * The ids of the themes.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}

	/**
	 * A theme's tokens, none for one that does not exist.
	 *
	 * @param string $id The theme.
	 * @return array<string, string>
	 */
	public static function tokens( string $id ): array {
		return self::all()[ $id ]['tokens'] ?? array();
	}

	/**
	 * The tokens of a theme an extension declared, the ones it may set and
	 * whose value is a plain CSS value.
	 *
	 * @param mixed $tokens What the extension gave.
	 * @return array<string, string>
	 */
	private static function tokensOf( mixed $tokens ): array {
		$out = array();
		foreach ( is_array( $tokens ) ? $tokens : array() as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( self::TOKEN_PATTERN, $name ) || in_array( $name, self::RESERVED, true ) ) {
				continue;
			}
			if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
				continue;
			}
			$value = trim( (string) $value );
			if ( '' === $value || strlen( $value ) > self::VALUE_MAX || 1 === preg_match( '/[;{}<>\\\\]|url\s*\(|expression\s*\(/i', $value ) ) {
				continue;
			}
			$out[ $name ] = $value;
		}
		return $out;
	}
}
