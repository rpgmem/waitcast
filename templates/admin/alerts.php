<?php
/**
 * The Alerts section of the WaitCast page (#286).
 *
 * Printed by Admin\AlertsPage::render(), which hands it `$alerts_kinds`
 * (the kinds the user may send), `$alerts_live` (what is on the air now),
 * `$alerts_tree` (the locations and their panels), `$alerts_recent` (the
 * alerts sent last) and `$alerts_message` (the notice and the refusal after a
 * redirect). Every part works without JavaScript; `admin-alerts.js` adds the
 * kind switch, the tree, the preview, the confirmation and Use again.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\AlertsPage;
use WaitCast\Icons;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<string> $alerts_kinds
 * @var list<array{kind: string, id: string, level: string, label: string, title: string, where: list<string>, until: int, can_end: bool}> $alerts_live
 * @var list<array{id: int, name: string, panels: list<array{id: int, label: string}>}> $alerts_tree
 * @var list<array{kind: string, level: string, title: string, body: string, sent: int}> $alerts_recent
 * @var array{notice: string, error: string} $alerts_message
 */
$waitcast_post      = admin_url( 'admin-post.php' );
$waitcast_emergency = in_array( AlertsPage::EMERGENCY, $alerts_kinds, true );
$waitcast_kind      = $alerts_kinds[0];
$waitcast_minutes   = array();
foreach ( AlertsPage::PRESETS as $waitcast_for => $waitcast_values ) {
	if ( in_array( $waitcast_for, $alerts_kinds, true ) ) {
		foreach ( $waitcast_values as $waitcast_value ) {
			$waitcast_minutes[ $waitcast_value ][] = $waitcast_for;
		}
	}
}
ksort( $waitcast_minutes );
$waitcast_default = AlertsPage::PRESETS[ $waitcast_kind ][0];
$waitcast_time    = (string) get_option( 'time_format' );
$waitcast_names   = array(
	AlertsPage::MESSAGE   => __( 'Message', 'waitcast' ),
	AlertsPage::EMERGENCY => __( 'Emergency', 'waitcast' ),
);
?>
<div class="wc-section wc-alerts">
<h2 class="wc-admin-title wc-section-title">
	<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span><?php esc_html_e( 'Alerts', 'waitcast' ); ?></span>
</h2>
<p class="description wc-alerts-intro"><?php esc_html_e( 'Use alerts sparingly: one that shows too often stops being read. A message is for a passing announcement; an emergency notice only for a real risk.', 'waitcast' ); ?></p>

<?php if ( '' !== $alerts_message['notice'] ) : ?>
	<div class="wc-admin-state is-success" role="status">
		<?php echo Icons::svg( 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $alerts_message['notice'] ); ?></p>
	</div>
<?php endif; ?>
<?php if ( '' !== $alerts_message['error'] ) : ?>
	<div class="wc-admin-state is-warning" role="alert">
		<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $alerts_message['error'] ); ?></p>
	</div>
<?php endif; ?>

<?php if ( array() !== $alerts_live ) : ?>
	<section class="wc-admin-card wc-alerts-live" aria-labelledby="waitcast-alerts-live-title">
		<h2 id="waitcast-alerts-live-title">
			<?php echo Icons::svg( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'On the air now', 'waitcast' ); ?></span>
		</h2>
		<ul class="wc-alerts-list">
			<?php foreach ( $alerts_live as $waitcast_row ) : ?>
				<li>
					<span class="wc-emergency-level <?php echo esc_attr( AlertsPage::MESSAGE === $waitcast_row['kind'] ? 'is-message' : 'is-level-' . $waitcast_row['level'] ); ?>"><?php echo esc_html( $waitcast_row['label'] ); ?></span>
					<span class="wc-alerts-what">
						<strong><?php echo esc_html( $waitcast_row['title'] ); ?></strong>
						<span>
							<?php
							/* translators: 1: where an alert shows (places separated by commas), 2: a time. */
							echo esc_html( sprintf( __( '%1$s, until %2$s', 'waitcast' ), implode( ', ', $waitcast_row['where'] ), wp_date( $waitcast_time, $waitcast_row['until'] ) ) );
							?>
						</span>
					</span>
					<?php if ( $waitcast_row['can_end'] ) : ?>
						<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( AlertsPage::END_ACTION ); ?>">
							<input type="hidden" name="kind" value="<?php echo esc_attr( $waitcast_row['kind'] ); ?>">
							<input type="hidden" name="id" value="<?php echo esc_attr( $waitcast_row['id'] ); ?>">
							<?php wp_nonce_field( AlertsPage::END_ACTION ); ?>
							<button type="submit" class="wc-btn wc-btn-caution">
								<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'End now', 'waitcast' ); ?></span>
							</button>
						</form>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>

