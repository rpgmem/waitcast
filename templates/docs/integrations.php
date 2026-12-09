<?php
/**
 * Documentation topic: external services.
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
<p><?php esc_html_e( 'Another system can manage what the panels show: add and remove content, set its schedule and panels, read and change each panel\'s configuration, watch the devices, and send messages to the panels, or emergency notices with the role made for them. Everything still happens in WaitCast and is kept here; the other system only reads and sends commands, and every rule of these screens applies to it too.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'To give a service access:', 'waitcast' ); ?></p>
<ol>
	<li><?php esc_html_e( 'Create a WordPress account for that service alone, never a person\'s account and never an administrator.', 'waitcast' ); ?></li>
	<li><?php esc_html_e( 'Give it the role WaitCast - Integration. Choose WaitCast - Integration - Emergencies only for a service that must send emergency notices, since an emergency takes over every panel it reaches.', 'waitcast' ); ?></li>
	<li><?php esc_html_e( 'On that account\'s profile, under Application Passwords, add one named after the service and copy it into the service. WordPress shows it once.', 'waitcast' ); ?></li>
	<li><?php esc_html_e( 'When the service is retired, or the password may have leaked, revoke that password on the same profile. The service loses access at once and nothing else changes.', 'waitcast' ); ?></li>
</ol>
<p><?php esc_html_e( 'What a service sends shows under On the air now in Alerts, like any other message or notice, and can be ended there too.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Application Passwords work only on a site served over HTTPS. The profile shows when each password was last used.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The routes a service may rely on, with what each takes and answers, are documented in docs/api.md, in the plugin\'s repository. Any other route serves WaitCast\'s own screens and devices and may change.', 'waitcast' ); ?></p>
