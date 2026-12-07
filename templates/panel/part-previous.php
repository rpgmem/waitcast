<?php
/**
 * The ticket called before the call. A part the layouts include.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-panel-previous" data-waitcast-panel="previous">
	<span class="wc-panel-label"><?php esc_html_e( 'Previous', 'waitcast' ); ?></span>
	<span class="wc-panel-previous-ticket">
		<?php echo WaitCast\Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span>{{ticket}}</span>
	</span>
	<span class="wc-panel-counter" data-waitcast-if="counter">{{counter}}</span>
</section>
