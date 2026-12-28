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
 *
 * A layout can bring its own look and its own pieces (#777):
 *
 *  - an entry may be an array, `file` and an optional `style` (the address
 *    of a stylesheet, enqueued on the panel page after `panel.css`) and
 *    `version`;
 *  - a layout draws a partial through {@see self::partial()}, which takes the
 *    one beside the layout's file (`partials/<name>.php`) before the
 *    built-in one, and the cards (a post, today's figures, a countdown, a
 *    text, an agenda) follow the same lookup per layout.
 */
final class Layouts {

	private const ID_PATTERN = '/^[a-z0-9-]{1,32}$/';

	/**
	 * The cards every layout shows, partial name => the attribute of the
	 * `<template>` the panel script clones.
	 */
	private const CARDS = array(
		'post'      => 'data-waitcast-post',
		'figures'   => 'data-waitcast-figures',
		'countdown' => 'data-waitcast-countdown',
		'text'      => 'data-waitcast-text',
		'agenda'    => 'data-waitcast-agenda',
	);

	/**
	 * The handle prefix of a layout's own stylesheet.
	 */
	public const STYLE_PREFIX = 'waitcast-panel-layout-';

	/**
	 * The layouts, id => template file.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array_map( static fn ( array $entry ): string => $entry['file'], self::entries() );
	}

	/**
	 * The layouts' own stylesheets, id => address and version, for the
	 * layouts that bring one.
	 *
	 * @return array<string, array{url: string, version: string|null}>
	 */
	public static function styles(): array {
		$styles = array();
		foreach ( self::entries() as $id => $entry ) {
			if ( '' !== $entry['style'] ) {
				$styles[ $id ] = array(
					'url'     => $entry['style'],
					'version' => $entry['version'],
				);
			}
		}
		return $styles;
	}

	/**
	 * Enqueues the layouts' own stylesheets, each after `panel.css`. Its
	 * handle is {@see self::STYLE_PREFIX} and the layout's id, the one place
	 * the plugin builds a handle at run time: the file is the extension's,
	 * named by its address.
	 */
	public static function enqueueStyles(): void {
		foreach ( self::styles() as $id => $style ) {
			wp_enqueue_style( self::STYLE_PREFIX . $id, $style['url'], array( 'waitcast-panel' ), $style['version'] );
		}
	}

	/**
	 * The partial a layout draws: the one beside the layout's file when it
	 * has one, else the built-in one. A name is lower-case letters and
	 * hyphens.
	 *
	 * @param string $name The partial, `call`, `next`, `post`, ….
	 * @param string $dir  The layout file's directory (`__DIR__` in it).
	 */
	public static function partial( string $name, string $dir ): string {
		$builtin = Plugin::dir() . 'templates/panel/partials/' . $name . '.php';
		if ( 1 !== preg_match( '/^[a-z-]{1,32}$/', $name ) ) {
			return $builtin;
		}
		$own = rtrim( $dir, '/' ) . '/partials/' . $name . '.php';
		return is_readable( $own ) ? $own : $builtin;
	}

	/**
	 * Every layout's entry, read from the filter and checked.
	 *
	 * @return array<string, array{file: string, style: string, version: string|null}>
	 */
	private static function entries(): array {
		$dir     = Plugin::dir() . 'templates/panel/';
		$builtin = array();
		foreach ( Config::BUILTIN_LAYOUTS as $id ) {
			$builtin[ $id ] = $dir . $id . '.php';
		}
		$filtered = apply_filters( 'waitcast_panel_layouts', $builtin );
		$layouts  = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $id => $entry ) {
			$file  = is_array( $entry ) ? ( $entry['file'] ?? null ) : $entry;
			$style = is_array( $entry ) && is_string( $entry['style'] ?? null ) ? esc_url_raw( $entry['style'], array( 'http', 'https' ) ) : '';
			if ( is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id ) && is_string( $file ) && is_readable( $file ) ) {
				$layouts[ $id ] = array(
					'file'    => $file,
					'style'   => $style,
					'version' => is_array( $entry ) && is_string( $entry['version'] ?? null ) ? $entry['version'] : null,
				);
			}
		}
		// The content-only layout is the fallback of every panel; it stays.
		if ( ! isset( $layouts[ Config::LAYOUT_CONTENT_ONLY ] ) ) {
			$layouts[ Config::LAYOUT_CONTENT_ONLY ] = array(
				'file'    => $builtin[ Config::LAYOUT_CONTENT_ONLY ],
				'style'   => '',
				'version' => null,
			);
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
		// The cards (a post #100, today's figures #186, a countdown #196, a
		// text #475, an agenda #477), the built-in ones for every layout, and
		// a layout's own beside them, marked with the layout they are for
		// (#777).
		$builtin = Plugin::dir() . 'templates/panel/partials/';
		foreach ( self::CARDS as $card => $attribute ) {
			$out .= self::template( $attribute, $builtin . $card . '.php' );
			foreach ( self::all() as $id => $file ) {
				$own = self::partial( $card, dirname( $file ) );
				if ( $own !== $builtin . $card . '.php' ) {
					$out .= self::template( $attribute . ' data-waitcast-for="' . esc_attr( $id ) . '"', $own );
				}
			}
		}
		return $out;
	}

	/**
	 * A partial inside a `<template>` carrying the attributes given.
	 *
	 * @param string $attributes The template's attributes, already escaped.
	 * @param string $file       The partial.
	 */
	private static function template( string $attributes, string $file ): string {
		ob_start();
		include $file;
		return '<template ' . $attributes . '>' . (string) ob_get_clean() . '</template>';
	}
}
