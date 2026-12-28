<?php
/**
 * The follow page: one ticket's state, for whoever holds its token (#38).
 *
 * Printed by Follow\FollowPage::document(). It holds no ticket: `assets/js/follow.js`
 * reads the token from the address's fragment, asks the site and shows the
 * part that fits. The strings live here, so the script holds none.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Follow\Survey;
use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php esc_html_e( 'Your ticket', 'waitcast' ); ?></title>
<?php
// The queue alone, as on the device page: this page's sheet and Site PWA's.
wp_styles()->do_items();
?>
<?php wp_print_head_scripts(); ?>
</head>
<body class="waitcast-follow">
<main class="wc-follow" data-wc-follow="root" aria-live="polite">
	<p class="wc-follow-muted" data-wc-follow="boot"><?php esc_html_e( 'Loading your ticket…', 'waitcast' ); ?></p>

	<p class="wc-follow-notice" data-wc-follow="offline" role="status" hidden>
		<?php echo Icons::svg( 'wifi-off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><strong><?php esc_html_e( 'No connection', 'waitcast' ); ?></strong> <?php esc_html_e( 'Your device seems to be offline. Your ticket still holds; the page updates when the connection returns.', 'waitcast' ); ?></span>
	</p>
	<p class="wc-follow-notice" data-wc-follow="unreachable" role="status" hidden>
		<?php echo Icons::svg( 'server' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><strong><?php esc_html_e( 'Site unavailable', 'waitcast' ); ?></strong> <?php esc_html_e( 'Could not reach the site right now. Your ticket still holds. The page will try again shortly.', 'waitcast' ); ?></span>
	</p>

	<section class="wc-follow-card wc-follow-gone" data-wc-follow="gone" hidden>
		<div class="wc-follow-head">
			<?php echo Icons::svg( 'ticket', 'wc-follow-icon-big' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		</div>
		<div class="wc-follow-body">
			<h1><?php esc_html_e( 'This ticket can no longer be followed', 'waitcast' ); ?></h1>
			<p><?php esc_html_e( 'A ticket is followed on the day it was issued, from the link or the code it came with.', 'waitcast' ); ?></p>
		</div>
	</section>

	<section class="wc-follow-card" data-wc-follow="ticket" hidden>
		<div class="wc-follow-head" data-wc-follow="head">
			<p class="wc-follow-location" data-wc-follow="location"></p>
			<span class="wc-follow-level" data-wc-follow="level" role="img" hidden></span>
			<h1 class="wc-follow-label"><?php esc_html_e( 'Your ticket', 'waitcast' ); ?></h1>
			<p class="wc-follow-code" data-wc-follow="code"></p>
			<p class="wc-follow-sector" data-wc-follow="sector" hidden></p>
			<p class="wc-follow-place" data-wc-follow="place-line" hidden>
				<?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span data-wc-follow="place"></span>
			</p>
			<p class="wc-follow-service" data-wc-follow="service"
				data-general="<?php esc_attr_e( 'General service', 'waitcast' ); ?>"
				data-priority="<?php echo esc_attr_x( 'Priority', "a ticket's kind on a panel", 'waitcast' ); ?>"></p>
		</div>
		<div class="wc-follow-body">
			<p class="wc-follow-stale" data-wc-follow="stale" hidden><?php esc_html_e( 'Information may be out of date.', 'waitcast' ); ?></p>

			<div class="wc-follow-state" data-wc-state="waiting" hidden>
				<p class="wc-follow-returned" data-wc-follow="returned" hidden><?php esc_html_e( 'Your ticket went back to the queue.', 'waitcast' ); ?></p>
				<p class="wc-follow-returned" data-wc-follow="reclassified"
					data-general="<?php esc_attr_e( 'Your ticket was moved to general service and keeps its place from when it was issued.', 'waitcast' ); ?>"
					<?php /* translators: %s: a priority level's name. */ ?>
					data-level="<?php esc_attr_e( 'Your ticket was moved to the level %s and keeps its place from when it was issued.', 'waitcast' ); ?>" hidden></p>
				<div class="wc-follow-forwarded" data-wc-follow="forwarded" hidden>
					<p class="wc-follow-forwarded-head"><?php esc_html_e( 'Your ticket was forwarded', 'waitcast' ); ?></p>
					<?php /* translators: %s: the sector a forwarded ticket left. */ ?>
					<p data-wc-follow="forwarded-from" data-from="<?php esc_attr_e( 'from %s', 'waitcast' ); ?>"></p>
					<?php /* translators: %s: the sector a forwarded ticket waits in now. */ ?>
					<p data-wc-follow="forwarded-to" data-to="<?php esc_attr_e( 'to %s', 'waitcast' ); ?>"></p>
					<p class="wc-follow-place" data-wc-follow="forwarded-place-line" hidden>
						<?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span data-wc-follow="forwarded-place"></span>
					</p>
				</div>
				<div class="wc-follow-carried" data-wc-follow="carried" hidden>
					<p class="wc-follow-carried-day" data-wc-follow="carried-day"
						data-tomorrow="<?php esc_attr_e( 'Service tomorrow', 'waitcast' ); ?>"
						<?php /* translators: %s: a date, as the site writes it. */ ?>
						data-on="<?php esc_attr_e( 'Service on %s', 'waitcast' ); ?>" hidden></p>
					<p data-wc-follow="carried-note"
						data-closed="<?php esc_attr_e( 'Today\'s service ended before your turn.', 'waitcast' ); ?>"
						data-forwarded="<?php esc_attr_e( 'Your ticket was forwarded after today\'s service hours.', 'waitcast' ); ?>"
						<?php /* translators: %s: the time service opens tomorrow. */ ?>
						data-tomorrow="<?php esc_attr_e( 'It moved to tomorrow and keeps its place in the queue: it will be called from %s, when service opens.', 'waitcast' ); ?>"
						<?php /* translators: 1: a date, as the site writes it, 2: the time service opens that day. */ ?>
						data-on="<?php esc_attr_e( 'It moved to %1$s and keeps its place in the queue: it will be called from %2$s, when service opens.', 'waitcast' ); ?>"
						data-moved="<?php esc_attr_e( 'Your ticket was carried over from an earlier day.', 'waitcast' ); ?>"></p>
					<p class="wc-follow-muted" data-wc-follow="carried-pause"
						<?php /* translators: %s: the time service opens tomorrow. */ ?>
						data-tomorrow="<?php esc_attr_e( 'This page stops updating now and resumes by itself tomorrow at %s.', 'waitcast' ); ?>"
						<?php /* translators: 1: a date, as the site writes it, 2: the time service opens that day. */ ?>
						data-on="<?php esc_attr_e( 'This page stops updating now and resumes by itself on %1$s at %2$s.', 'waitcast' ); ?>" hidden></p>
				</div>
				<p class="wc-follow-ahead" data-wc-follow="ahead"
					data-none="<?php esc_attr_e( 'Your ticket is next', 'waitcast' ); ?>"
					data-one="<?php esc_attr_e( '1 person ahead of you', 'waitcast' ); ?>"
					<?php /* translators: %d: people ahead, two or more. */ ?>
					data-many="<?php esc_attr_e( '%d people ahead of you', 'waitcast' ); ?>"></p>
				<p class="wc-follow-estimate" data-wc-follow="estimate"
					<?php /* translators: %d: minutes. */ ?>
					data-about="<?php esc_attr_e( 'Estimated wait: about %d min', 'waitcast' ); ?>"
					data-none="<?php esc_attr_e( 'There is no estimate yet.', 'waitcast' ); ?>"></p>
				<p class="wc-follow-muted" data-wc-follow="keep"><span data-wc-follow="estimate-note"><?php esc_html_e( 'Service may go faster or slower than this.', 'waitcast' ); ?></span> <?php esc_html_e( 'Keep this page open: it updates by itself when your ticket moves and tells you when you are called.', 'waitcast' ); ?></p>

				<div class="wc-follow-alert" data-wc-follow="alert" hidden>
					<p class="wc-follow-alert-note" data-wc-follow="alert-note"
						<?php /* translators: %d: how many tickets ahead, set for the location. */ ?>
						data-ahead="<?php esc_attr_e( 'Get a notification on this device when %d tickets or fewer are ahead of yours and when you are called, even with this page closed.', 'waitcast' ); ?>"></p>
					<button type="button" class="wc-follow-send" data-wc-follow="alert-on"><?php esc_html_e( 'Notify me', 'waitcast' ); ?></button>
					<p class="wc-follow-alert-set" data-wc-follow="alert-set" hidden>
						<span><?php esc_html_e( 'Notifications are on for this ticket.', 'waitcast' ); ?></span>
						<button type="button" class="wc-follow-link" data-wc-follow="alert-off"><?php esc_html_e( 'Turn off', 'waitcast' ); ?></button>
					</p>
					<p class="wc-follow-error" data-wc-follow="alert-error" role="alert" hidden
						data-denied="<?php esc_attr_e( 'Notifications are blocked for this site. Allow them in the browser\'s settings, or keep this page open.', 'waitcast' ); ?>"
						data-failed="<?php esc_attr_e( 'The notification could not be turned on. Try again.', 'waitcast' ); ?>"></p>
				</div>
			</div>

			<div class="wc-follow-state wc-follow-called" data-wc-state="called" hidden>
				<?php echo Icons::svg( 'user-call', 'wc-follow-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<p class="wc-follow-turn"><?php esc_html_e( 'It is your turn', 'waitcast' ); ?></p>
				<p class="wc-follow-counter" data-wc-follow="counter"
					<?php /* translators: %s: the desk's name, such as "Desk 2". */ ?>
					data-at="<?php esc_attr_e( 'Go to %s', 'waitcast' ); ?>"
					data-none="<?php esc_attr_e( 'Go to the service desk', 'waitcast' ); ?>"></p>
			</div>

			<div class="wc-follow-state" data-wc-state="done" hidden>
				<p><?php esc_html_e( 'Your service is finished. Thank you.', 'waitcast' ); ?></p>

				<form class="wc-follow-survey" data-wc-follow="survey" hidden>
					<fieldset class="wc-follow-scores">
						<legend><?php esc_html_e( 'How was your service?', 'waitcast' ); ?></legend>
						<?php foreach ( Survey::labels() as $waitcast_score => $waitcast_label ) : ?>
							<label class="wc-follow-score">
								<input type="radio" name="score" value="<?php echo esc_attr( (string) $waitcast_score ); ?>" required>
								<span class="wc-follow-score-number"><?php echo esc_html( (string) $waitcast_score ); ?></span>
								<span class="wc-follow-score-label"><?php echo esc_html( $waitcast_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<label class="wc-follow-comment-label" for="waitcast-survey-comment"><?php esc_html_e( 'Anything to add? (optional)', 'waitcast' ); ?></label>
					<textarea id="waitcast-survey-comment" name="comment" rows="3" maxlength="<?php echo esc_attr( (string) Survey::COMMENT_MAX ); ?>"></textarea>
					<p class="wc-follow-muted"><?php esc_html_e( 'Your answer is anonymous. Please do not write names or personal details.', 'waitcast' ); ?></p>
					<p class="wc-follow-error" data-wc-follow="survey-error" role="alert" hidden
						data-failed="<?php esc_attr_e( 'Your answer could not be sent. Try again.', 'waitcast' ); ?>"></p>
					<button type="submit" class="wc-follow-send"><?php esc_html_e( 'Send', 'waitcast' ); ?></button>
				</form>

				<p class="wc-follow-thanks" data-wc-follow="survey-sent" hidden><?php esc_html_e( 'Thank you for your answer.', 'waitcast' ); ?></p>
			</div>

			<div class="wc-follow-state" data-wc-state="closed" hidden>
				<p><?php esc_html_e( 'This ticket is closed. If you still need service, take a new ticket.', 'waitcast' ); ?></p>
			</div>
		</div>
	</section>

	<section class="wc-follow-card wc-follow-now" data-wc-follow="calling" hidden>
		<h2><?php esc_html_e( 'Now calling', 'waitcast' ); ?></h2>
		<ul class="wc-follow-calls" data-wc-follow="calls"></ul>
	</section>

	<template data-wc-follow="priority-icon"><?php echo Icons::svg( 'priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?></template>

	<template data-wc-follow="call">
		<li class="wc-follow-call">
			<span class="wc-follow-call-code" data-wc-call="code"></span>
			<span class="wc-follow-call-counter" data-wc-call="counter"></span>
			<span class="wc-follow-call-queue" data-wc-call="queue"></span>
		</li>
	</template>
</main>
<?php wp_print_footer_scripts(); ?>
</body>
</html>
