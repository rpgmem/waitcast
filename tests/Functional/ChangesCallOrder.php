<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\CallOrder;

/**
 * Change the general call order (#365) from a test.
 */
trait ChangesCallOrder {

	/**
	 * Merge settings into a block of the general order and save it.
	 *
	 * @param string               $id       The block's id.
	 * @param array<string, mixed> $settings The settings to change.
	 */
	private function block( string $id, array $settings ): void {
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( $id === $block['id'] ) {
				$order['blocks'][ $i ] = $settings + $block;
			}
		}
		CallOrder::saveGeneral( $order );
	}

	/**
	 * Set the general order's priority rule.
	 *
	 * @param string $priority `always` or `ratio`.
	 * @param int    $ratio    General calls between two priority ones.
	 */
	private function rule( string $priority, int $ratio = CallOrder::RATIO_DEFAULT ): void {
		$order             = CallOrder::general();
		$order['priority'] = $priority;
		$order['ratio']    = $ratio;
		CallOrder::saveGeneral( $order );
	}

	/**
	 * Save the general order's blocks in this order, each with its settings
	 * merged into the defaults; a block left out is disabled. The rule is
	 * kept.
	 *
	 * @param array<string, array<string, mixed>> $blocks Block id => settings.
	 */
	private function order( array $blocks ): void {
		$defaults = array();
		foreach ( CallOrder::defaults()['blocks'] as $block ) {
			$defaults[ $block['id'] ] = $block;
		}
		$list = array();
		foreach ( $blocks as $id => $settings ) {
			$list[] = array( 'enabled' => true ) + $settings + $defaults[ $id ];
		}
		foreach ( $defaults as $id => $block ) {
			if ( ! isset( $blocks[ $id ] ) ) {
				$list[] = array( 'enabled' => false ) + $block;
			}
		}
		$order           = CallOrder::general();
		$order['blocks'] = $list;
		CallOrder::saveGeneral( $order );
	}
}
