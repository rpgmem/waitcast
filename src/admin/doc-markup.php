<?php
/**
 * The building blocks of a documentation topic.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the parts a topic under `templates/docs/` is made of (#483): a lead,
 * links to its sections, headings, paragraphs, lists, steps, option lists,
 * tables and notes. A topic then holds text and no markup, and every value is
 * escaped here, in one place.
 *
 * Text takes two marks of its own, written into the translatable string so a
 * translation keeps them: `**Label**` is a label as the screen prints it (a
 * button, a field, a choice) and `` `text` `` is code, an address or a
 * shortcode. Nothing else is read as markup.
 */
final class DocMarkup {

	/**
	 * A piece of text, escaped, with its labels and code marked.
	 *
	 * @param string $text The text, with `**label**` and `` `code` `` marks.
	 * @return string Safe HTML.
	 */
	public static function text( string $text ): string {
		$html = esc_html( $text );
		$html = (string) preg_replace( '/\*\*(.+?)\*\*/u', '<span class="wc-doc-ui">$1</span>', $html );
		return (string) preg_replace( '/`(.+?)`/u', '<code>$1</code>', $html );
	}

	/**
	 * The sentence that opens a topic.
	 *
	 * @param string $text What the screen is for.
	 * @return void
	 */
	public static function lead( string $text ): void {
		self::out( '<p class="wc-doc-lead">' . self::text( $text ) . '</p>' );
	}

	/**
	 * Links to the topic's sections, in their order.
	 *
	 * @param string                $topic    The topic's id.
	 * @param array<string, string> $sections Section id => its heading.
	 * @return void
	 */
	public static function toc( string $topic, array $sections ): void {
		$html = '<ul class="wc-doc-toc">';
		foreach ( $sections as $id => $title ) {
			$html .= '<li><a href="#' . esc_attr( self::anchor( $topic, $id ) ) . '">' . esc_html( $title ) . '</a></li>';
		}
		self::out( $html . '</ul>' );
	}

	/**
	 * A section's heading, which the topic's links reach.
	 *
	 * @param string $topic The topic's id.
	 * @param string $id    The section's id.
	 * @param string $icon  An icon of the registry.
	 * @param string $title The heading.
	 * @return void
	 */
	public static function heading( string $topic, string $id, string $icon, string $title ): void {
		self::out( '<h3 class="wc-doc-heading" id="' . esc_attr( self::anchor( $topic, $id ) ) . '">' . Icons::svg( $icon ) . '<span>' . esc_html( $title ) . '</span></h3>' );
	}

	/**
	 * A small heading inside a section, such as the name of a group of options.
	 *
	 * @param string $text The heading.
	 * @return void
	 */
	public static function subheading( string $text ): void {
		self::out( '<p class="wc-doc-subheading">' . self::text( $text ) . '</p>' );
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text The text.
	 * @return void
	 */
	public static function para( string $text ): void {
		self::out( '<p>' . self::text( $text ) . '</p>' );
	}

	/**
	 * A list of facts.
	 *
	 * @param array<int, string> $items Each item's text.
	 * @return void
	 */
	public static function items( array $items ): void {
		self::out( '<ul class="wc-doc-list">' . self::lis( $items ) . '</ul>' );
	}

	/**
	 * Numbered steps.
	 *
	 * @param array<int, string> $steps Each step's text.
	 * @return void
	 */
	public static function steps( array $steps ): void {
		self::out( '<ol class="wc-doc-steps">' . self::lis( $steps ) . '</ol>' );
	}

	/**
	 * Options: each field or choice as the screen names it, then what it does.
	 *
	 * @param array<string, string> $options Label => what it does.
	 * @return void
	 */
	public static function options( array $options ): void {
		$html = '<dl class="wc-doc-options">';
		foreach ( $options as $label => $text ) {
			$html .= '<dt>' . esc_html( (string) $label ) . '</dt><dd>' . self::text( $text ) . '</dd>';
		}
		self::out( $html . '</dl>' );
	}

	/**
	 * A table, for choices compared side by side.
	 *
	 * @param array<int, string>             $head The column headings.
	 * @param array<int, array<int, string>> $rows The rows, one text per column.
	 * @return void
	 */
	public static function table( array $head, array $rows ): void {
		$html = '<div class="wc-doc-table-wrap"><table class="wc-doc-table"><thead><tr>';
		foreach ( $head as $cell ) {
			$html .= '<th scope="col">' . esc_html( $cell ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr>';
			foreach ( $row as $cell ) {
				$html .= '<td>' . self::text( $cell ) . '</td>';
			}
			$html .= '</tr>';
		}
		self::out( $html . '</tbody></table></div>' );
	}

	/**
	 * A note: a tip, or a caution about something that is easy to miss.
	 *
	 * @param string $text The note.
	 * @param string $kind 'tip' or 'caution'.
	 * @return void
	 */
	public static function note( string $text, string $kind = 'caution' ): void {
		$tip = 'tip' === $kind;
		self::out( '<div class="wc-doc-note ' . ( $tip ? 'is-tip' : 'is-caution' ) . '">' . Icons::svg( $tip ? 'bulb' : 'warning' ) . '<p>' . self::text( $text ) . '</p></div>' );
	}

	/**
	 * The id a section's heading carries. It never starts with
	 * `waitcast-doc-`, which the search reads as a whole topic.
	 *
	 * @param string $topic The topic's id.
	 * @param string $id    The section's id.
	 * @return string The id.
	 */
	public static function anchor( string $topic, string $id ): string {
		return 'wc-doc-' . sanitize_key( $topic ) . '-' . sanitize_key( $id );
	}

	/**
	 * List items.
	 *
	 * @param array<int, string> $items Each item's text.
	 * @return string The items.
	 */
	private static function lis( array $items ): string {
		$html = '';
		foreach ( $items as $item ) {
			$html .= '<li>' . self::text( $item ) . '</li>';
		}
		return $html;
	}

	/**
	 * Print markup built here.
	 *
	 * @param string $html Markup whose every value was escaped where it was built.
	 * @return void
	 */
	private static function out( string $html ): void {
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value was escaped as the markup was built; icons come from the registry.
	}
}
