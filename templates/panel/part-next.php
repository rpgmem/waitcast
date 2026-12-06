<?php
/**
 * The next tickets and how many more wait. A part the layouts include; the
 * item marked data-waitcast-item is repeated once per ticket.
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
			<span class="wc-panel-next-ticket">{{ticket}}</span>
			<span class="wc-panel-next-service">{{service}}</span>
		</li>
	</ol>
	<span class="wc-panel-more" data-waitcast-panel="more">
		<?php
		/* translators: %s: how many more tickets wait, as a token the panel fills. */
		echo esc_html( sprintf( __( '+%s waiting', 'waitcast' ), '{{more}}' ) );
		?>
	</span>
</section>
