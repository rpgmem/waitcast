<?php
/**
 * Settings → WaitCast.
 *
 * Printed by Admin\SettingsPage::render(), which hands it `$settings` (the
 * stored settings) and `$status` (where the encryption secret comes from).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\SettingsPage;
use WaitCast\Icons;
use WaitCast\Privacy\Encryption;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{seen_interval: int, issue_rate: int, panel_names: bool} $settings
 * @var array{own: bool, previous: bool, ignored: list<string>}     $status
 */
$waitcast_state = SettingsPage::keyState( $status );
$waitcast_name  = Settings::OPTION;
?>
<div class="wrap waitcast-admin">
	<h1 class="wc-admin-title">
		<?php echo Icons::svg( 'settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'WaitCast settings', 'waitcast' ); ?></span>
	</h1>

	<div class="wc-admin-layout">
		<div class="wc-admin-main">
			<form id="waitcast-settings" class="wc-admin-card" method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( SettingsPage::SLUG ); ?>
				<h2>
					<?php echo Icons::svg( 'gauge' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Devices and issuing', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-field">
					<label for="waitcast-seen-interval"><?php esc_html_e( 'Device health interval (seconds)', 'waitcast' ); ?></label>
					<input id="waitcast-seen-interval" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[seen_interval]" value="<?php echo esc_attr( (string) $settings['seen_interval'] ); ?>" min="<?php echo esc_attr( (string) Settings::SEEN_INTERVAL_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::SEEN_INTERVAL_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'How often a device\'s "last seen" time is written. A device counts as online while it was seen within twice this time. From %1$d to %2$d.', 'waitcast' ), Settings::SEEN_INTERVAL_MIN, Settings::SEEN_INTERVAL_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<label for="waitcast-issue-rate"><?php esc_html_e( 'Tickets per minute per issuer', 'waitcast' ); ?></label>
					<input id="waitcast-issue-rate" class="small-text" type="number" required name="<?php echo esc_attr( $waitcast_name ); ?>[issue_rate]" value="<?php echo esc_attr( (string) $settings['issue_rate'] ); ?>" min="<?php echo esc_attr( (string) Settings::ISSUE_RATE_MIN ); ?>" max="<?php echo esc_attr( (string) Settings::ISSUE_RATE_MAX ); ?>" step="1">
					<p class="description">
						<?php
						/* translators: 1: lowest value, 2: highest value. */
						echo esc_html( sprintf( __( 'The most attempts one issuer may make in a minute; a refused attempt counts too. From %1$d to %2$d.', 'waitcast' ), Settings::ISSUE_RATE_MIN, Settings::ISSUE_RATE_MAX ) );
						?>
					</p>
				</div>
				<div class="wc-admin-field">
					<input type="hidden" name="<?php echo esc_attr( $waitcast_name ); ?>[panel_names]" value="0">
					<label for="waitcast-panel-names">
						<input id="waitcast-panel-names" type="checkbox" name="<?php echo esc_attr( $waitcast_name ); ?>[panel_names]" value="1" <?php checked( $settings['panel_names'] ); ?>>
						<?php esc_html_e( 'Show names on panels', 'waitcast' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Panels show the ticket only. On, they also show the first name and the initials of the surnames ("Maria S. O."). Each panel can say otherwise.', 'waitcast' ); ?></p>
				</div>
			</form>

			<section class="wc-admin-card" aria-labelledby="waitcast-key-title">
				<h2 id="waitcast-key-title">
					<?php echo Icons::svg( 'encryption' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Encryption key', 'waitcast' ); ?></span>
				</h2>
				<div class="wc-admin-state is-<?php echo esc_attr( $waitcast_state['level'] ); ?>" data-wc-key-state>
					<?php echo Icons::svg( 'success' === $waitcast_state['level'] ? 'success' : 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<div>
						<?php foreach ( $waitcast_state['lines'] as $waitcast_line ) : ?>
							<p><?php echo esc_html( $waitcast_line ); ?></p>
						<?php endforeach; ?>
					</div>
				</div>

				<h3><?php esc_html_e( 'A new key', 'waitcast' ); ?></h3>
				<p><?php esc_html_e( 'This line is made in your browser and never sent to the site. Copy it into wp-config.php, above the line that says "That\'s all, stop editing!".', 'waitcast' ); ?></p>
				<label class="screen-reader-text" for="waitcast-key-line"><?php esc_html_e( 'A line to paste into wp-config.php', 'waitcast' ); ?></label>
				<textarea id="waitcast-key-line" class="wc-admin-code" rows="2" readonly spellcheck="false" data-wc-key-line></textarea>
				<div class="wc-admin-actions">
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-key-copy>
						<?php echo Icons::svg( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Copy', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-key-generate>
						<?php echo Icons::svg( 'sync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Generate another', 'waitcast' ); ?></span>
					</button>
					<span class="wc-admin-note" data-wc-key-note role="status"></span>
				</div>

				<h3><?php esc_html_e( 'Rotating the key', 'waitcast' ); ?></h3>
				<ol class="wc-admin-steps">
					<li>
						<?php
						/* translators: 1: the key's constant, 2: the previous key's constant. */
						echo esc_html( sprintf( __( 'In wp-config.php, rename %1$s to %2$s, keeping its value.', 'waitcast' ), Encryption::KEY_CONSTANT, Encryption::PREVIOUS_CONSTANT ) );
						?>
					</li>
					<li>
						<?php
						/* translators: %s: the key's constant. */
						echo esc_html( sprintf( __( 'Add a new %s with the line above.', 'waitcast' ), Encryption::KEY_CONSTANT ) );
						?>
					</li>
					<li>
						<?php
						/* translators: %s: the previous key's constant. */
						echo esc_html( sprintf( __( 'After 30 days, when the last ticket written with the old key is gone, remove %s.', 'waitcast' ), Encryption::PREVIOUS_CONSTANT ) );
						?>
					</li>
				</ol>
				<p class="description"><?php esc_html_e( 'No migration is needed: a ticket lives 30 days, and names are read with the current key, then the previous one, then the salt. Moving from the salt to an own key needs only step 2. Keep the key somewhere safe: without it, the names of the last 30 days cannot be read.', 'waitcast' ); ?></p>
			</section>
		</div>

		<aside class="wc-admin-side">
			<div class="wc-admin-card">
				<button type="submit" form="waitcast-settings" class="wc-btn wc-btn-primary">
					<?php echo Icons::svg( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save settings', 'waitcast' ); ?></span>
				</button>
			</div>
		</aside>
	</div>
</div>
