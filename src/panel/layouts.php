<?php
/**
 * The panel's layouts.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Panel;

use WaitCast\Plugin;

/**
 * The layouts a panel can take (#28): a template file each, which only places
 * the regions (`data-waitcast-panel`) and the tokens (`{{ticket}}`,
 * `{{counter}}`, `{{service}}`, `{{name}}`) that `assets/js/panel.js` fills.
 * A template carries both orientations; the panel's classes arrange it.
 *
 * More layouts join through `waitcast_panel_layouts`, an id => file map; an
 * id is lower-case letters, digits and hyphens, and a file that cannot be
 * read is dropped, so a panel never asks for a layout the page cannot print.
 * There is no layout editor, by decision (#1): a layout is a file.
 */
final class Layouts {

	private const ID_PATTERN = '/^[a-z0-9-]{1,32}$/';

	/**
	 * The layouts, id => template file.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		$dir     = Plugin::dir() . 'templates/panel/';
		$builtin = array();
		foreach ( Config::BUILTIN_LAYOUTS as $id ) {
			$builtin[ $id ] = $dir . $id . '.php';
		}
		$filtered = apply_filters( 'waitcast_panel_layouts', $builtin );
		$layouts  = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $id => $file ) {
			if ( is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id ) && is_string( $file ) && is_readable( $file ) ) {
				$layouts[ $id ] = $file;
			}
		}
		// The content-only layout is the fallback of every panel; it stays.
		if ( ! isset( $layouts[ Config::LAYOUT_CONTENT_ONLY ] ) ) {
			$layouts[ Config::LAYOUT_CONTENT_ONLY ] = $builtin[ Config::LAYOUT_CONTENT_ONLY ];
		}
		return $layouts;
	}

	/**
	 * The ids of the layouts.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}

	/**
	 * Every layout, each inside a `<template>` the panel script clones.
	 */
	public static function templates(): string {
		$out = '';
		foreach ( self::all() as $id => $file ) {
			ob_start();
			include $file;
			$out .= '<template data-waitcast-layout="' . esc_attr( $id ) . '">' . (string) ob_get_clean() . '</template>';
		}
		// A post's card (#100), today's figures (#186), a countdown (#196), a
		// text (#475) and an agenda (#477), the same on every layout.
		ob_start();
		include Plugin::dir() . 'templates/panel/partials/post.php';
		$out .= '<template data-waitcast-post>' . (string) ob_get_clean() . '</template>';
		ob_start();
		include Plugin::dir() . 'templates/panel/partials/figures.php';
		$out .= '<template data-waitcast-figures>' . (string) ob_get_clean() . '</template>';
		ob_start();
		include Plugin::dir() . 'templates/panel/partials/countdown.php';
		$out .= '<template data-waitcast-countdown>' . (string) ob_get_clean() . '</template>';
		ob_start();
		include Plugin::dir() . 'templates/panel/partials/text.php';
		$out .= '<template data-waitcast-text>' . (string) ob_get_clean() . '</template>';
		ob_start();
		include Plugin::dir() . 'templates/panel/partials/agenda.php';
		return $out . '<template data-waitcast-agenda>' . (string) ob_get_clean() . '</template>';
	}
}
