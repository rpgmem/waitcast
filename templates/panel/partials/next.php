<?php
/**
 * The next tickets, as many as fit, and an ellipsis when more wait (#1030):
 * how many wait in all is the call block's, between calls. A part the
 * layouts include; the item marked data-waitcast-item is repeated once per
 * ticket.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-panel-next" data-waitcast-panel="next">
	<span class="wc-panel-label"><?php echo esc_html_x( 'Next', 'the next tickets on a panel', 'waitcast' ); ?></span>
	<ol class="wc-panel-next-list" data-waitcast-list>
		<li class="wc-panel-next-item" data-waitcast-item>
			<span class="wc-panel-next-ticket"><span class="wc-priority-mark" data-waitcast-if="priority" data-waitcast-tier role="img" aria-label="<?php echo esc_attr_x( 'Priority', "a ticket's kind on a panel", 'waitcast' ); ?>"><span data-waitcast-unless="mark"><?php echo WaitCast\Icons::svg( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span><span class="wc-priority-text" data-waitcast-if="mark">{{mark}}</span></span>{{ticket}}</span>
			<span class="wc-panel-next-service">{{service}}</span>
		</li>
	</ol>
	<?php // What waits past the list, by the board's count or past the space the layout gives it (#1030). ?>
	<span class="wc-panel-more" data-waitcast-panel="more" aria-hidden="true">&hellip;</span>
</section>
