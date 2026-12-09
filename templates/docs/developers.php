<?php
/**
 * Documentation topic: for developers.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p><?php esc_html_e( 'Filters:', 'waitcast' ); ?></p>
<ul class="wc-docs-hooks">
	<li><code>waitcast_panel_layouts</code> <?php esc_html_e( 'adds a panel layout: its id => a template file.', 'waitcast' ); ?></li>
	<li><code>waitcast_call_phrases</code> <?php esc_html_e( 'changes the phrases a panel speaks.', 'waitcast' ); ?></li>
	<li><code>waitcast_panel_chime</code> <?php esc_html_e( 'changes the chime\'s address, which must be on this site.', 'waitcast' ); ?></li>
	<li><code>waitcast_panel_message_panels</code>, <code>waitcast_send_panel_message</code> <?php esc_html_e( 'let another plugin list the panels and send them a message, for a user who may manage content. The contract is documented in docs/panel-messages.md, in the plugin\'s repository.', 'waitcast' ); ?></li>
	<li><code>waitcast_devices_require_https</code> <?php esc_html_e( 'turns off the HTTPS requirement for devices; it is on unless the environment type is local. Without HTTPS, anyone on the network can read a device\'s key and change what a panel shows.', 'waitcast' ); ?></li>
	<li><code>waitcast_github_updater_enabled</code>, <code>waitcast_github_updater_repo</code> <?php esc_html_e( 'switch off or redirect the updates from GitHub.', 'waitcast' ); ?></li>
</ul>
<p><?php esc_html_e( 'Actions:', 'waitcast' ); ?></p>
<ul class="wc-docs-hooks">
	<li><code>waitcast_register_booking_sources</code> <?php esc_html_e( 'registers a plugin\'s bookings as a source of tickets: its calendars, how a scanned code names a booking, and what to do when that person is served. A booking that names the person\'s account gives the ticket its notices on the app. The contract is documented in docs/bookings.md, in the plugin\'s repository.', 'waitcast' ); ?></li>
</ul>
<p><?php esc_html_e( 'The REST routes are under waitcast/v1. A device authenticates with its token; the console and the content screen with the WordPress sign-in and the REST nonce; an external service with an Application Password, as Integrations explains.', 'waitcast' ); ?></p>
