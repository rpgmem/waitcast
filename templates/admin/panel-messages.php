<?php
/**
 * The Message on panels section of the WaitCast page (#88, #125).
 *
 * Printed by Admin\PanelMessagesForm::render(), which hands it
 * `$panel_messages` (the panels and what each shows) and `$panel_feedback`
 * (the notice and the refusal after a redirect).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\PanelMessagesForm;
use WaitCast\Icons;
use WaitCast\Panel\Messages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{id: int, label: string, location: string, message: array{title: string, until: int}|null}> $panel_messages
 * @var array{notice: string, error: string} $panel_feedback
 */
$waitcast_post = admin_url( 'admin-post.php' );
?>
<div class="wc-section">
<h2 class="wc-admin-title wc-section-title">
	<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span><?php esc_html_e( 'Message on panels', 'waitcast' ); ?></span>
</h2>
<section class="wc-admin-card wc-panel-messages" id="waitcast-message" aria-labelledby="waitcast-message-title">
	<h2 id="waitcast-message-title">
		<?php echo Icons::svg( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Message on panels', 'waitcast' ); ?></span>
	</h2>
	<p class="description"><?php esc_html_e( 'A short announcement takes the content area of the chosen panels for the minutes you set: the media and the music pause, the chime plays once, and it leaves on its own. A new message replaces the one a panel shows; a call still takes its turn.', 'waitcast' ); ?></p>

	<?php if ( '' !== $panel_feedback['notice'] ) : ?>
		<div class="wc-admin-state is-success" role="status">
			<?php echo Icons::svg( 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<p><?php echo esc_html( $panel_feedback['notice'] ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $panel_feedback['error'] ) : ?>
		<div class="wc-admin-state is-warning" role="alert">
			<?php echo Icons::svg( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<p><?php echo esc_html( $panel_feedback['error'] ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( array() === $panel_messages ) : ?>
		<p><?php esc_html_e( 'No panel is paired yet.', 'waitcast' ); ?></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>" class="wc-panel-message-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( PanelMessagesForm::SEND_ACTION ); ?>">
			<?php wp_nonce_field( PanelMessagesForm::SEND_ACTION ); ?>
			<fieldset class="wc-admin-field">
				<legend><?php esc_html_e( 'Panels', 'waitcast' ); ?></legend>
				<ul class="wc-panel-message-list">
					<?php foreach ( $panel_messages as $waitcast_panel ) : ?>
						<li>
							<label>
								<input type="checkbox" name="panels[]" value="<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>">
								<?php
								/* translators: 1: a panel's name, 2: its location. */
								echo esc_html( sprintf( __( '%1$s (%2$s)', 'waitcast' ), $waitcast_panel['label'], $waitcast_panel['location'] ) );
								?>
							</label>
							<?php if ( null !== $waitcast_panel['message'] ) : ?>
								<span class="wc-panel-message-now">
									<?php
									/* translators: 1: a message's title, 2: a time. */
									echo esc_html( sprintf( __( 'Showing "%1$s" until %2$s', 'waitcast' ), $waitcast_panel['message']['title'], wp_date( (string) get_option( 'time_format' ), $waitcast_panel['message']['until'] ) ) );
									?>
								</span>
								<button type="submit" class="wc-btn wc-btn-caution" form="waitcast-message-end-<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>">
									<?php echo Icons::svg( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
									<span><?php esc_html_e( 'End now', 'waitcast' ); ?></span>
								</button>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</fieldset>
			<div class="wc-admin-field">
				<label for="waitcast-message-title-field"><?php esc_html_e( 'Title', 'waitcast' ); ?></label>
				<input type="text" id="waitcast-message-title-field" name="title" maxlength="<?php echo esc_attr( (string) Messages::TITLE_MAX ); ?>" required>
			</div>
			<div class="wc-admin-field">
				<label for="waitcast-message-body"><?php esc_html_e( 'Text', 'waitcast' ); ?></label>
				<textarea id="waitcast-message-body" name="body" rows="3" maxlength="<?php echo esc_attr( (string) Messages::BODY_MAX ); ?>"></textarea>
			</div>
			<div class="wc-admin-field">
				<label for="waitcast-message-minutes"><?php esc_html_e( 'Minutes on screen', 'waitcast' ); ?></label>
				<input type="number" id="waitcast-message-minutes" name="minutes" value="5" min="<?php echo esc_attr( (string) Messages::MINUTES_MIN ); ?>" max="<?php echo esc_attr( (string) Messages::MINUTES_MAX ); ?>" required>
			</div>
			<p>
				<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
					<?php echo Icons::svg( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Send now', 'waitcast' ); ?></span>
				</button>
			</p>
		</form>
		<?php foreach ( $panel_messages as $waitcast_panel ) : ?>
			<?php if ( null !== $waitcast_panel['message'] ) : ?>
				<form method="post" action="<?php echo esc_url( $waitcast_post ); ?>" class="wc-hidden-form" id="waitcast-message-end-<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( PanelMessagesForm::END_ACTION ); ?>">
					<input type="hidden" name="panel" value="<?php echo esc_attr( (string) $waitcast_panel['id'] ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( PanelMessagesForm::END_ACTION ) ); ?>">
				</form>
			<?php endif; ?>
		<?php endforeach; ?>
	<?php endif; ?>
</section>
</div>
