<?php
/**
 * The call: the ticket called last, its desk, where its queue is on a
 * panel of several queues (#589), its kind and service and,
 * where the panel allows it, the abbreviated name. Layout B shows the
 * return bar while a call holds the content's area. While no desk serves
 * a ticket there is no call, and the place asks people to wait, or to
 * take a ticket when none waits (#144), or says the service is closed
 * when none waits outside the location's hours (#184). A new-ticket alert
 * (#546) takes the call's place with its text and no ticket. A part the
 * layouts include.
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
	<span class="wc-priority-badge" data-waitcast-if="priority" data-waitcast-tier role="img" aria-label="<?php echo esc_attr_x( 'Priority', "a ticket's kind on a panel", 'waitcast' ); ?>">
		<span data-waitcast-unless="mark"><?php echo WaitCast\Icons::svg( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></span>
		<span class="wc-priority-text" data-waitcast-if="mark">{{mark}}</span>
	</span>
	<span class="wc-panel-ticket" data-waitcast-if="ticket">{{ticket}}</span>
	<span class="wc-panel-name" data-waitcast-if="name">{{name}}</span>
	<span class="wc-panel-counter" data-waitcast-if="counter">{{counter}}</span>
	<span class="wc-panel-place" data-waitcast-if="place"><?php echo WaitCast\Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span>{{place}}</span></span>
	<span class="wc-panel-service" data-waitcast-if="kind">{{kind}}<span data-waitcast-if="service"> · {{service}}</span></span>
	<span class="wc-panel-return" data-waitcast-if="ticket">
		<span><?php esc_html_e( 'Back to the content in a moment', 'waitcast' ); ?></span>
		<span class="wc-panel-return-track" aria-hidden="true"><span class="wc-panel-return-bar"></span></span>
	</span>
	<span class="wc-panel-idle" data-waitcast-unless="ticket">
		<span class="wc-panel-idle-state" data-waitcast-if="wake">
			<?php echo WaitCast\Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-panel-idle-title"><?php echo esc_html_x( 'Attention', 'the title of the new-ticket alert on a panel', 'waitcast' ); ?></span>
			<span class="wc-panel-idle-text">{{wake}}</span>
		</span>
		<span class="wc-panel-idle-state" data-waitcast-if="resting">
			<?php echo WaitCast\Icons::svg( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-panel-idle-title"><?php esc_html_e( 'Wait for your call', 'waitcast' ); ?></span>
		</span>
		<span class="wc-panel-idle-state" data-waitcast-if="queued">
			<?php echo WaitCast\Icons::svg( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-panel-idle-title"><?php esc_html_e( 'Please wait to be called', 'waitcast' ); ?></span>
			<?php // How many wait, the one count the panel shows (#1030); the script sets one of the two. ?>
			<span class="wc-panel-idle-count" data-waitcast-if="queued_one">
				<?php echo WaitCast\Icons::svg( 'users' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					/* translators: %s: how many tickets wait, as a token the panel fills; this form is for one. */
					echo esc_html( sprintf( _n( '%s person waiting', '%s people waiting', 1, 'waitcast' ), '{{queued_one}}' ) );
					?>
				</span>
			</span>
			<span class="wc-panel-idle-count" data-waitcast-if="queued_many">
				<?php echo WaitCast\Icons::svg( 'users' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					/* translators: %s: how many tickets wait, as a token the panel fills; this form is for more than one. */
					echo esc_html( sprintf( _n( '%s person waiting', '%s people waiting', 2, 'waitcast' ), '{{queued_many}}' ) );
					?>
				</span>
			</span>
		</span>
		<span class="wc-panel-idle-state" data-waitcast-if="closed">
			<?php echo WaitCast\Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-panel-idle-title"><?php esc_html_e( 'Service closed', 'waitcast' ); ?></span>
			<span class="wc-panel-idle-text" data-waitcast-if="opens">
				<?php
				/* translators: {{opens}} stays as it is: the panel puts when the location opens again there, such as "tomorrow at 08:00". */
				esc_html_e( 'Reopens {{opens}}', 'waitcast' );
				?>
			</span>
		</span>
		<span class="wc-panel-idle-state" data-waitcast-if="open">
			<?php echo WaitCast\Icons::svg( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<?php // The panel's own texts (#560) take the place of these when set. ?>
			<span class="wc-panel-idle-title" data-waitcast-unless="idle_title"><?php esc_html_e( 'Take a ticket', 'waitcast' ); ?></span>
			<span class="wc-panel-idle-title" data-waitcast-if="idle_title">{{idle_title}}</span>
			<span class="wc-panel-idle-text" data-waitcast-unless="idle_text"><?php esc_html_e( 'at the issuer nearby to be served', 'waitcast' ); ?></span>
			<span class="wc-panel-idle-text" data-waitcast-if="idle_text">{{idle_text}}</span>
		</span>
	</span>
</section>