<section class="wc-admin-card" aria-labelledby="waitcast-alerts-new-title">
	<h2 id="waitcast-alerts-new-title">
		<?php echo Icons::svg( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'New alert', 'waitcast' ); ?></span>
	</h2>

	<?php if ( array() === $alerts_tree ) : ?>
		<p><?php esc_html_e( 'No location is active yet.', 'waitcast' ); ?></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>" class="wc-alerts-form" data-wc-alerts>
			<input type="hidden" name="action" value="<?php echo esc_attr( AlertsPage::SEND_ACTION ); ?>">
			<?php wp_nonce_field( AlertsPage::SEND_ACTION ); ?>

			<fieldset class="wc-admin-field">
				<legend><?php esc_html_e( 'Kind', 'waitcast' ); ?></legend>
				<div class="wc-alerts-kinds">
					<?php if ( in_array( AlertsPage::MESSAGE, $alerts_kinds, true ) ) : ?>
						<label class="wc-alerts-kind">
							<input type="radio" name="kind" value="<?php echo esc_attr( AlertsPage::MESSAGE ); ?>" <?php checked( AlertsPage::MESSAGE, $waitcast_kind ); ?> data-wc-alerts-kind>
							<span class="wc-alerts-kind-name">
								<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<?php esc_html_e( 'Message', 'waitcast' ); ?>
							</span>
							<span class="wc-alerts-kind-text"><?php esc_html_e( 'A short announcement in the content area: the media and the music pause, the chime plays once, and a call still takes its turn.', 'waitcast' ); ?></span>
						</label>
					<?php endif; ?>
					<?php if ( $waitcast_emergency ) : ?>
						<label class="wc-alerts-kind">
							<input type="radio" name="kind" value="<?php echo esc_attr( AlertsPage::EMERGENCY ); ?>" <?php checked( AlertsPage::EMERGENCY, $waitcast_kind ); ?> data-wc-alerts-kind>
							<span class="wc-alerts-kind-name">
								<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<?php esc_html_e( 'Emergency', 'waitcast' ); ?>
							</span>
							<span class="wc-alerts-kind-text"><?php esc_html_e( 'The whole screen in the colour of its level, with its alert tone; from red up, calls go quiet on the panel.', 'waitcast' ); ?></span>
						</label>
					<?php endif; ?>
				</div>
			</fieldset>

			<fieldset class="wc-admin-field">
				<legend><?php esc_html_e( 'Where', 'waitcast' ); ?></legend>
				<ul class="wc-alerts-tree">
					<?php if ( $waitcast_emergency ) : ?>
						<li data-wc-alerts-only="<?php echo esc_attr( AlertsPage::EMERGENCY ); ?>">
							<label>
								<input type="checkbox" name="where[]" value="all" data-wc-alerts-all data-wc-alerts-label="<?php esc_attr_e( 'Every location', 'waitcast' ); ?>">
								<strong><?php esc_html_e( 'Every location', 'waitcast' ); ?></strong>
							</label>
						</li>
					<?php endif; ?>
					<?php foreach ( $alerts_tree as $waitcast_location ) : ?>
						<?php
						/* translators: 1: a location's name, 2: how many panels it has. */
						$waitcast_label = sprintf( _n( '%1$s, every panel (%2$d)', '%1$s, every panel (%2$d)', count( $waitcast_location['panels'] ), 'waitcast' ), $waitcast_location['name'], count( $waitcast_location['panels'] ) );
						?>
						<li data-wc-alerts-location>
							<label>
								<input type="checkbox" name="where[]" value="location:<?php echo esc_attr( (string) $waitcast_location['id'] ); ?>" data-wc-alerts-parent data-wc-alerts-label="<?php echo esc_attr( $waitcast_location['name'] ); ?>">
								<strong><?php echo esc_html( $waitcast_label ); ?></strong>
							</label>
							<?php if ( array() !== $waitcast_location['panels'] ) : ?>
								<ul>
									<?php foreach ( $waitcast_location['panels'] as $waitcast_panel ) : ?>
										<li>
											<label>
												<?php
												/* translators: 1: a location's name, 2: a panel's name. */
												$waitcast_named = sprintf( __( '%1$s · %2$s', 'waitcast' ), $waitcast_location['name'], $waitcast_panel['label'] );
												?>
												<input type="checkbox" name="where[]" value="panel:<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>" data-wc-alerts-child data-wc-alerts-label="<?php echo esc_attr( $waitcast_named ); ?>">
												<?php echo esc_html( $waitcast_panel['label'] ); ?>
											</label>
										</li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $waitcast_emergency ) : ?>
					<p class="description" data-wc-alerts-only="<?php echo esc_attr( AlertsPage::EMERGENCY ); ?>"><?php esc_html_e( 'An emergency notice to a location, or to every location, reaches the panels paired while it lasts too; one to single panels reaches those panels only.', 'waitcast' ); ?></p>
				<?php endif; ?>
			</fieldset>

			<p class="description wc-alerts-prompt" data-wc-alerts-prompt hidden><?php esc_html_e( 'Tick at least one location or panel to write the alert.', 'waitcast' ); ?></p>

			<div data-wc-alerts-rest>
			<?php if ( $waitcast_emergency ) : ?>
				<fieldset class="wc-admin-field wc-emergency-levels" data-wc-alerts-only="<?php echo esc_attr( AlertsPage::EMERGENCY ); ?>">
					<legend><?php esc_html_e( 'Level', 'waitcast' ); ?></legend>
					<p class="description"><?php esc_html_e( 'The levels follow the Civil Defence colour scale, which people already read as risk. Pick the one that matches what is happening: the colour and the name show on the panels, and the level decides its alert tone, how often it plays and whether calls go quiet. Listen plays a level\'s tone here, as the panels will.', 'waitcast' ); ?></p>
					<?php foreach ( Emergency::levels() as $waitcast_slug => $waitcast_level ) : ?>
						<label class="wc-emergency-choice">
							<input type="radio" name="level" value="<?php echo esc_attr( $waitcast_slug ); ?>" data-wc-alerts-level data-wc-alerts-label="<?php echo esc_attr( $waitcast_level['label'] ); ?>">
							<span class="wc-emergency-level is-level-<?php echo esc_attr( $waitcast_slug ); ?>"><?php echo esc_html( $waitcast_level['label'] ); ?></span>
							<span class="wc-emergency-meaning"><?php echo esc_html( $waitcast_level['meaning'] ); ?></span>
							<?php
							/* translators: %s: an emergency level's name. */
							$waitcast_listen = sprintf( __( 'Listen to the %s tone', 'waitcast' ), $waitcast_level['label'] );
							?>
							<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline wc-emergency-listen" data-wc-listen="<?php echo esc_attr( $waitcast_slug ); ?>" aria-label="<?php echo esc_attr( $waitcast_listen ); ?>">
								<?php echo Icons::svg( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
								<span><?php esc_html_e( 'Listen', 'waitcast' ); ?></span>
							</button>
						</label>
					<?php endforeach; ?>
				</fieldset>
			<?php endif; ?>

			<div class="wc-admin-field">
				<label for="waitcast-alerts-title"><?php esc_html_e( 'Title', 'waitcast' ); ?></label>
				<input type="text" id="waitcast-alerts-title" name="title" maxlength="<?php echo esc_attr( (string) Messages::TITLE_MAX ); ?>" required data-wc-alerts-title>
			</div>
			<div class="wc-admin-field">
				<label for="waitcast-alerts-body"><?php esc_html_e( 'Text', 'waitcast' ); ?></label>
				<textarea id="waitcast-alerts-body" name="body" rows="3" maxlength="<?php echo esc_attr( (string) Messages::BODY_MAX ); ?>" data-wc-alerts-body></textarea>
				<p class="description"><?php esc_html_e( 'It is a public screen: write no names.', 'waitcast' ); ?></p>
			</div>

			<fieldset class="wc-admin-field">
				<legend><?php esc_html_e( 'Duration', 'waitcast' ); ?></legend>
				<div class="wc-segmented">
					<?php foreach ( $waitcast_minutes as $waitcast_value => $waitcast_for ) : ?>
						<label class="wc-segmented-option" data-wc-alerts-only="<?php echo esc_attr( implode( ' ', $waitcast_for ) ); ?>">
							<?php
							$waitcast_first = array();
							foreach ( $waitcast_for as $waitcast_k ) {
								if ( AlertsPage::PRESETS[ $waitcast_k ][0] === $waitcast_value ) {
									$waitcast_first[] = $waitcast_k;
								}
							}
							?>
							<input type="radio" name="minutes" value="<?php echo esc_attr( (string) $waitcast_value ); ?>" <?php checked( $waitcast_default, $waitcast_value ); ?> data-wc-alerts-default="<?php echo esc_attr( implode( ' ', $waitcast_first ) ); ?>">
							<span class="wc-segmented-label">
								<?php
								/* translators: %d: a number of minutes. */
								echo esc_html( sprintf( __( '%d min', 'waitcast' ), $waitcast_value ) );
								?>
							</span>
						</label>
					<?php endforeach; ?>
					<label class="wc-segmented-option">
						<input type="radio" name="minutes" value="other" data-wc-alerts-other>
						<span class="wc-segmented-label"><?php esc_html_e( 'Other…', 'waitcast' ); ?></span>
					</label>
				</div>
				<p class="wc-alerts-custom" data-wc-alerts-custom>
					<label for="waitcast-alerts-minutes"><?php esc_html_e( 'Minutes on screen', 'waitcast' ); ?></label>
					<input type="number" id="waitcast-alerts-minutes" name="minutes_custom" min="<?php echo esc_attr( (string) Messages::MINUTES_MIN ); ?>" max="<?php echo esc_attr( (string) Messages::MINUTES_MAX ); ?>" value="<?php echo esc_attr( (string) $waitcast_default ); ?>">
				</p>
			</fieldset>

			<div class="wc-alerts-preview" data-wc-alerts-preview hidden>
				<p class="wc-alerts-preview-head"><?php esc_html_e( 'Preview on the panel', 'waitcast' ); ?></p>
				<div class="wc-alerts-screen" data-wc-alerts-screen>
					<span class="wc-alerts-screen-level" data-wc-alerts-show="level"></span>
					<strong data-wc-alerts-show="title"></strong>
					<span data-wc-alerts-show="body"></span>
				</div>
			</div>

			<div class="wc-alerts-confirm" data-wc-alerts-confirm hidden role="alertdialog" aria-labelledby="waitcast-alerts-confirm-title">
				<p id="waitcast-alerts-confirm-title"><strong><?php esc_html_e( 'Send this emergency notice?', 'waitcast' ); ?></strong></p>
				<dl>
					<dt><?php esc_html_e( 'Level', 'waitcast' ); ?></dt>
					<dd data-wc-alerts-sum="level"></dd>
					<dt><?php esc_html_e( 'Where', 'waitcast' ); ?></dt>
					<dd data-wc-alerts-sum="where"></dd>
					<dt><?php esc_html_e( 'Minutes on screen', 'waitcast' ); ?></dt>
					<dd data-wc-alerts-sum="minutes"></dd>
				</dl>
				<p>
					<button type="button" class="wc-btn wc-btn-danger wc-btn-inline" data-wc-alerts-yes>
						<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Send now', 'waitcast' ); ?></span>
					</button>
					<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-alerts-no>
						<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Back', 'waitcast' ); ?></span>
					</button>
				</p>
			</div>

			<p data-wc-alerts-submit>
				<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
					<?php echo Icons::svg( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span data-wc-alerts-only="<?php echo esc_attr( AlertsPage::MESSAGE ); ?>"><?php esc_html_e( 'Send message', 'waitcast' ); ?></span>
					<span data-wc-alerts-only="<?php echo esc_attr( AlertsPage::EMERGENCY ); ?>"><?php esc_html_e( 'Send emergency notice…', 'waitcast' ); ?></span>
				</button>
			</p>
			</div>
		</form>
	<?php endif; ?>
</section>

<?php if ( array() !== $alerts_recent && array() !== $alerts_tree ) : ?>
	<section class="wc-admin-card wc-alerts-recent" aria-labelledby="waitcast-alerts-recent-title" data-wc-alerts-recent hidden>
		<h2 id="waitcast-alerts-recent-title">
			<?php echo Icons::svg( 'history' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Recent', 'waitcast' ); ?></span>
		</h2>
		<ul class="wc-alerts-list">
			<?php foreach ( $alerts_recent as $waitcast_alert ) : ?>
				<li>
					<span class="wc-emergency-level <?php echo esc_attr( AlertsPage::MESSAGE === $waitcast_alert['kind'] ? 'is-message' : 'is-level-' . $waitcast_alert['level'] ); ?>"><?php echo esc_html( AlertsPage::MESSAGE === $waitcast_alert['kind'] ? $waitcast_names[ AlertsPage::MESSAGE ] : Emergency::levels()[ $waitcast_alert['level'] ]['label'] ); ?></span>
					<span class="wc-alerts-what"><strong><?php echo esc_html( $waitcast_alert['title'] ); ?></strong></span>
					<button type="button" class="wc-btn wc-btn-neutral" data-wc-alerts-reuse data-kind="<?php echo esc_attr( $waitcast_alert['kind'] ); ?>" data-level="<?php echo esc_attr( $waitcast_alert['level'] ); ?>" data-title="<?php echo esc_attr( $waitcast_alert['title'] ); ?>" data-body="<?php echo esc_attr( $waitcast_alert['body'] ); ?>">
						<?php echo Icons::svg( 'sync' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Use again', 'waitcast' ); ?></span>
					</button>
					<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( AlertsPage::FORGET_ACTION ); ?>">
						<input type="hidden" name="kind" value="<?php echo esc_attr( $waitcast_alert['kind'] ); ?>">
						<input type="hidden" name="level" value="<?php echo esc_attr( $waitcast_alert['level'] ); ?>">
						<input type="hidden" name="title" value="<?php echo esc_attr( $waitcast_alert['title'] ); ?>">
						<input type="hidden" name="body" value="<?php echo esc_attr( $waitcast_alert['body'] ); ?>">
						<?php wp_nonce_field( AlertsPage::FORGET_ACTION ); ?>
						<button type="submit" class="wc-btn wc-btn-danger">
							<?php echo Icons::svg( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
						</button>
					</form>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
</div>
