<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Queue\CallOrder;

/**
 * Change one block of the general call order (#365) from a test.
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
		foreach ( $order as $i => $block ) {
			if ( $id === $block['id'] ) {
				$order[ $i ] = $settings + $block;
			}
		}
		CallOrder::saveGeneral( $order );
	}

	/**
	 * Save the general order with the blocks in this order, each with its
	 * settings merged into the defaults; a block left out is disabled.
	 *
	 * @param array<string, array<string, mixed>> $blocks Block id => settings.
	 */
	private function order( array $blocks ): void {
		$defaults = array();
		foreach ( CallOrder::defaults() as $block ) {
			$defaults[ $block['id'] ] = $block;
		}
		$order = array();
		foreach ( $blocks as $id => $settings ) {
			$order[] = array( 'enabled' => true ) + $settings + $defaults[ $id ];
		}
		foreach ( $defaults as $id => $block ) {
			if ( ! isset( $blocks[ $id ] ) ) {
				$order[] = array( 'enabled' => false ) + $block;
			}
		}
		CallOrder::saveGeneral( $order );
	}
}
