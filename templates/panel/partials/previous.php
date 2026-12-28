<?php
/**
 * The ticket called before the call, or the call itself once its block
 * rests (#239). A part the layouts include. The check marks the label, so
 * the code alone takes its box and shrinks to fit it (#1030); the code's
 * kind shows on the call and among the next tickets, not here.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-panel-previous" data-waitcast-panel="previous">
	<span class="wc-panel-label" data-waitcast-unless="last"><?php echo WaitCast\Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span><?php esc_html_e( 'Previous', 'waitcast' ); ?></span></span>
	<span class="wc-panel-label" data-waitcast-if="last"><?php echo WaitCast\Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span><?php esc_html_e( 'Last call', 'waitcast' ); ?></span></span>
	<span class="wc-panel-previous-ticket">{{ticket}}</span>
	<span class="wc-panel-counter" data-waitcast-if="counter">{{counter}}</span>
</section>
