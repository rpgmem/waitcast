<?php
/**
 * The call: the ticket called last, its desk, its kind and service and,
 * where the panel allows it, the abbreviated name. Layout B shows the
 * return bar while a call holds the content's area. A part the layouts
 * include.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-panel-call" data-waitcast-panel="call" aria-live="polite">
	<span class="wc-panel-label" data-waitcast-if="ticket"><?php esc_html_e( 'Now calling', 'waitcast' ); ?></span>
	<span class="wc-panel-ticket" data-waitcast-if="ticket">{{ticket}}</span>
	<span class="wc-panel-name" data-waitcast-if="name">{{name}}</span>
	<span class="wc-panel-counter" data-waitcast-if="counter">{{counter}}</span>
	<span class="wc-panel-service" data-waitcast-if="kind">{{kind}}<span data-waitcast-if="service"> · {{service}}</span></span>
	<span class="wc-panel-return" data-waitcast-if="ticket">
		<span><?php esc_html_e( 'Back to the content in a moment', 'waitcast' ); ?></span>
		<span class="wc-panel-return-track" aria-hidden="true"><span class="wc-panel-return-bar"></span></span>
	</span>
	<span class="wc-panel-waiting" data-waitcast-unless="ticket"><?php esc_html_e( 'Waiting for the first call', 'waitcast' ); ?></span>
</section>
