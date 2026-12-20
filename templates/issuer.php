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
use WaitCast\Queue\PriorityTiers;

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

	<?php // The first screen until the location's state is in (#399): the queues and the closed screen are chosen from it, so neither shows before. ?>
	<div class="wc-issuer-screen wc-issuer-loading" data-wc-screen="loading" role="status">
		<p class="wc-muted"><?php esc_html_e( 'Loading', 'waitcast' ); ?></p>
	</div>

	<?php // The start where the location groups its services by sector (#585); the bookings' card moves here then. ?>
	<div class="wc-issuer-screen" data-wc-screen="sector" hidden>
		<h1 data-wc-issuer="sector-title"><?php esc_html_e( 'Which queue will serve you?', 'waitcast' ); ?></h1>
		<div class="wc-issuer-services wc-issuer-sectors" data-wc-issuer="sectors"></div>
		<template data-wc-issuer="sector-template">
			<button type="button" class="wc-issuer-service wc-issuer-sector"><span class="wc-issuer-service-name" data-wc-field="name"></span><span class="wc-issuer-sector-place wc-muted" data-wc-field="place"></span><span class="wc-issuer-sector-note wc-muted" data-wc-field="note"></span></button>
		</template>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="type" hidden>
		<h1 data-wc-issuer="type-title"><?php esc_html_e( 'How will you be served?', 'waitcast' ); ?></h1>
		<h1 data-wc-issuer="book-title" hidden><?php esc_html_e( 'Book a service', 'waitcast' ); ?></h1>
		<h1 data-wc-issuer="entry-title" hidden><?php esc_html_e( 'Register your entry', 'waitcast' ); ?></h1>
		<div class="wc-issuer-booking-card" data-wc-issuer="access-card" hidden>
			<?php echo Icons::svg( 'id-card', 'wc-issuer-booking-card-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<div class="wc-issuer-booking-card-text">
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Going in?', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Type your name and what this entrance asks for. It takes a minute.', 'waitcast' ); ?></span>
			</div>
			<button type="button" class="wc-btn wc-btn-primary wc-issuer-booking-start" data-wc-issuer="access-start">
				<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Start', 'waitcast' ); ?></span>
			</button>
		</div>
		<div class="wc-issuer-types" data-wc-issuer="types">
			<button type="button" class="wc-issuer-type" data-wc-type="general">
				<?php echo Icons::svg( 'user', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'General service', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'For everyone.', 'waitcast' ); ?></span>
			</button>
			<?php // One card per priority level, in calling order (#503), drawn by the script from the issuer's state: the level's colour, name and text, and the icons of the groups it serves. ?>
			<div class="wc-issuer-tiers" data-wc-issuer="tiers"></div>
			<template data-wc-issuer="tier-template">
				<button type="button" class="wc-issuer-type is-priority" data-wc-type="priority">
					<span class="wc-issuer-type-icons">
						<?php
						foreach ( PriorityTiers::GROUPS as $waitcast_group => $waitcast_icon ) {
							printf( '<span class="wc-issuer-group" data-wc-group="%s">', esc_attr( $waitcast_group ) );
							echo Icons::svg( $waitcast_icon, 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry.
							if ( 'elderly-80' === $waitcast_group ) {
								// The same drawing as 60 or over, with its age on a seal.
								echo '<span class="wc-issuer-group-age">80+</span>';
							}
							echo '</span>';
						}
						?>
					</span>
					<span class="wc-issuer-type-name" data-wc-field="name"></span>
					<span class="wc-issuer-type-note" data-wc-field="text"></span>
				</button>
			</template>
		</div>
		<?php // One card for bookings (#430): with both a booking's QR and booking another day it opens a screen that chooses; with one, it goes straight there and wears its name. ?>
		<button type="button" class="wc-issuer-type wc-issuer-schedule-card" data-wc-issuer="schedule-card" hidden>
			<?php echo Icons::svg( 'event', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-issuer-schedule-card-text" data-wc-issuer="schedule-both">
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Booking', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Have a booking, or want to book another day?', 'waitcast' ); ?></span>
			</span>
			<span class="wc-issuer-schedule-card-text" data-wc-issuer="schedule-qr" hidden>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Have a booking?', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Show the QR code of your booking. Your details come filled in.', 'waitcast' ); ?></span>
			</span>
			<span class="wc-issuer-schedule-card-text" data-wc-issuer="schedule-book" hidden>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Book another day', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Choose a day and a time from tomorrow on. You receive the booking by e-mail.', 'waitcast' ); ?></span>
			</span>
			<?php echo Icons::svg( 'chevron-right', 'wc-issuer-schedule-card-go' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		</button>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="schedule" hidden>
		<h1><?php esc_html_e( 'Booking', 'waitcast' ); ?></h1>
		<div class="wc-issuer-types wc-issuer-schedule">
			<button type="button" class="wc-issuer-type" data-wc-issuer="booking-start">
				<?php echo Icons::svg( 'qr', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'I have a booking', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Show the QR code of your booking. Your details come filled in.', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-issuer-type" data-wc-issuer="book-start">
				<?php echo Icons::svg( 'event', 'wc-issuer-type-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span class="wc-issuer-type-name"><?php esc_html_e( 'Book another day', 'waitcast' ); ?></span>
				<span class="wc-issuer-type-note"><?php esc_html_e( 'Choose a day and a time from tomorrow on. You receive the booking by e-mail.', 'waitcast' ); ?></span>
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
		<p class="wc-muted wc-issuer-note" data-wc-issuer="wait-note"><?php esc_html_e( 'Waits are estimates: the service may move faster or slower.', 'waitcast' ); ?></p>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="name" hidden>
		<form class="wc-issuer-name" data-wc-issuer="name-form" novalidate>
			<h1 class="wc-issuer-prompt"><label for="wc-issuer-name"><?php esc_html_e( 'Type your full name', 'waitcast' ); ?></label></h1>
			<div class="wc-issuer-name-row">
				<input id="wc-issuer-name" class="wc-issuer-name-input" data-wc-issuer="name" type="text" inputmode="none" autocomplete="off" autocapitalize="words" spellcheck="false" maxlength="100">
				<button type="submit" class="wc-btn wc-btn-primary" data-wc-issuer="issue">
					<span data-wc-issuer="issue-label"><?php esc_html_e( 'Issue ticket', 'waitcast' ); ?></span>
					<span data-wc-issuer="next-label" hidden><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
					<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
			</div>
			<p class="wc-issuer-error" data-wc-issuer="name-error" role="alert"></p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="name-privacy">
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Your name is used only for your service and is deleted after 30 days. On the panel it appears abbreviated (e.g. Maria S. O.), and only if the panels here show names.', 'waitcast' ); ?></span>
			</p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="name-access" hidden>
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Your name is recorded with your entry. You see why before you confirm.', 'waitcast' ); ?></span>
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
		<h1 class="wc-issuer-issued-head">
			<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Ticket issued', 'waitcast' ); ?></span>
		</h1>
		<div class="wc-issuer-ticket" data-wc-issuer="ticket" role="status">
			<span class="wc-priority-badge" data-wc-issuer="priority-badge" hidden>
				<?php echo Icons::svg( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span data-wc-issuer="priority-level"><?php echo esc_html_x( 'Priority', "a ticket's kind on a panel", 'waitcast' ); ?></span>
			</span>
			<span class="wc-issuer-ticket-label"><?php esc_html_e( 'Your ticket', 'waitcast' ); ?></span>
			<span class="wc-issuer-code" data-wc-issuer="code"></span>
			<span class="wc-issuer-sector" data-wc-issuer="sector" hidden></span>
			<span class="wc-issuer-place" data-wc-issuer="place-line" hidden>
				<?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span data-wc-issuer="place"></span>
			</span>
			<span class="wc-issuer-ticket-service" data-wc-issuer="ticket-service"></span>
		</div>
		<p class="wc-issuer-ahead" data-wc-issuer="ahead"></p>
		<p class="wc-issuer-ticket-note"><?php esc_html_e( 'The service may move faster or slower. Watch the panel and listen for the call.', 'waitcast' ); ?></p>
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

	<div class="wc-issuer-screen" data-wc-screen="calendar" hidden>
		<h1><?php esc_html_e( 'Which service is the booking for?', 'waitcast' ); ?></h1>
		<div class="wc-issuer-services" data-wc-issuer="calendars"></div>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="day" hidden>
		<h1><?php esc_html_e( 'Choose the day', 'waitcast' ); ?></h1>
		<p class="wc-issuer-error" data-wc-issuer="day-error" role="alert"></p>
		<?php // A month at a time (#439): only a day with a free place is a button, and the arrows reach only months that have one. ?>
		<div class="wc-issuer-month" data-wc-issuer="month" hidden>
			<div class="wc-issuer-month-nav">
				<button type="button" class="wc-issuer-month-step" data-wc-month="-1" aria-label="<?php esc_attr_e( 'Previous month', 'waitcast' ); ?>">
					<?php echo Icons::svg( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
				<strong class="wc-issuer-month-title" data-wc-issuer="month-title" aria-live="polite"></strong>
				<button type="button" class="wc-issuer-month-step" data-wc-month="1" aria-label="<?php esc_attr_e( 'Next month', 'waitcast' ); ?>">
					<?php echo Icons::svg( 'chevron-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
			</div>
			<div class="wc-issuer-month-grid" data-wc-issuer="days"></div>
			<p class="wc-muted wc-issuer-month-legend"><span class="wc-issuer-month-dot" aria-hidden="true"></span><?php esc_html_e( 'Days with a free place', 'waitcast' ); ?><span class="wc-issuer-month-today" aria-hidden="true"></span><?php esc_html_e( 'Today, not booked here', 'waitcast' ); ?></p>
		</div>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="slot" hidden>
		<h1><?php esc_html_e( 'Choose the time', 'waitcast' ); ?></h1>
		<p class="wc-muted" data-wc-issuer="slot-day"></p>
		<p class="wc-issuer-error" data-wc-issuer="slot-error" role="alert"></p>
		<div class="wc-issuer-choices" data-wc-issuer="slots"></div>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="email" hidden>
		<form class="wc-issuer-name" data-wc-issuer="email-form" novalidate>
			<h1 class="wc-issuer-prompt"><label for="wc-issuer-email"><?php esc_html_e( 'Type your e-mail', 'waitcast' ); ?></label></h1>
			<div class="wc-issuer-name-row">
				<input id="wc-issuer-email" class="wc-issuer-name-input" data-wc-issuer="email" type="text" inputmode="none" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="254" readonly>
				<button type="submit" class="wc-btn wc-btn-primary" data-wc-issuer="email-next">
					<span><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
					<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
			</div>
			<p class="wc-issuer-error" data-wc-issuer="email-error" role="alert"></p>
			<p class="wc-muted" data-wc-issuer="email-optional" hidden><?php esc_html_e( 'Optional: leave it empty and touch Next to go on.', 'waitcast' ); ?></p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="email-book">
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'The booking and its QR code are sent to this address.', 'waitcast' ); ?></span>
			</p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="email-access" hidden>
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'It is kept with your entry and is not shown on any screen.', 'waitcast' ); ?></span>
			</p>
			<div class="wc-keyboard" data-wc-issuer="email-keys"></div>
			<div class="wc-keyboard-row">
				<button type="button" class="wc-key" data-wc-key="@">@</button>
				<button type="button" class="wc-key" data-wc-key=".com">.com</button>
				<button type="button" class="wc-key" data-wc-key=".br">.br</button>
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

	<div class="wc-issuer-screen" data-wc-screen="document" hidden>
		<form class="wc-issuer-name wc-issuer-document" data-wc-issuer="document-form" novalidate>
			<h1 class="wc-issuer-prompt"><label for="wc-issuer-document"><?php esc_html_e( 'Type your CPF or RF, digits only', 'waitcast' ); ?></label></h1>
			<div class="wc-issuer-name-row">
				<output id="wc-issuer-document" class="wc-issuer-name-input wc-issuer-masked" data-wc-issuer="document" aria-live="off"></output>
				<button type="submit" class="wc-btn wc-btn-primary" data-wc-issuer="document-next">
					<span><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
					<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				</button>
			</div>
			<p class="wc-issuer-error" data-wc-issuer="document-error" role="alert"></p>
			<p class="wc-muted" data-wc-issuer="document-optional" hidden><?php esc_html_e( 'Optional: leave it empty and touch Next to go on.', 'waitcast' ); ?></p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="document-book">
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'It is never shown on this screen and is not kept here: it goes only to the booking.', 'waitcast' ); ?></span>
			</p>
			<p class="wc-muted wc-issuer-privacy" data-wc-issuer="document-access" hidden>
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'It is never shown on this screen. It is kept encrypted with your entry, so your next visit finds you.', 'waitcast' ); ?></span>
			</p>
			<div class="wc-keypad">
				<button type="button" class="wc-key" data-wc-key="1">1</button>
				<button type="button" class="wc-key" data-wc-key="2">2</button>
				<button type="button" class="wc-key" data-wc-key="3">3</button>
				<button type="button" class="wc-key" data-wc-key="4">4</button>
				<button type="button" class="wc-key" data-wc-key="5">5</button>
				<button type="button" class="wc-key" data-wc-key="6">6</button>
				<button type="button" class="wc-key" data-wc-key="7">7</button>
				<button type="button" class="wc-key" data-wc-key="8">8</button>
				<button type="button" class="wc-key" data-wc-key="9">9</button>
				<button type="button" class="wc-key wc-key-action" data-wc-key="clear">
					<?php echo Icons::svg( 'eraser' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Clear', 'waitcast' ); ?></span>
				</button>
				<button type="button" class="wc-key" data-wc-key="0">0</button>
				<button type="button" class="wc-key wc-key-action" data-wc-key="backspace">
					<?php echo Icons::svg( 'backspace' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span class="screen-reader-text"><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
				</button>
			</div>
		</form>
	</div>

	<div class="wc-issuer-screen wc-issuer-photo wc-issuer-known" data-wc-screen="known" hidden>
		<h1><?php esc_html_e( 'Visitor found', 'waitcast' ); ?></h1>
		<p class="wc-issuer-known-name" data-wc-issuer="known-name"></p>
		<div class="wc-issuer-photo-frame" data-wc-issuer="known-frame" hidden>
			<img class="wc-issuer-photo-shot" data-wc-issuer="known-photo" alt="<?php esc_attr_e( 'The photo on record', 'waitcast' ); ?>">
		</div>
		<p class="wc-muted" data-wc-issuer="known-compare" hidden><?php esc_html_e( 'Check that the photo is of this person before going on.', 'waitcast' ); ?></p>
		<p class="wc-muted" data-wc-issuer="known-due" hidden><?php esc_html_e( 'The photo is more than a year old: a new one will be taken.', 'waitcast' ); ?></p>
		<div class="wc-issuer-photo-actions">
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-issuer="known-other" hidden>
				<?php echo Icons::svg( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Not this person: take a new photo', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="known-continue">
				<span><?php esc_html_e( 'Continue', 'waitcast' ); ?></span>
				<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			</button>
		</div>
		<p class="wc-muted wc-issuer-privacy">
			<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Only the first name and the photo are shown here, and the lookup is recorded.', 'waitcast' ); ?></span>
		</p>
	</div>

	<div class="wc-issuer-screen wc-issuer-photo" data-wc-screen="photo" hidden>
		<h1><?php esc_html_e( 'Take your photo', 'waitcast' ); ?></h1>
		<p class="wc-muted"><?php esc_html_e( 'Look at the camera, then touch Take photo.', 'waitcast' ); ?></p>
		<div class="wc-issuer-photo-frame">
			<video class="wc-issuer-photo-video" data-wc-issuer="photo-video" autoplay muted playsinline hidden></video>
			<img class="wc-issuer-photo-shot" data-wc-issuer="photo-shot" alt="<?php esc_attr_e( 'Your photo', 'waitcast' ); ?>" hidden>
		</div>
		<p class="wc-issuer-error" data-wc-issuer="photo-error" role="alert"></p>
		<p class="wc-muted" data-wc-issuer="photo-optional" hidden><?php esc_html_e( 'Optional: touch Next to go on without a photo.', 'waitcast' ); ?></p>
		<div class="wc-issuer-photo-actions">
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="photo-take">
				<?php echo Icons::svg( 'image-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Take photo', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-issuer="photo-retake" hidden>
				<?php echo Icons::svg( 'sync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Take again', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="photo-next">
				<span><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
				<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			</button>
		</div>
		<p class="wc-muted wc-issuer-privacy">
			<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'The photo is kept encrypted with your entry and is seen only by whoever checks entries.', 'waitcast' ); ?></span>
		</p>
	</div>

	<div class="wc-issuer-screen wc-issuer-entry" data-wc-screen="entry" hidden>
		<h1><?php esc_html_e( 'Before you confirm', 'waitcast' ); ?></h1>
		<p class="wc-issuer-entry-notice" data-wc-issuer="entry-notice" hidden></p>
		<p class="wc-issuer-note"><?php esc_html_e( 'By confirming, you declare that you are 18 or over. If you are under 18, ask at the reception.', 'waitcast' ); ?></p>
		<p class="wc-issuer-error" data-wc-issuer="entry-error" role="alert"></p>
		<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="entry-send">
			<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span data-wc-issuer="entry-send-entry"><?php esc_html_e( 'Confirm entry', 'waitcast' ); ?></span>
			<span data-wc-issuer="entry-send-ticket" hidden><?php esc_html_e( 'Confirm and issue ticket', 'waitcast' ); ?></span>
		</button>
	</div>

	<div class="wc-issuer-screen wc-issuer-issued" data-wc-screen="entered" hidden>
		<p class="wc-issuer-issued-head" role="status">
			<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Entry recorded', 'waitcast' ); ?></span>
		</p>
		<p class="wc-issuer-ticket-note"><?php esc_html_e( 'Welcome. You may go in.', 'waitcast' ); ?></p>
		<div class="wc-issuer-issued-foot">
			<span class="wc-muted" data-wc-issuer="entered-countdown"></span>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="entered-done"><?php esc_html_e( 'Done', 'waitcast' ); ?></button>
		</div>
	</div>

	<div class="wc-issuer-screen" data-wc-screen="consent" hidden>
		<h1><?php esc_html_e( 'Confirm the booking', 'waitcast' ); ?></h1>
		<p class="wc-issuer-summary" data-wc-issuer="summary"></p>
		<p class="wc-issuer-note" data-wc-issuer="approval" hidden><?php esc_html_e( 'This booking waits for approval. You receive the answer by e-mail.', 'waitcast' ); ?></p>
		<label class="wc-issuer-consent">
			<input type="checkbox" data-wc-issuer="consent">
			<span data-wc-issuer="consent-text"></span>
		</label>
		<p class="wc-issuer-error" data-wc-issuer="consent-error" role="alert"></p>
		<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="book">
			<?php echo Icons::svg( 'event' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Book', 'waitcast' ); ?></span>
		</button>
	</div>

	<div class="wc-issuer-screen wc-issuer-issued" data-wc-screen="receipt" hidden>
		<h1 class="wc-issuer-issued-head">
			<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span data-wc-issuer="receipt-head"></span>
		</h1>
		<div class="wc-issuer-ticket" role="status">
			<span class="wc-issuer-ticket-label" data-wc-issuer="receipt-calendar"></span>
			<span class="wc-issuer-receipt-day" data-wc-issuer="receipt-day"></span>
			<span class="wc-issuer-ticket-service" data-wc-issuer="receipt-time"></span>
			<span class="wc-issuer-ticket-note" data-wc-issuer="receipt-note"></span>
		</div>
		<figure class="wc-issuer-follow" data-wc-issuer="receipt-qr" hidden>
			<div class="wc-issuer-follow-code" data-wc-issuer="receipt-code"></div>
			<figcaption>
				<strong><?php esc_html_e( 'Your booking', 'waitcast' ); ?></strong>
				<span><?php esc_html_e( 'Take a picture of this code. It was also sent to your e-mail.', 'waitcast' ); ?></span>
			</figcaption>
		</figure>
		<div class="wc-issuer-issued-foot">
			<span class="wc-muted" data-wc-issuer="receipt-countdown"></span>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-issuer="receipt-done"><?php esc_html_e( 'Done', 'waitcast' ); ?></button>
		</div>
	</div>

	<?php // The site has not answered for a while since the start (#399): no queue is offered, because none could be issued. ?>
	<div class="wc-issuer-screen wc-issuer-closed" data-wc-screen="offline" role="status" hidden>
		<?php echo Icons::svg( 'wifi-off', 'wc-issuer-closed-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php esc_html_e( 'No connection. The page keeps trying.', 'waitcast' ); ?></p>
	</div>

	<div class="wc-issuer-screen wc-issuer-closed" data-wc-screen="closed" hidden>
		<?php echo Icons::svg( 'clock', 'wc-issuer-closed-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<?php $waitcast_closed = __( 'Ticket issuing is closed', 'waitcast' ); ?>
		<h1 data-wc-issuer="closed-title" data-wc-default="<?php echo esc_attr( $waitcast_closed ); ?>"><?php echo esc_html( $waitcast_closed ); ?></h1>
		<p class="wc-muted" data-wc-issuer="closed-text"></p>
	</div>
	<?php // The printer panel (#599): hidden until a setup code opens it; assets/js/issuer-printer.js fills it. ?>
	<div class="wc-printer" data-wc-printer="panel" role="dialog" aria-modal="true" aria-labelledby="wc-printer-title" hidden>
		<div class="wc-printer-card">
			<header class="wc-printer-head">
				<h2 id="wc-printer-title">
					<?php echo Icons::svg( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Printer', 'waitcast' ); ?></span>
				</h2>
				<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer-action="close">
					<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Close', 'waitcast' ); ?></span>
				</button>
			</header>
			<div class="wc-printer-step" data-wc-printer="code">
				<p><?php esc_html_e( 'Type the code shown on Devices, on this issuer\'s row.', 'waitcast' ); ?></p>
				<div class="wc-printer-digits" data-wc-printer="digits" aria-live="polite">
					<span></span><span></span><span></span><span></span><span></span><span></span>
				</div>
				<div class="wc-keyboard wc-printer-keys" data-wc-printer="keys"></div>
				<div class="wc-printer-actions">
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer-action="erase">
						<?php echo Icons::svg( 'backspace' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Erase', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-primary" data-wc-printer="confirm" data-wc-printer-action="confirm" disabled>
						<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Confirm', 'waitcast' ); ?></span>
					</button>
				</div>
				<p class="wc-printer-error" data-wc-printer="error" role="alert"></p>
				<p class="wc-muted"><?php esc_html_e( 'The code is valid for 10 minutes, once, and for this issuer only. After 5 wrong codes it stops working; make a new one on Devices.', 'waitcast' ); ?></p>
			</div>
			<div class="wc-printer-step" data-wc-printer="printer" hidden>
				<ul class="wc-printer-ways" data-wc-printer="ways">
					<li data-wc-printer="usb">
						<div class="wc-printer-way">
							<strong><?php esc_html_e( 'USB', 'waitcast' ); ?></strong>
							<span class="wc-muted"><?php esc_html_e( 'A cable to the tablet (it needs USB OTG)', 'waitcast' ); ?></span>
							<small data-wc-printer="usb-state"></small>
						</div>
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer-action="connect" data-wc-printer-kind="usb">
							<?php echo Icons::svg( 'link' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Connect', 'waitcast' ); ?></span>
						</button>
					</li>
					<li data-wc-printer="bluetooth">
						<div class="wc-printer-way">
							<strong><?php esc_html_e( 'Bluetooth', 'waitcast' ); ?></strong>
							<span class="wc-muted"><?php esc_html_e( 'A Bluetooth LE printer, switched on', 'waitcast' ); ?></span>
							<small data-wc-printer="bluetooth-state"></small>
						</div>
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer-action="connect" data-wc-printer-kind="bluetooth">
							<?php echo Icons::svg( 'link' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Connect', 'waitcast' ); ?></span>
						</button>
					</li>
				</ul>
				<?php // The local bridge (#605): shown in place of USB and Bluetooth when the issuer prints through it. ?>
				<div class="wc-printer-bridge" data-wc-printer="bridge" hidden>
					<p class="wc-printer-bridge-state" data-wc-printer="bridge-state" role="status"></p>
					<div data-wc-printer="bridge-found" hidden>
						<p class="wc-muted"><?php esc_html_e( 'Choose the ticket printer. Receipt printers come first.', 'waitcast' ); ?></p>
						<ul class="wc-printer-list" data-wc-printer="bridge-list"></ul>
						<p class="wc-muted" data-wc-printer="bridge-empty" hidden></p>
						<button type="button" class="wc-printer-more" data-wc-printer="bridge-all" data-wc-printer-action="all" hidden></button>
					</div>
					<div data-wc-printer="bridge-missing" hidden>
						<p class="wc-muted"><?php esc_html_e( 'Install the WaitCast Bridge on this computer, then search again. A double click on the downloaded file installs it.', 'waitcast' ); ?></p>
						<ul class="wc-printer-downloads">
							<li>
								<a data-wc-printer="bridge-windows" href="#" rel="noopener">
									<?php echo Icons::svg( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php esc_html_e( 'Download from GitHub for Windows', 'waitcast' ); ?></span>
								</a>
							</li>
							<li>
								<a data-wc-printer="bridge-linux" href="#" rel="noopener">
									<?php echo Icons::svg( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php esc_html_e( 'Download from GitHub for Linux', 'waitcast' ); ?></span>
								</a>
							</li>
							<li>
								<a data-wc-printer="bridge-checksums" href="#" rel="noopener">
									<?php echo Icons::svg( 'file-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php esc_html_e( 'SHA-256 of both files', 'waitcast' ); ?></span>
								</a>
							</li>
						</ul>
						<p class="wc-muted"><?php esc_html_e( 'Already installed? The bridge starts with the computer\'s session. The first time, the browser may ask to reach this computer\'s local network: allow it.', 'waitcast' ); ?></p>
					</div>
					<div class="wc-printer-actions">
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-printer="bridge-find" data-wc-printer-action="find">
							<?php echo Icons::svg( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Search again', 'waitcast' ); ?></span>
						</button>
					</div>
				</div>
				<p class="wc-printer-state" data-wc-printer="state" role="status"></p>
				<div class="wc-printer-actions">
					<button type="button" class="wc-btn wc-btn-primary" data-wc-printer="test" data-wc-printer-action="test" hidden>
						<?php echo Icons::svg( 'print' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Print test', 'waitcast' ); ?></span>
					</button>
				</div>
				<p class="wc-muted"><?php esc_html_e( 'The test paper shows a made-up ticket between two banners; it issues nothing.', 'waitcast' ); ?></p>
				<p class="wc-muted"><?php esc_html_e( 'This panel closes by itself after 60 seconds without a touch.', 'waitcast' ); ?></p>
			</div>
		</div>
	</div>
</section>
