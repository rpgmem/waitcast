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
<p><?php esc_html_e( 'The operator chooses a desk, which is theirs until the end of the day or until they end the shift. Call next takes the next ticket the desk may call. Call again repeats the call on the panel, Finish closes it as served, Absent closes it so the person issues a new one, unless the location returns absent tickets (below), and Forward makes it the next ticket of another service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A desk cannot be chosen while its location is closed by its opening hours: the console shows it disabled, reading Closed now and when the location reopens. The hour before opening, and the time from the last issue until an hour after closing, stay open, so operators can sit down before the first ticket and finish the queue, and so does any time a ticket of the location is still waiting today. A location with no opening hours is never closed, and an operator already at a desk keeps it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Where the location\'s Absent tickets on the console is See or See and return, the console lists under Absent the day\'s absent tickets the desk could serve: the code, the name shortened, the service, when it was marked absent and the returns left. With See and return, Return to queue puts a ticket back in its queue, and the list shows it waiting with where it went back, such as Back in the queue: after 1 call. The panel shows a returned ticket among the next ones like any other; its follow page shows the wait again, and a ticket tied to an account gets a notice that it is back in the queue.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Pause takes the operator off the desk without ending the shift: they pick a reason from the list set in WaitCast → Settings → General, and the desk is left free, so another operator may take it meanwhile. The console then shows the reason and how long the pause has lasted, with Resume and End shift. Resume takes the desk back when it is still free, or offers the desks to choose from when someone took it. Choosing another desk or ending the shift also ends the pause, and one left open ends with the day. A ticket being served is finished, forwarded or marked absent before a pause.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Under the queue, the console says the calling rule of the desk\'s queues (priority first, or one priority after every so many general tickets, or set per queue when they differ) and how many desks are open.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The console also issues a ticket for someone at the desk, with the QR to follow it. It asks for the person\'s full name, a first and a last name at least, as the issuer does. The ticket being served shows the full name, so the operator can confirm whom they called; the next ticket and the queue show it abbreviated.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A shift nobody ended lapses at midnight: the next day the operator chooses a desk again, the daily job closes the desk, and the wait estimate stops counting it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'While a desk is held, the sign-in lasts until the end of the day, so a security plugin\'s forced sign-out does not interrupt the shift, and End shift signs out.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With the Site PWA plugin, the console is also a screen of the installed app, named WaitCast console under More → Operator, shown only to operators. That is the recommended way: the app has its own window, so a tab is not closed by mistake, it can lock with the device\'s screen lock, and its sessions are kept past a security plugin\'s forced sign-out. Inside the app the sign-in follows the app\'s own rule, because the app holds more than the console: choosing a desk does not change when it ends, and End shift only releases the desk and offers the desks again.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With Site PWA, a console out of sight at a desk keeps checking every 30 seconds and shows a notification when a ticket arrives while the desk\'s queue was empty. It carries the ticket and the service, never a name. The browser asks for permission the first time, and the operator can turn these off under More → Preferences → Notifications from screens.', 'waitcast' ); ?></p>
