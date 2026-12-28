<?php
/**
 * WaitCast → Operator console (#127).
 *
 * Printed by Admin\ConsolePage::render(), which hands it the Site PWA `$app`
 * address (empty without that plugin), the published `$pages` holding the
 * shortcode, the `$shortcode` itself and the `$users`, `$locations` and
 * `$docs` addresses the steps link to (empty when the user may not open them),
 * then the console's two settings, `$reasons` and `$wake`, which only
 * `manage_options` saves (#547, #566).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\SettingsPage;
use WaitCast\Icons;
use WaitCast\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var string $app
 * @var list<array{title: string, url: string, edit: string}> $pages
 * @var string $shortcode
 * @var string $users
 * @var string $locations
 * @var string $docs
 * @var bool   $wake Whether consoles show the new-ticket alert (#547).
 * @var list<array{id: string, label: string}> $reasons The pause reasons (#202), here since #566.
 * @var list<array{id: string, label: string}> $forward The forward reasons (#741), none by default.
 * @var bool   $can_save Whether this account may change it (`options.php` asks `manage_options`).
 */
$waitcast_icon    = static fn( string $name ): string => Icons::svg( $name );
$waitcast_copy    = static function ( string $text ) use ( $waitcast_icon ): void {
	?>
	<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-copy="<?php echo esc_attr( $text ); ?>" data-wc-copied="<?php esc_attr_e( 'Copied', 'waitcast' ); ?>">
		<?php echo $waitcast_icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span data-wc-copy-label><?php esc_html_e( 'Copy', 'waitcast' ); ?></span>
	</button>
	<?php
};
$waitcast_address = static function ( string $title, string $url, string $note, string $edit ) use ( $waitcast_icon, $waitcast_copy ): void {
	?>
	<div class="wc-console-address">
		<div class="wc-console-address-text">
			<p class="wc-console-address-title">
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php if ( '' !== $note ) : ?>
					<span class="wc-admin-badge is-success"><?php echo esc_html( $note ); ?></span>
				<?php endif; ?>
			</p>
			<p><code class="wc-console-url"><?php echo esc_html( $url ); ?></code></p>
			<p class="wc-admin-console-actions">
				<?php $waitcast_copy( $url ); ?>
				<a class="wc-btn wc-btn-neutral wc-btn-inline" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">
					<?php echo $waitcast_icon( 'external' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php echo esc_html_x( 'Open', 'go to an address', 'waitcast' ); ?></span>
				</a>
				<?php if ( '' !== $edit ) : ?>
					<a class="wc-btn wc-btn-neutral wc-btn-inline" href="<?php echo esc_url( $edit ); ?>">
						<?php echo $waitcast_icon( 'edit' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						<span><?php esc_html_e( 'Edit page', 'waitcast' ); ?></span>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<div class="wc-pair-qr wc-console-qr" data-wc-qr="<?php echo esc_attr( $url ); ?>" role="img" aria-label="<?php esc_attr_e( 'QR code of the address', 'waitcast' ); ?>"></div>
	</div>
	<?php
};
?>
<div class="wc-section wc-console">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'user' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Operator console', 'waitcast' ); ?></span>
	</h2>

	<section class="wc-admin-card" aria-labelledby="waitcast-console-where">
		<h2 id="waitcast-console-where">
			<?php echo $waitcast_icon( 'link' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Where operators open it', 'waitcast' ); ?></span>
		</h2>
		<p><?php esc_html_e( 'Hand this address to the operators, or show its QR code to a phone or tablet at the desk. They sign in with their own account.', 'waitcast' ); ?></p>
		<?php
		if ( '' !== $app ) {
			$waitcast_address( __( 'In the Site PWA app', 'waitcast' ), $app, __( 'Recommended', 'waitcast' ), '' );
		}
		foreach ( $pages as $waitcast_page ) {
			$waitcast_address( $waitcast_page['title'], $waitcast_page['url'], '', $waitcast_page['edit'] );
		}
		?>
		<?php if ( array() === $pages ) : ?>
			<p><?php esc_html_e( 'No published page holds the console yet. Place the shortcode below on a page and publish it, and its address shows here.', 'waitcast' ); ?></p>
		<?php endif; ?>
	</section>

	<section class="wc-admin-card" aria-labelledby="waitcast-console-shortcode">
		<h2 id="waitcast-console-shortcode">
			<?php echo $waitcast_icon( 'code' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Place it on a page', 'waitcast' ); ?></span>
		</h2>
		<p class="wc-admin-console-actions">
			<code class="wc-console-url"><?php echo esc_html( $shortcode ); ?></code>
			<?php $waitcast_copy( $shortcode ); ?>
		</p>
		<p><?php esc_html_e( 'Add a Shortcode block with it to any page and publish. The page can be public: someone signed out is asked to sign in, and an account without the operator role is told so.', 'waitcast' ); ?></p>
	</section>

	<section class="wc-admin-card" aria-labelledby="waitcast-console-steps">
		<h2 id="waitcast-console-steps">
			<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Setting up an operator', 'waitcast' ); ?></span>
		</h2>
		<ol class="wc-console-steps">
			<li>
				<?php esc_html_e( 'Give the person\'s account the role "WaitCast - Operator".', 'waitcast' ); ?>
				<?php if ( '' !== $users ) : ?>
					<a href="<?php echo esc_url( $users ); ?>"><?php esc_html_e( 'Users', 'waitcast' ); ?></a>
				<?php endif; ?>
			</li>
			<li>
				<?php esc_html_e( 'Make sure the location has a desk for them, serving the right queues.', 'waitcast' ); ?>
				<?php if ( '' !== $locations ) : ?>
					<a href="<?php echo esc_url( $locations ); ?>"><?php esc_html_e( 'Locations', 'waitcast' ); ?></a>
				<?php endif; ?>
			</li>
			<li><?php esc_html_e( 'At the desk, open the address above, sign in and choose the desk. It stays theirs until the end of the day or until they end the shift.', 'waitcast' ); ?></li>
		</ol>
		<?php if ( '' !== $docs ) : ?>
			<p><a href="<?php echo esc_url( $docs . '#waitcast-doc-console' ); ?>"><?php esc_html_e( 'Read more about the console', 'waitcast' ); ?></a></p>
		<?php endif; ?>
	</section>

	<h2 class="wc-settings-group" id="waitcast-console-settings">
		<?php echo $waitcast_icon( 'settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Console settings', 'waitcast' ); ?></span>
	</h2>
	<?php
	// Outside WordPress's Settings menu, the Settings API's notices are the
	// screen's to print (#64), the refused pause list's among them.
	settings_errors();
	?>
	<form class="wc-admin-stack" method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
		<?php
		if ( $can_save ) {
			settings_fields( SettingsPage::GROUP );
		}
		?>
		<section class="wc-admin-card" aria-labelledby="waitcast-console-pause">
			<h2 id="waitcast-console-pause">
				<?php echo $waitcast_icon( 'user-clock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Pause reasons', 'waitcast' ); ?></span>
			</h2>
			<div class="wc-admin-field">
				<label for="waitcast-pause-reasons"><?php esc_html_e( 'Reasons an operator picks on Pause', 'waitcast' ); ?></label>
				<textarea id="waitcast-pause-reasons" class="large-text" rows="6" required name="<?php echo esc_attr( Settings::OPTION ); ?>[pause_reasons]" <?php disabled( ! $can_save ); ?>><?php echo esc_textarea( implode( "\n", array_column( $reasons, 'label' ) ) ); ?></textarea>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: how many reasons at most, 2: how many characters at most. */
							__( 'One per line, in the order the console shows them; at most %1$d, of up to %2$d characters each. Each pause keeps the reason as it was named, so renaming a line leaves earlier pauses under the old name.', 'waitcast' ),
							Settings::PAUSE_REASONS_MAX,
							Settings::PAUSE_REASON_MAX
						)
					);
					?>
				</p>
			</div>
		</section>

		<section class="wc-admin-card" aria-labelledby="waitcast-console-forward">
			<h2 id="waitcast-console-forward">
				<?php echo $waitcast_icon( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Forward reasons', 'waitcast' ); ?></span>
			</h2>
			<div class="wc-admin-field">
				<label for="waitcast-forward-reasons"><?php esc_html_e( 'Reasons an operator may give on Forward', 'waitcast' ); ?></label>
				<textarea id="waitcast-forward-reasons" class="large-text" rows="5" name="<?php echo esc_attr( Settings::OPTION ); ?>[forward_reasons]" <?php disabled( ! $can_save ); ?>><?php echo esc_textarea( implode( "\n", array_column( $forward, 'label' ) ) ); ?></textarea>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: how many reasons at most, 2: how many characters at most. */
							__( 'One per line, such as Missing document; at most %1$d, of up to %2$d characters each. The next desk sees the reason with the ticket, and the reports count forwards by reason. Empty, Forward asks for none. There is no free text, so no personal detail is written here.', 'waitcast' ),
							Settings::FORWARD_REASONS_MAX,
							Settings::PAUSE_REASON_MAX
						)
					);
					?>
				</p>
			</div>
		</section>

		<section class="wc-admin-card" aria-labelledby="waitcast-console-wake">
			<h2 id="waitcast-console-wake">
				<?php echo $waitcast_icon( 'bell' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'New-ticket alert', 'waitcast' ); ?></span>
			</h2>
			<p><?php esc_html_e( 'When a panel shows its new-ticket alert, the consoles of the desks that serve the ticket\'s queue can show it too, with the same sound, for 10 seconds or until a ticket is called. The operator who forwarded the ticket is not told.', 'waitcast' ); ?></p>
			<input type="hidden" name="<?php echo esc_attr( Settings::OPTION ); ?>[console_wake]" value="0">
			<label class="wc-toggle" for="waitcast-console-wake-on">
				<input id="waitcast-console-wake-on" type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[console_wake]" value="1" <?php checked( $wake ); ?> <?php disabled( ! $can_save ); ?>>
				<span class="wc-toggle-track" aria-hidden="true"></span>
				<span class="wc-toggle-label"><?php esc_html_e( 'Show the new-ticket alert on consoles', 'waitcast' ); ?></span>
			</label>
		</section>

		<?php if ( $can_save ) : ?>
			<p>
				<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
					<?php echo $waitcast_icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Save changes', 'waitcast' ); ?></span>
				</button>
			</p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Only an administrator can change these settings.', 'waitcast' ); ?></p>
		<?php endif; ?>
	</form>
</div>
