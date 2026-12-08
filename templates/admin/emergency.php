<?php
/**
 * The Emergency notice section of the WaitCast page (#215).
 *
 * Printed by Admin\EmergencyForm::render(), which hands it
 * `$emergency_locations` (the active locations, id => name),
 * `$emergency_live` (the notices showing now) and `$emergency_feedback`
 * (the notice and the refusal after a redirect).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\EmergencyForm;
use WaitCast\Icons;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array<int, string> $emergency_locations
 * @var list<array{scope: int, where: string, level: string, label: string, title: string, until: int}> $emergency_live
 * @var array{notice: string, error: string} $emergency_feedback
 */
$waitcast_post = admin_url( 'admin-post.php' );
?>
<div class="wc-section">
<h2 class="wc-admin-title wc-section-title">
	<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span><?php esc_html_e( 'Emergency notice', 'waitcast' ); ?></span>
</h2>

<?php if ( '' !== $emergency_feedback['notice'] ) : ?>
	<div class="wc-admin-state is-success" role="status">
		<?php echo Icons::svg( 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $emergency_feedback['notice'] ); ?></p>
	</div>
<?php endif; ?>
<?php if ( '' !== $emergency_feedback['error'] ) : ?>
	<div class="wc-admin-state is-warning" role="alert">
		<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p><?php echo esc_html( $emergency_feedback['error'] ); ?></p>
	</div>
<?php endif; ?>

<?php if ( array() !== $emergency_live ) : ?>
	<section class="wc-admin-card wc-emergency-live" aria-labelledby="waitcast-emergency-live-title">
		<h2 id="waitcast-emergency-live-title">
			<?php echo Icons::svg( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Showing now', 'waitcast' ); ?></span>
		</h2>
		<ul class="wc-emergency-list">
			<?php foreach ( $emergency_live as $waitcast_notice ) : ?>
				<li>
					<span class="wc-emergency-level is-level-<?php echo esc_attr( $waitcast_notice['level'] ); ?>"><?php echo esc_html( $waitcast_notice['label'] ); ?></span>
					<span>
						<?php
						/* translators: 1: where a notice shows (a location, or every location), 2: its title, 3: a time. */
						echo esc_html( sprintf( __( '%1$s: "%2$s" until %3$s', 'waitcast' ), $waitcast_notice['where'], $waitcast_notice['title'], wp_date( (string) get_option( 'time_format' ), $waitcast_notice['until'] ) ) );
						?>
					</span>
					<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( EmergencyForm::END_ACTION ); ?>">
						<input type="hidden" name="scope" value="<?php echo esc_attr( (string) $waitcast_notice['scope'] ); ?>">
						<?php wp_nonce_field( EmergencyForm::END_ACTION ); ?>
						<button type="submit" class="wc-btn wc-btn-caution">
							<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'End now', 'waitcast' ); ?></span>
						</button>
					</form>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>

<section class="wc-admin-card" aria-labelledby="waitcast-emergency-title">
	<h2 id="waitcast-emergency-title">
		<?php echo Icons::svg( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Send a notice', 'waitcast' ); ?></span>
	</h2>
	<p class="description"><?php esc_html_e( 'An emergency notice takes the whole screen of every panel of the location, panels paired while it lasts included, for the minutes you set, in the colour of its level; the media and the music pause. A new notice replaces the one of the same place. It is a public screen: write no names.', 'waitcast' ); ?></p>

	<?php if ( array() === $emergency_locations ) : ?>
		<p><?php esc_html_e( 'No location is active yet.', 'waitcast' ); ?></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( EmergencyForm::SEND_ACTION ); ?>">
			<?php wp_nonce_field( EmergencyForm::SEND_ACTION ); ?>
			<div class="wc-admin-field">
				<label for="waitcast-emergency-location"><?php esc_html_e( 'Where', 'waitcast' ); ?></label>
				<select id="waitcast-emergency-location" name="location" required>
					<option value=""><?php esc_html_e( 'Choose…', 'waitcast' ); ?></option>
					<option value="<?php echo esc_attr( (string) Emergency::EVERYWHERE ); ?>"><?php esc_html_e( 'Every location', 'waitcast' ); ?></option>
					<?php foreach ( $emergency_locations as $waitcast_id => $waitcast_name ) : ?>
						<option value="<?php echo esc_attr( (string) $waitcast_id ); ?>"><?php echo esc_html( $waitcast_name ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<fieldset class="wc-admin-field wc-emergency-levels">
				<legend><?php esc_html_e( 'Level', 'waitcast' ); ?></legend>
				<p class="description"><?php esc_html_e( 'The levels follow the Civil Defence colour scale, which people already read as risk. Pick the one that matches what is happening: the colour and the name show on the panels, and the level decides its alert tone, how often it plays and whether calls go quiet. Listen plays a level\'s tone here, as the panels will.', 'waitcast' ); ?></p>
				<?php foreach ( Emergency::levels() as $waitcast_slug => $waitcast_level ) : ?>
					<label class="wc-emergency-choice">
						<input type="radio" name="level" value="<?php echo esc_attr( $waitcast_slug ); ?>" required>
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
			<div class="wc-admin-field">
				<label for="waitcast-emergency-title-field"><?php esc_html_e( 'Title', 'waitcast' ); ?></label>
				<input type="text" id="waitcast-emergency-title-field" name="title" maxlength="<?php echo esc_attr( (string) Messages::TITLE_MAX ); ?>" required>
			</div>
			<div class="wc-admin-field">
				<label for="waitcast-emergency-body"><?php esc_html_e( 'Text', 'waitcast' ); ?></label>
				<textarea id="waitcast-emergency-body" name="body" rows="3" maxlength="<?php echo esc_attr( (string) Messages::BODY_MAX ); ?>"></textarea>
			</div>
			<div class="wc-admin-field">
				<label for="waitcast-emergency-minutes"><?php esc_html_e( 'Minutes on screen', 'waitcast' ); ?></label>
				<input type="number" id="waitcast-emergency-minutes" name="minutes" value="15" min="<?php echo esc_attr( (string) Messages::MINUTES_MIN ); ?>" max="<?php echo esc_attr( (string) Messages::MINUTES_MAX ); ?>" required>
			</div>
			<p>
				<button type="submit" class="wc-btn wc-btn-caution wc-btn-inline">
					<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Send the emergency notice', 'waitcast' ); ?></span>
				</button>
			</p>
		</form>
	<?php endif; ?>
</section>
</div>
