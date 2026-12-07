<?php
/**
 * The issuer app's screens, inside the device page's app part.
 *
 * Printed by templates/device.php for every device; `assets/js/issuer.js`
 * shows it when the paired device is an issuer and fills what changes.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section class="wc-issuer" data-wc-issuer="root" hidden>
	<header class="wc-issuer-bar">
		<button type="button" class="wc-btn wc-btn-neutral wc-issuer-back" data-wc-issuer="back" hidden>
			<?php echo Icons::svg( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Back', 'waitcast' ); ?></span>
		</button>
		<span class="wc-issuer-logo" data-wc-issuer="logo" hidden></span>
		<span class="wc-issuer-location" data-wc-issuer="location"></span>
		<span class="wc-issuer-chip" data-wc-issuer="chip" hidden></span>
		<span class="wc-issuer-step wc-muted" data-wc-issuer="step"></span>
		<span class="wc-issuer-clock" data-wc-issuer="clock"></span>
	</header>
	<p class="wc-issuer-error wc-issuer-flow-error" data-wc-issuer="flow-error" role="alert"></p>

	<div class="wc-issuer-screen" data-wc-screen="type">
		<h1><?php esc_html_e( 'How will you be served?', 'waitcast' ); ?></h1>
		<div class="wc-issuer-types">
			<button type="button" class="wc-issuer-type" data-wc-type="general">
				<?php echo Icons::svg( 'user', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'General service', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'For everyone.', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-issuer-type is-priority" data-wc-type="priority">
				<?php echo Icons::svg( 'priority', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Priority service', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'People aged 60 or over, people with a disability or with autism spectrum disorder, pregnant and breastfeeding people, people with a child in their arms and people with obesity.', 'waitcast' ); ?></span>
			</button>
		</div>
		<div class="wc-issuer-booking-card" data-wc-issuer="booking-card" hidden>
			<?php echo Icons::svg( 'qr', 'wc-issuer-booking-card-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div class="wc-issuer-booking-card-text">
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Have a booking?', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Show the QR code of your booking. Your details come filled in.', 'waitcast' ); ?></span>
			</div>
			<button type="button" class="wc-btn wc-btn-neutral wc-issuer-booking-start" data-wc-issuer="booking-start">
				<?php echo Icons::svg( 'scan' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Read the QR code', 'waitcast' ); ?></span>
			</button>
		</div>
	</div>

	<div class="wc-issuer-screen wc-issuer-booking" data-wc-screen="booking" hidden>
		<?php echo Icons::svg( 'qr', 'wc-issuer-booking-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<h1><?php esc_html_e( 'Show your booking', 'waitcast' ); ?></h1>
		<p class="wc-muted"><?php esc_html_e( 'Hold the QR code on your booking to the reader.', 'waitcast' ); ?></p>
		<form class="wc-issuer-booking-form" data-wc-issuer="booking-form" novalidate>
			<label class="screen-reader-text" for="wc-issuer-booking-code"><?php esc_html_e( 'Booking code', 'waitcast' ); ?></label>
			<input id="wc-issuer-booking-code" class="wc-issuer-booking-code" data-wc-issuer="booking-code" type="text" inputmode="none" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="500">
		</form>
		<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="camera" hidden>
			<?php echo Icons::svg( 'scan' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Use the camera', 'waitcast' ); ?></span>
		</button>
		<p class="wc-issuer-error" data-wc-issuer="booking-error" role="alert"></p>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="service" hidden>
		<h1><?php esc_html_e( 'Which service do you need?', 'waitcast' ); ?></h1>
		<div class="wc-issuer-services" data-wc-issuer="services"></div>
		<template data-wc-issuer="service-template">
			<button type="button" class="wc-issuer-service"><span class="wc-issuer-service-name" data-wc-field="name"></span><span class="wc-issuer-service-wait wc-muted" data-wc-field="wait"><?php echo Icons::svg( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span data-wc-field="wait-text"></span></span></button>
		</template>
		<p class="wc-muted wc-issuer-note"><?php esc_html_e( 'Waits are estimates: the service may move faster or slower.', 'waitcast' ); ?></p>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="name" hidden>
		<form class="wc-issuer-name" data-wc-issuer="name-form" novalidate>
			<label for="wc-issuer-name"><?php esc_html_e( 'Type your full name', 'waitcast' ); ?></label>
			<div class="wc-issuer-name-row">
				<input id="wc-issuer-name" class="wc-issuer-name-input" data-wc-issuer="name" type="text" inputmode="none" autocomplete="off" autocapitalize="words" spellcheck="false" maxlength="100">
				<button type="submit" class="wc-btn wc-btn-primary" data-wc-issuer="issue">
					<span><?php esc_html_e( 'Issue ticket', 'waitcast' ); ?></span>
					<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
			</div>
			<p class="wc-issuer-error" data-wc-issuer="name-error" role="alert"></p>
			<p class="wc-muted wc-issuer-privacy">
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Your name is used only for your service and is deleted after 30 days. On the panel it appears abbreviated (e.g. Maria S. O.), and only if the panels here show names.', 'waitcast' ); ?></span>
			</p>
			<div class="wc-keyboard" data-wc-issuer="name-keys"></div>
			<div class="wc-keyboard-row">
				<button type="button" class="wc-key wc-key-wide" data-wc-key="space"><?php esc_html_e( 'Space', 'waitcast' ); ?></button>
				<button type="button" class="wc-key wc-key-action" data-wc-key="backspace">
					<?php echo Icons::svg( 'backspace' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
				</button>
				<button type="button" class="wc-key wc-key-action" data-wc-key="clear">
					<?php echo Icons::svg( 'eraser' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Clear', 'waitcast' ); ?></span>
				</button>
			</div>
		</form>
	</div>

	<div class="wc-issuer-screen wc-issuer-issued" data-wc-screen="issued" hidden>
		<p class="wc-issuer-issued-head">
			<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Ticket issued', 'waitcast' ); ?></span>
		</p>
		<div class="wc-issuer-ticket" role="status">
			<span class="wc-issuer-ticket-label"><?php esc_html_e( 'Your ticket', 'waitcast' ); ?></span>
			<span class="wc-issuer-code" data-wc-issuer="code"></span>
			<span class="wc-issuer-ticket-service" data-wc-issuer="ticket-service"></span>
			<span class="wc-issuer-ahead" data-wc-issuer="ahead"></span>
			<span class="wc-issuer-ticket-note"><?php esc_html_e( 'The service may move faster or slower. Watch the panel and listen for the call.', 'waitcast' ); ?></span>
		</div>
		<figure class="wc-issuer-follow" data-wc-issuer="follow" hidden>
			<div class="wc-issuer-follow-code" data-wc-issuer="follow-code"></div>
			<figcaption>
				<strong><?php esc_html_e( 'Follow on your phone', 'waitcast' ); ?></strong>
				<span><?php esc_html_e( 'Point the camera. The link shows your place and the estimated wait, and is valid today only.', 'waitcast' ); ?></span>
			</figcaption>
		</figure>
		<div class="wc-issuer-issued-foot">
			<span class="wc-muted" data-wc-issuer="countdown"></span>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="done"><?php esc_html_e( 'Done', 'waitcast' ); ?></button>
		</div>
	</div>

	<div class="wc-issuer-screen wc-issuer-closed" data-wc-screen="closed" hidden>
		<?php echo Icons::svg( 'clock', 'wc-issuer-closed-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<h1><?php esc_html_e( 'Ticket issuing is closed', 'waitcast' ); ?></h1>
		<p class="wc-muted" data-wc-issuer="closed-text"></p>
	</div>
</section>
