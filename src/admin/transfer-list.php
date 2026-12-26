<?php
/**
 * The two-column picker of the admin screens.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Icons;
use WaitCast\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints a transfer list (#621): the items not chosen on the left, the
 * chosen ones on the right, a filter over each column and four buttons
 * between them. A copy of Free Form Certificate's audience picker under this
 * plugin's prefix, because WaitCast never requires that plugin.
 *
 * Every item carries its own hidden input, disabled while it sits on the
 * left, so the form posts exactly the chosen ids with or without
 * `admin-transfer.js`: the script only moves items and switches their input.
 * A fixed item is chosen and stays chosen, and posts nothing, because what
 * makes it fixed (a manager serving every queue) is decided elsewhere.
 *
 * An item may carry badges, each optionally shown on one side only
 * (`only` = `available` or `selected`), so a badge that describes where the
 * item stands follows it when it moves, with no script.
 *
 * @phpstan-type Badge array{text: string, only?: 'available'|'selected'}
 * @phpstan-type Item array{id: int, name: string, badges?: list<Badge>, fixed?: bool}
 */
final class TransferList {

	/**
	 * The script's handle.
	 */
	public const SCRIPT = 'waitcast-admin-transfer';

	/**
	 * Enqueue the script on a screen that prints a transfer list: the
	 * location's tabs and an issuer's configuration (#799).
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::SCRIPT, Plugin::asset( 'js/admin-transfer.js' ), array(), Plugin::assetVersion( 'js/admin-transfer.js' ), true );
	}


	/**
	 * The markup of a transfer list.
	 *
	 * `$args` holds `name`, the posted field (as `operators[]`); `label`, what
	 * the list chooses; `available` and `selected`, the column headings;
	 * `items`, in display order; and `chosen`, the ids on the right, fixed
	 * items aside.
	 *
	 * @param array{name: string, label: string, available: string, selected: string, items: list<Item>, chosen: list<int>} $args The list.
	 * @return string Safe HTML.
	 */
	public static function html( array $args ): string {
		$left  = array();
		$right = array();
		foreach ( $args['items'] as $order => $item ) {
			$fixed = ! empty( $item['fixed'] );
			if ( $fixed || in_array( $item['id'], $args['chosen'], true ) ) {
				$right[] = self::item( $item, $order, $args['name'], true );
			} else {
				$left[] = self::item( $item, $order, $args['name'], false );
			}
		}
		$buttons = array(
			'add'        => array( 'chevron-right', __( 'Add the highlighted', 'waitcast' ) ),
			'add-all'    => array( 'chevrons-right', __( 'Add all', 'waitcast' ) ),
			'remove'     => array( 'chevron-left', __( 'Remove the highlighted', 'waitcast' ) ),
			'remove-all' => array( 'chevrons-left', __( 'Remove all', 'waitcast' ) ),
		);
		$actions = '';
		foreach ( $buttons as $action => $button ) {
			$actions .= sprintf(
				'<button type="button" class="wc-btn wc-btn-neutral wc-btn-icon" data-wc-transfer-action="%1$s" title="%2$s">%3$s<span class="screen-reader-text">%4$s</span></button>',
				esc_attr( $action ),
				esc_attr( $button[1] ),
				Icons::svg( $button[0] ),
				esc_html( $button[1] )
			);
		}
		return sprintf(
			'<div class="wc-transfer" data-wc-transfer role="group" aria-label="%1$s">%2$s<div class="wc-transfer-actions">%3$s</div>%4$s</div>',
			esc_attr( $args['label'] ),
			self::column( 'available', $args['available'], $left ),
			$actions,
			self::column( 'selected', $args['selected'], $right )
		);
	}

	/**
	 * One column: its heading and count, its filter and its items.
	 *
	 * @param string   $side    `available` or `selected`.
	 * @param string   $heading The heading.
	 * @param string[] $items   The items' markup.
	 * @return string Safe HTML.
	 */
	private static function column( string $side, string $heading, array $items ): string {
		return sprintf(
			'<div class="wc-transfer-col" data-wc-transfer-side="%1$s"><div class="wc-transfer-head"><span>%2$s</span><span class="wc-transfer-count" data-wc-transfer-count>%3$d</span></div><input type="search" class="wc-transfer-filter" data-wc-transfer-filter placeholder="%4$s" aria-label="%5$s"><ul class="wc-transfer-items" role="listbox" aria-multiselectable="true" aria-label="%2$s">%6$s</ul></div>',
			esc_attr( $side ),
			esc_html( $heading ),
			count( $items ),
			esc_attr__( 'Filter…', 'waitcast' ),
			/* translators: %s: a column's heading, as "Available". */
			esc_attr( sprintf( __( 'Filter %s', 'waitcast' ), $heading ) ),
			implode( '', $items )
		);
	}

	/**
	 * One item.
	 *
	 * @param array{id: int, name: string, badges?: list<array{text: string, only?: string}>, fixed?: bool} $item   The item.
	 * @param int                                                                                           $order  Its place in the list.
	 * @param string                                                                                        $name   The posted field.
	 * @param bool                                                                                          $chosen Whether it starts on the right.
	 * @return string Safe HTML.
	 */
	private static function item( array $item, int $order, string $name, bool $chosen ): string {
		$fixed  = ! empty( $item['fixed'] );
		$badges = '';
		foreach ( $item['badges'] ?? array() as $badge ) {
			$only    = $badge['only'] ?? '';
			$badges .= sprintf(
				'<span class="wc-transfer-badge"%1$s>%2$s</span>',
				in_array( $only, array( 'available', 'selected' ), true ) ? ' data-wc-transfer-only="' . esc_attr( $only ) . '"' : '',
				esc_html( $badge['text'] )
			);
		}
		$input = $fixed ? '' : sprintf(
			'<input type="hidden" name="%1$s" value="%2$d"%3$s>',
			esc_attr( $name ),
			$item['id'],
			$chosen ? '' : ' disabled'
		);
		return sprintf(
			'<li class="wc-transfer-item%1$s" role="option" aria-selected="false"%2$s data-wc-transfer-item="%3$d" data-wc-transfer-order="%4$d" data-wc-transfer-search="%5$s">%6$s<span class="wc-transfer-name">%7$s</span>%8$s%9$s</li>',
			$fixed ? ' is-fixed' : '',
			$fixed ? ' aria-disabled="true"' : ' tabindex="0"',
			$item['id'],
			$order,
			esc_attr( mb_strtolower( $item['name'] ) ),
			$fixed ? Icons::svg( 'lock' ) : '',
			esc_html( $item['name'] ),
			$badges,
			$input
		);
	}
}
