<?php
/**
 * The ticket called before the call, or the call itself once its block
 * rests (#239). A part the layouts include.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-panel-previous" data-waitcast-panel="previous">
	<span class="wc-panel-label" data-waitcast-unless="last"><?php esc_html_e( 'Previous', 'waitcast' ); ?></span>
	<span class="wc-panel-label" data-waitcast-if="last"><?php esc_html_e( 'Last call', 'waitcast' ); ?></span>
	<span class="wc-panel-previous-ticket">
		<?php echo WaitCast\Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span>{{ticket}}</span>
		<span class="wc-priority-mark" data-waitcast-if="priority" data-waitcast-tier role="img" aria-label="<?php echo esc_attr_x( 'Priority', "a ticket's kind on a panel", 'waitcast' ); ?>"><span data-waitcast-unless="mark"><?php echo WaitCast\Icons::svg( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span><span class="wc-priority-text" data-waitcast-if="mark">{{mark}}</span></span>
	</span>
	<span class="wc-panel-counter" data-waitcast-if="counter">{{counter}}</span>
</section>
