<?php
/**
 * The next tickets, how many more wait and how many wait in all, general
 * and priority apart. A part the layouts include; the item marked
 * data-waitcast-item is repeated once per ticket.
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
	<span class="wc-panel-more" data-waitcast-panel="more">
		<?php
		/* translators: %s: how many more tickets wait, as a token the panel fills. */
		echo esc_html( sprintf( __( '+%s waiting', 'waitcast' ), '{{more}}' ) );
		?>
	</span>
	<span class="wc-panel-count" data-waitcast-if="waiting">
		<?php
		/* translators: 1: how many general tickets wait, 2: how many priority ones, both as tokens the panel fills. */
		echo esc_html( sprintf( __( 'Waiting: %1$s general · %2$s priority', 'waitcast' ), '{{general}}', '{{priority}}' ) );
		?>
	</span>
</section>
