<?php
/**
 * Documentation topic: the operator's console.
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
<?php
use WaitCast\Console\Shortcode;
?>
<p>
	<?php
	printf(
		/* translators: %s: the console's shortcode. */
		esc_html__( 'Place the console on a page with the shortcode %s. Someone signed out is asked to sign in, and an account without the operator role is told so, so the page can be public.', 'waitcast' ),
		'<code>[' . esc_html( Shortcode::TAG ) . ']</code>'
	);
	?>
</p>
<p><?php esc_html_e( 'Operator console, in the Service group of the WaitCast menu, lists where operators open it: the Site PWA app screen where that plugin is active, and every published page that holds the shortcode, each with Copy and a QR code to open on the desk\'s device. It also gives the shortcode to copy and the steps to set an operator up.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The operator chooses a desk, which is theirs until the end of the day or until they end the shift. Call next takes the next ticket the desk may call. Call again repeats the call on the panel, Finish closes it as served, Absent closes it so the person issues a new one, and Forward makes it the next ticket of another service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Under the queue, the console says the calling rule of the desk\'s queues (priority first, or one priority after every so many general tickets, or set per queue when they differ) and how many desks are open.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The console also issues a ticket for someone at the desk, with the QR to follow it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'While a desk is held, the sign-in lasts until the end of the day, so a security plugin\'s forced sign-out does not interrupt the shift, and End shift signs out.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With the Site PWA plugin, the console is also a screen of the installed app, named WaitCast console under More → Operator, shown only to operators. That is the recommended way: the app has its own window, so a tab is not closed by mistake, it can lock with the device\'s screen lock, and its sessions are kept past a security plugin\'s forced sign-out. Inside the app the sign-in follows the app\'s own rule, because the app holds more than the console: choosing a desk does not change when it ends, and End shift only releases the desk and offers the desks again.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With Site PWA, a console out of sight at a desk keeps checking every 30 seconds and shows a notification when a ticket arrives while the desk\'s queue was empty. It carries the ticket and the service, never a name. The browser asks for permission the first time, and the operator can turn these off under More → Preferences → Notifications from screens.', 'waitcast' ); ?></p>
