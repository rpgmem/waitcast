<?php
/**
 * The operator's console.
 *
 * Printed by Console\Shortcode::render() for an operator; `assets/js/console.js`
 * asks the console's routes and fills what changes. Nothing here depends on
 * the operator: the page may be cached by a theme without leaking anything.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Console\Shortcode;
use WaitCast\Icons;
use WaitCast\Model\Locations;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\TicketService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The pager under a list (#534): shown by the script only while the list
 * holds more than a page.
 *
 * @param string $waitcast_list The list, `next` or `absent`.
 */
$waitcast_pager = static function ( string $waitcast_list ): void {
	?>
	<nav class="wc-console-pager" data-wc-pager="<?php echo esc_attr( $waitcast_list ); ?>" aria-label="<?php esc_attr_e( 'Pages', 'waitcast' ); ?>" hidden>
		<button type="button" class="wc-btn wc-btn-neutral" data-wc-page="<?php echo esc_attr( $waitcast_list ); ?>" data-wc-step="-1" aria-label="<?php echo esc_attr_x( 'Previous', 'the previous page of a list', 'waitcast' ); ?>">
			<?php echo Icons::svg( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-console-pager-label"><?php echo esc_html_x( 'Previous', 'the previous page of a list', 'waitcast' ); ?></span>
		</button>
		<span class="wc-console-pager-range" data-wc-field="range" aria-live="polite"></span>
		<button type="button" class="wc-btn wc-btn-neutral" data-wc-page="<?php echo esc_attr( $waitcast_list ); ?>" data-wc-step="1" aria-label="<?php echo esc_attr_x( 'Next', 'the next page of a list', 'waitcast' ); ?>">
			<span class="wc-console-pager-label"><?php echo esc_html_x( 'Next', 'the next page of a list', 'waitcast' ); ?></span>
			<?php echo Icons::svg( 'chevron-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		</button>
	</nav>
	<?php
};
?>
<div class="waitcast-console" data-wc-console="root">
	<div class="wc-console-notice" data-wc-console="notice" role="alert" hidden>
		<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span data-wc-console="notice-text"></span>
		<a data-wc-console="notice-link" href="" hidden><?php esc_html_e( 'Sign in again', 'waitcast' ); ?></a>
	</div>

	<p class="wc-console-loading" data-wc-screen="loading"><?php esc_html_e( 'Loading the console…', 'waitcast' ); ?></p>

	<section class="wc-console-choose" data-wc-screen="choose" hidden>
		<h2>
			<?php echo Icons::svg( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Choose your desk', 'waitcast' ); ?></span>
		</h2>
		<p class="wc-console-released" data-wc-console="released" role="status" hidden><?php esc_html_e( 'The day of your desk\'s queues was closed, so the desk was released.', 'waitcast' ); ?></p>
		<p class="wc-console-muted"><?php esc_html_e( 'The desk is yours until the end of the day, or until you end the shift.', 'waitcast' ); ?></p>
		<div class="wc-console-desks" data-wc-console="desks"></div>
		<p class="wc-console-muted" data-wc-console="no-desks" hidden><?php esc_html_e( 'No desk is set up yet. Ask a manager to add one.', 'waitcast' ); ?></p>
	</section>

	<section class="wc-console-paused" data-wc-screen="paused" hidden>
		<h2>
			<?php echo Icons::svg( 'user-clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'On a pause', 'waitcast' ); ?></span>
		</h2>
		<p class="wc-console-pause-reason" data-wc-field="pause-reason"></p>
		<p class="wc-console-muted" data-wc-field="pause-since"></p>
		<p class="wc-console-muted" data-wc-console="pause-taken" hidden><?php esc_html_e( 'Another operator took your desk meanwhile. Resume to choose a desk.', 'waitcast' ); ?></p>
		<div class="wc-console-actions">
			<button type="button" class="wc-btn wc-btn-primary" data-wc-action="resume">
				<?php echo Icons::svg( 'user-check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Resume', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-btn wc-btn-neutral wc-console-end" data-wc-action="end">
				<?php echo Icons::svg( 'logout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'End my shift', 'waitcast' ); ?></span>
			</button>
		</div>
	</section>

	<section class="wc-console-work" data-wc-screen="work" hidden>
		<header class="wc-console-bar">
			<div class="wc-console-bar-info">
				<span class="wc-console-desk" data-wc-field="desk"></span>
				<span class="wc-console-muted" data-wc-field="location"></span>
				<span class="wc-console-muted wc-console-session" data-wc-field="session" hidden></span>
			</div>
			<?php // The actions dock at the bottom in portrait (#359). ?>
			<div class="wc-console-bar-actions">
				<button type="button" class="wc-btn wc-btn-neutral wc-console-pause-open" data-wc-action="pause-open" aria-expanded="false">
					<?php echo Icons::svg( 'user-clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Pause', 'waitcast' ); ?></span>
				</button>
				<?php // A queue's day (#579), and the location's for a manager. ?>
				<span class="wc-console-day-close" data-wc-console="close-entry" data-wc-close-scope="queue" hidden>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="close-open" data-wc-close-scope="queue" aria-haspopup="dialog" aria-describedby="wc-console-close-why">
						<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span data-wc-field="close-queue-label"><?php esc_html_e( 'Close the queue\'s day', 'waitcast' ); ?></span>
					</button>
					<span class="wc-console-muted wc-console-close-why" id="wc-console-close-why" data-wc-field="close-why" hidden></span>
				</span>
				<span class="wc-console-day-close" data-wc-console="close-entry" data-wc-close-scope="location" hidden>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="close-open" data-wc-close-scope="location" aria-haspopup="dialog" aria-describedby="wc-console-close-location-why">
						<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Close the location\'s day', 'waitcast' ); ?></span>
					</button>
					<span class="wc-console-muted wc-console-close-why" id="wc-console-close-location-why" data-wc-field="close-location-why" hidden></span>
				</span>
				<button type="button" class="wc-btn wc-btn-neutral wc-console-end" data-wc-action="end">
					<?php echo Icons::svg( 'logout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'End my shift', 'waitcast' ); ?></span>
				</button>
			</div>
		</header>

		<div class="wc-console-closing" data-wc-console="close-pending" role="status" hidden>
			<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span class="wc-console-closing-text" data-wc-field="close-pending-text"></span>
			<span data-wc-field="close-left"></span>
			<button type="button" class="wc-btn wc-btn-caution" data-wc-action="close-undo" hidden>
				<?php echo Icons::svg( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Undo', 'waitcast' ); ?></span>
			</button>
		</div>

		<div class="wc-console-pause" data-wc-console="pause" hidden>
			<p class="wc-console-label"><?php esc_html_e( 'Why are you pausing?', 'waitcast' ); ?></p>
			<p class="wc-console-muted"><?php esc_html_e( 'The desk is left free for another operator until you resume.', 'waitcast' ); ?></p>
			<div class="wc-console-reasons" data-wc-console="reasons"></div>
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="pause-close">
				<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
			</button>
		</div>

		<div class="wc-console-body">
			<div class="wc-console-main">
				<div class="wc-console-card wc-console-day-closed" data-wc-state="closed" hidden>
					<h3>
						<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'The day is closed at this location', 'waitcast' ); ?></span>
					</h3>
					<p class="wc-console-muted"><?php esc_html_e( 'Calling and issuing start again on the location\'s next day.', 'waitcast' ); ?></p>
				</div>

				<div class="wc-console-card wc-console-day-closed" data-wc-state="queues-closed" hidden>
					<h3>
						<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span data-wc-field="queues-closed"></span>
					</h3>
					<p class="wc-console-muted" data-wc-field="queues-open"></p>
				</div>

				<div class="wc-console-card" data-wc-state="free" hidden>
					<?php // The panel's new-ticket alert (#547, #551) takes the status's place; Call next stays under it. ?>
					<div class="wc-console-wake" data-wc-console="wake" role="status" hidden>
						<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<strong><?php echo esc_html_x( 'Attention', 'the title of the new-ticket alert on a panel', 'waitcast' ); ?></strong>
						<span data-wc-console="wake-text"></span>
					</div>
					<div class="wc-console-status">
						<span class="wc-console-badge is-free"><?php esc_html_e( 'Desk free', 'waitcast' ); ?></span>
						<span class="wc-console-muted" data-wc-field="last"></span>
					</div>
					<p class="wc-console-moved" data-wc-console="moved" role="status" hidden><span data-wc-console="moved-text"></span><span class="wc-console-place" data-wc-console="moved-place-line" hidden><?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span data-wc-console="moved-place"></span></span></p>
					<?php // With nobody waiting the button turns neutral and says so, but still calls (#516). ?>
					<button type="button" class="wc-btn wc-btn-primary wc-console-call" data-wc-action="call" data-wc-console="call">
						<span class="wc-console-call-face" data-wc-field="call-ready">
							<?php echo Icons::svg( 'user-call' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Call next', 'waitcast' ); ?></span>
						</span>
						<span class="wc-console-call-face" data-wc-field="call-idle" hidden>
							<?php echo Icons::svg( 'clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php echo esc_html_x( 'No ticket waiting', 'call button with an empty queue', 'waitcast' ); ?></span>
						</span>
					</button>
					<div class="wc-console-next" data-wc-console="next" hidden>
						<span class="wc-console-label"><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
						<span class="wc-console-code" data-wc-field="next-code"></span>
						<span data-wc-field="next-text"></span>
						<span class="wc-console-muted wc-console-end-text" data-wc-field="next-wait"></span>
					</div>
					<p class="wc-console-muted"><?php esc_html_e( 'The next ticket follows the queue\'s rule and the desk\'s role.', 'waitcast' ); ?></p>
				</div>

				<div class="wc-console-card" data-wc-state="serving" hidden>
					<div class="wc-console-status">
						<span class="wc-console-badge is-serving"><?php esc_html_e( 'Serving', 'waitcast' ); ?></span>
						<span class="wc-console-muted" data-wc-field="called"></span>
					</div>
					<div class="wc-console-ticket">
						<span class="wc-console-code is-large" data-wc-field="code"></span>
						<div class="wc-console-who">
							<span class="wc-console-name" data-wc-field="name"></span>
							<span class="wc-console-muted" data-wc-field="detail"></span>
						</div>
					</div>
					<?php // Ending the ticket sits apart from the buttons a slip could reach (#510): Finish last, alone. ?>
					<div class="wc-console-actions wc-console-serving-actions" data-wc-console="serving-actions">
						<button type="button" class="wc-btn wc-btn-neutral wc-console-recall" data-wc-action="recall">
							<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Call again', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-caution wc-console-mark-absent" data-wc-action="absent">
							<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Absent', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-neutral wc-console-reclassify-open" data-wc-action="reclassify-open" aria-expanded="false" hidden>
							<?php echo Icons::svg( 'tag' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Reclassify…', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-neutral wc-console-forward-open" data-wc-action="forward-open" aria-expanded="false">
							<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Forward…', 'waitcast' ); ?></span>
						</button>
						<button type="button" class="wc-btn wc-btn-primary wc-console-finish" data-wc-action="finish">
							<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Finish', 'waitcast' ); ?></span>
						</button>
					</div>
					<div class="wc-console-forward" data-wc-console="forward" hidden>
						<p class="wc-console-muted wc-console-forward-hint"><?php esc_html_e( 'The ticket becomes the next one of the chosen service.', 'waitcast' ); ?></p>
						<?php // A list of choices grouped by sector, each with where it is (#591). ?>
						<fieldset class="wc-console-forward-choices">
							<legend><?php esc_html_e( 'Forward to', 'waitcast' ); ?></legend>
							<div class="wc-console-forward-options" data-wc-console="forward-to"></div>
						</fieldset>
						<?php // A reason from the list under Console (#741), drawn only when the list has some. ?>
						<div class="wc-console-forward-reason" data-wc-console="forward-reason-box" hidden>
							<label for="wc-console-forward-reason"><?php esc_html_e( 'Reason', 'waitcast' ); ?></label>
							<select id="wc-console-forward-reason" data-wc-console="forward-reason"></select>
						</div>
						<template data-wc-console="forward-place">
							<span class="wc-console-place"><?php echo Icons::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?><span data-wc-place></span></span>
						</template>
						<button type="button" class="wc-btn wc-btn-primary" data-wc-action="forward" data-wc-console="forward-go" disabled><?php esc_html_e( 'Forward', 'waitcast' ); ?></button>
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="forward-close"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
					</div>
					<?php // Reclassifying (#514) is held to the end, as returning an absent ticket is (#510). ?>
					<div class="wc-console-reclassify" data-wc-console="reclassify" hidden>
						<fieldset class="wc-console-reclassify-kinds">
							<legend><?php esc_html_e( 'Reclassify as', 'waitcast' ); ?></legend>
							<p class="wc-console-muted wc-console-forward-hint" data-wc-field="reclassify-hint"></p>
							<div class="wc-console-reclassify-options" data-wc-console="reclassify-options"></div>
						</fieldset>
						<div class="wc-console-actions">
							<button type="button" class="wc-btn wc-btn-caution wc-console-hold" data-wc-reclassify disabled>
								<?php echo Icons::svg( 'tag' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Hold to reclassify', 'waitcast' ); ?></span>
								<span class="wc-console-hold-bar" aria-hidden="true"><span class="wc-console-hold-fill"></span></span>
							</button>
							<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="reclassify-close"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
						</div>
					</div>
					<div class="wc-console-confirm" data-wc-console="absent-confirm" role="alertdialog" aria-labelledby="wc-console-absent-confirm-text" hidden>
						<p id="wc-console-absent-confirm-text"><?php esc_html_e( 'This ticket has no return left. Marked absent now, it cannot go back to the queue: the person issues a new one.', 'waitcast' ); ?></p>
						<div class="wc-console-actions">
							<button type="button" class="wc-btn wc-btn-caution" data-wc-action="absent-confirm">
								<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Mark absent', 'waitcast' ); ?></span>
							</button>
							<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="absent-cancel"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
						</div>
					</div>
				</div>

				<div class="wc-console-figures">
					<div class="wc-console-figure"><span class="wc-console-muted"><?php esc_html_e( 'Served today', 'waitcast' ); ?></span><strong data-wc-field="finished"></strong></div>
					<div class="wc-console-figure"><span class="wc-console-muted"><?php esc_html_e( 'Absent', 'waitcast' ); ?></span><strong data-wc-field="absent"></strong></div>
					<div class="wc-console-figure"><span class="wc-console-muted"><?php esc_html_e( 'Mean wait', 'waitcast' ); ?></span><strong data-wc-field="wait-mean"></strong></div>
					<div class="wc-console-figure"><span class="wc-console-muted"><?php esc_html_e( 'Mean service', 'waitcast' ); ?></span><strong data-wc-field="service-mean"></strong></div>
				</div>
			</div>

			<aside class="wc-console-side">
				<button type="button" class="wc-btn wc-btn-create" data-wc-action="issue-open" aria-expanded="false">
					<?php echo Icons::svg( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Issue ticket', 'waitcast' ); ?></span>
				</button>
				<form class="wc-console-card wc-console-issue" data-wc-console="issue" hidden>
					<label for="wc-console-issue-service"><?php esc_html_e( 'Service', 'waitcast' ); ?></label>
					<select id="wc-console-issue-service" name="service" required data-wc-console="issue-service"></select>
					<fieldset>
						<legend><?php esc_html_e( 'Service type', 'waitcast' ); ?></legend>
						<label><input type="radio" name="type" value="<?php echo esc_attr( TicketService::TYPE_GENERAL ); ?>" checked> <?php esc_html_e( 'General', 'waitcast' ); ?></label>
						<?php foreach ( PriorityTiers::all() as $waitcast_tier ) : ?>
							<label><input type="radio" name="type" value="<?php echo esc_attr( TicketService::TYPE_PRIORITY ); ?>" data-wc-tier="<?php echo esc_attr( $waitcast_tier['id'] ); ?>"> <?php echo esc_html( $waitcast_tier['name'] ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<label for="wc-console-issue-name"><?php esc_html_e( 'Full name', 'waitcast' ); ?></label>
					<input id="wc-console-issue-name" type="text" name="name" required maxlength="<?php echo esc_attr( (string) TicketService::NAME_MAX ); ?>" autocomplete="off">
					<?php // Why a ticket was not issued, beside the button just pressed (#516). ?>
					<p class="wc-console-issue-error" data-wc-console="issue-error" role="alert" hidden></p>
					<div class="wc-console-actions">
						<button type="submit" class="wc-btn wc-btn-primary"><?php esc_html_e( 'Issue', 'waitcast' ); ?></button>
						<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="issue-close"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
					</div>
				</form>
				<p class="wc-console-issued" data-wc-console="issued" role="status" hidden></p>
				<figure class="wc-console-follow" data-wc-console="follow" hidden>
					<div class="wc-console-follow-code" data-wc-console="follow-code"></div>
					<figcaption><?php esc_html_e( 'The person can scan this to follow the ticket on their phone.', 'waitcast' ); ?></figcaption>
				</figure>

				<?php // Next and Absent are two tabs of one card (#510): the absent list never crowds the queue. ?>
				<div class="wc-console-card wc-console-lists">
					<div class="wc-console-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Tickets', 'waitcast' ); ?>">
						<button type="button" class="wc-console-tab" role="tab" id="wc-console-tab-next" aria-controls="wc-console-panel-next" aria-selected="true" data-wc-tab="next">
							<span><?php echo esc_html_x( 'Next', 'the console tab of the tickets waiting', 'waitcast' ); ?></span>
							<span class="wc-console-tab-count" data-wc-field="next-count"></span>
						</button>
						<button type="button" class="wc-console-tab" role="tab" id="wc-console-tab-absent" aria-controls="wc-console-panel-absent" aria-selected="false" tabindex="-1" data-wc-tab="absent" hidden>
							<span><?php echo esc_html_x( 'Absent', 'the console tab of the absent tickets', 'waitcast' ); ?></span>
							<span class="wc-console-tab-count" data-wc-field="absent-count"></span>
						</button>
					</div>
					<div class="wc-console-queue" role="tabpanel" id="wc-console-panel-next" aria-labelledby="wc-console-tab-next" data-wc-panel="next">
						<p class="wc-console-muted" data-wc-field="counts"></p>
						<ol class="wc-console-list" data-wc-console="queue"></ol>
						<?php $waitcast_pager( 'next' ); ?>
						<p class="wc-console-muted" data-wc-field="open-desks"></p>
					</div>
					<div class="wc-console-absent" role="tabpanel" id="wc-console-panel-absent" aria-labelledby="wc-console-tab-absent" data-wc-panel="absent" data-wc-console="absent" hidden>
						<ol class="wc-console-list" data-wc-console="absent-list"></ol>
						<p class="wc-console-muted" data-wc-console="absent-empty" hidden><?php esc_html_e( 'No absent ticket right now.', 'waitcast' ); ?></p>
						<?php $waitcast_pager( 'absent' ); ?>
					</div>
				</div>
			</aside>
		</div>
	</section>

	<section class="wc-console-card wc-console-access" data-wc-access="root" hidden>
		<button type="button" class="wc-btn wc-btn-create" data-wc-access="open" aria-expanded="false">
			<?php echo Icons::svg( 'id-card' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Register entry', 'waitcast' ); ?></span>
		</button>
		<form class="wc-console-access-form" data-wc-access="form" hidden>
			<h3><?php esc_html_e( 'Register entry', 'waitcast' ); ?></h3>
			<p class="wc-console-muted" data-wc-access="station-row" hidden>
				<label for="wc-console-access-station"><?php esc_html_e( 'Entrance', 'waitcast' ); ?></label>
				<select id="wc-console-access-station" name="issuer" data-wc-access="station"></select>
			</p>
			<p class="wc-console-muted" data-wc-access="place"></p>
			<label for="wc-console-access-name"><?php esc_html_e( 'Full name', 'waitcast' ); ?></label>
			<input id="wc-console-access-name" type="text" name="name" required maxlength="<?php echo esc_attr( (string) TicketService::NAME_MAX ); ?>" autocomplete="off" data-wc-access="name">
			<p class="wc-console-access-error" data-wc-access="name-error" role="alert"></p>
			<label for="wc-console-access-document"><?php esc_html_e( 'CPF or RF', 'waitcast' ); ?></label>
			<input id="wc-console-access-document" type="text" name="document" required inputmode="numeric" maxlength="20" autocomplete="off" data-wc-access="document">
			<p class="wc-console-access-error" data-wc-access="document-error" role="alert"></p>
			<div data-wc-access="email-row" hidden>
				<label for="wc-console-access-email"><?php esc_html_e( 'E-mail', 'waitcast' ); ?></label>
				<input id="wc-console-access-email" type="email" name="email" maxlength="200" autocomplete="off" data-wc-access="email">
				<p class="wc-console-access-error" data-wc-access="email-error" role="alert"></p>
			</div>
			<div data-wc-access="photo-row" hidden>
				<label for="wc-console-access-photo"><?php esc_html_e( 'Photo', 'waitcast' ); ?></label>
				<input id="wc-console-access-photo" type="file" name="photo" accept="image/*" capture="user" data-wc-access="photo">
				<img class="wc-console-access-photo" data-wc-access="photo-preview" alt="<?php esc_attr_e( 'The photo taken', 'waitcast' ); ?>" hidden>
				<p class="wc-console-access-error" data-wc-access="photo-error" role="alert"></p>
			</div>
			<p class="wc-console-access-notice" data-wc-access="notice" hidden></p>
			<p class="wc-console-muted"><?php esc_html_e( 'Confirming declares that the person is 18 or over.', 'waitcast' ); ?></p>
			<p class="wc-console-access-error" data-wc-access="error" role="alert"></p>
			<div class="wc-console-actions">
				<button type="submit" class="wc-btn wc-btn-primary" data-wc-access="send">
					<?php echo Icons::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Confirm entry', 'waitcast' ); ?></span>
				</button>
				<button type="button" class="wc-btn wc-btn-neutral" data-wc-access="close"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
			</div>
		</form>
		<p class="wc-console-issued" data-wc-access="done" role="status" hidden></p>
	</section>

	<dialog class="wc-console-dialog" data-wc-console="close-dialog" aria-labelledby="wc-console-close-title" aria-describedby="wc-console-close-counts">
		<h2 id="wc-console-close-title">
			<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span data-wc-field="close-title"></span>
		</h2>
		<fieldset class="wc-console-close-queues" data-wc-console="close-queues" hidden>
			<legend data-wc-field="close-which"><?php esc_html_e( 'Which queue', 'waitcast' ); ?></legend>
			<div data-wc-console="close-queue-list"></div>
		</fieldset>
		<p class="wc-console-close-counts" id="wc-console-close-counts" data-wc-field="close-counts"></p>
		<p class="wc-console-muted" data-wc-close-for="location">
			<?php
			printf(
				/* translators: %d: seconds. */
				esc_html__( 'Issuing and calling stop at once at this location. For %d seconds you can undo it.', 'waitcast' ),
				(int) DayClose::UNDO_SECONDS
			);
			?>
		</p>
		<p class="wc-console-muted" data-wc-close-for="queue" data-wc-field="close-queue-note">
			<?php
			printf(
				/* translators: %d: seconds. */
				esc_html__( 'Issuing and calling stop at once for this queue. For %d seconds you can undo it.', 'waitcast' ),
				(int) DayClose::UNDO_SECONDS
			);
			?>
		</p>
		<fieldset class="wc-console-close-modes">
			<legend><?php esc_html_e( 'Tickets still waiting', 'waitcast' ); ?></legend>
			<label>
				<input type="radio" name="wc-console-close-mode" value="<?php echo esc_attr( Locations::LEFTOVER_DISCARD ); ?>" data-wc-close-mode>
				<span><strong><?php esc_html_e( 'Discard', 'waitcast' ); ?></strong> <span class="wc-console-muted"><?php esc_html_e( 'They are marked unattended.', 'waitcast' ); ?></span></span>
			</label>
			<label>
				<input type="radio" name="wc-console-close-mode" value="<?php echo esc_attr( Locations::LEFTOVER_CARRY ); ?>" data-wc-close-mode>
				<span><strong><?php esc_html_e( 'Carry to the next open day', 'waitcast' ); ?></strong> <span class="wc-console-muted"><?php esc_html_e( 'They keep their code and are called first that day.', 'waitcast' ); ?></span></span>
			</label>
		</fieldset>
		<p class="wc-console-close-refused" data-wc-field="close-refused" role="alert" hidden></p>
		<div class="wc-console-actions">
			<button type="button" class="wc-btn wc-btn-caution wc-console-hold" data-wc-hold aria-describedby="wc-console-close-hint">
				<?php echo Icons::svg( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Hold to close the day', 'waitcast' ); ?></span>
				<span class="wc-console-hold-bar" aria-hidden="true"><span class="wc-console-hold-fill"></span></span>
			</button>
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-action="close-cancel"><?php esc_html_e( 'Cancel', 'waitcast' ); ?></button>
		</div>
		<p class="wc-console-muted" id="wc-console-close-hint">
			<?php
			printf(
				/* translators: %d: seconds. */
				esc_html__( 'Press and hold for %d seconds, with the pointer or the Space or Enter key. Letting go early starts again.', 'waitcast' ),
				(int) ( Shortcode::HOLD_MS / 1000 )
			);
			?>
		</p>
	</dialog>

	<template data-wc-console="desk-template">
		<button type="button" class="wc-btn wc-btn-neutral wc-console-desk-choice">
			<span class="wc-console-desk-label" data-wc-field="label"></span>
			<span class="wc-console-muted" data-wc-field="where"></span>
		</button>
	</template>
	<template data-wc-console="queue-template">
		<li class="wc-console-item">
			<span class="wc-console-code" data-wc-field="code"></span>
			<span class="wc-console-item-who">
				<span class="wc-console-item-service" data-wc-field="service"></span>
				<span class="wc-console-muted" data-wc-field="name"></span>
				<span class="wc-console-muted" data-wc-field="returned" hidden></span>
				<span class="wc-console-muted" data-wc-field="reclassified" hidden><?php esc_html_e( 'reclassified', 'waitcast' ); ?></span>
			</span>
			<span class="wc-console-muted wc-console-end-text" data-wc-field="wait"></span>
		</li>
	</template>
	<template data-wc-console="absent-template">
		<li class="wc-console-item wc-console-absent-item">
			<span class="wc-console-code" data-wc-field="code"></span>
			<span class="wc-console-item-who">
				<span class="wc-console-item-service" data-wc-field="service"></span>
				<span class="wc-console-muted" data-wc-field="name"></span>
				<span class="wc-console-muted" data-wc-field="when"></span>
				<span class="wc-console-muted" data-wc-field="why" hidden></span>
			</span>
			<button type="button" class="wc-btn wc-btn-create wc-console-return wc-console-hold" data-wc-return hidden>
				<?php echo Icons::svg( 'restore' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Hold to return to queue', 'waitcast' ); ?></span>
				<span class="wc-console-hold-bar" aria-hidden="true"><span class="wc-console-hold-fill"></span></span>
			</button>
		</li>
	</template>
	<template data-wc-console="priority-icon">
		<?php echo Icons::svg( 'priority', 'wc-console-priority' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	</template>
</div>
