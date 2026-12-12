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
use WaitCast\Queue\DayClose;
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
<p><?php esc_html_e( 'The operator chooses a desk, which is theirs until the end of the day or until they end the shift. Call next takes the next ticket the desk may call. Call again repeats the call on the panel, Finish closes it as served, Absent, shown only where the location lets operators mark absent, closes it so the person issues a new one, unless the location returns absent tickets (below), and Forward makes it the next ticket of another service.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A desk cannot be chosen while its location is closed by its opening hours: the console shows it disabled, reading Closed now and when the location reopens. The hour before opening, and the time from the last issue until an hour after closing, stay open, so operators can sit down before the first ticket and finish the queue, and so does any time a ticket of the location is still waiting today. A location with no opening hours is never closed, and an operator already at a desk keeps it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Where the location lets operators mark absent, the console lists under Absent the day\'s absent tickets the desk could serve: the code, the name shortened, the service, when it was marked absent and the returns left. Where the call order has a Returned block, Return to queue puts a ticket back in its queue, and the list shows it waiting with how many tickets are still ahead of it, such as Back in the queue: 1 ticket ahead; the queue shows it as returned · back 2nd, the place it went back to. Without a Returned block there is no Return to queue. Once the block\'s minutes since the absence have passed, the button is disabled with the reason, The time to return this ticket is over; a ticket with no return left has none and says No return left. The panel shows a returned ticket among the next ones like any other; its follow page shows the wait again, and a ticket tied to an account gets a notice that it is back in the queue.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Pause takes the operator off the desk without ending the shift: they pick a reason from the list set in WaitCast → Settings → General, and the desk is left free, so another operator may take it meanwhile. The console then shows the reason and how long the pause has lasted, with Resume and End shift. Resume takes the desk back when it is still free, or offers the desks to choose from when someone took it. Choosing another desk or ending the shift also ends the pause, and one left open ends with the day. A ticket being served is finished, forwarded or marked absent before a pause.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Close the day, in the bar beside End shift, ends the location\'s day early, as the Close the day card of the location\'s General tab allows (see Locations, queues and desks). An operator does not see it where the location does not let operators close the day; managers and administrators always do. When it may not be used now it is shown disabled with the reason: Other desks are still open, A desk is serving a ticket, or The day is already closed. It opens a window that says how many tickets are waiting and how many other desks are still open, and asks what becomes of the waiting tickets: Discard marks them unattended, and Carry to the next open day moves them to the location\'s next open day, where they keep their code and go ahead of that day\'s tickets of their type, priority tickets still first. The choice of the location\'s call order (its Normal queue block) comes chosen.', 'waitcast' ); ?></p>
<p>
	<?php
	printf(
		/* translators: 1: seconds the button is held, 2: seconds the close can be undone. */
		esc_html__( 'The day closes only when Hold to close the day is held for %1$d seconds, with the pointer or with the Space or Enter key, while the bar along it fills; a tap does nothing, and letting go early starts again. Issuing and calling stop at once at the location. For %2$d seconds the console shows Day closed with Undo, which the operator who closed it, or a manager, uses to restore everything as it was; nothing moves until then. Afterwards the waiting tickets are marked unattended or carried, and the console reads The day is closed at this location in place of Call next until the location\'s next day.', 'waitcast' ),
		(int) ( Shortcode::HOLD_MS / 1000 ),
		(int) DayClose::UNDO_SECONDS
	);
	?>
</p>
<p><?php esc_html_e( 'Under the queue, the console says the priority rule of the location\'s call order (priority first, or one priority after every so many general tickets) and how many desks are open.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The console also issues a ticket for someone at the desk, with the QR to follow it. It asks for the person\'s full name, a first and a last name at least, as the issuer does. The ticket being served shows the full name, so the operator can confirm whom they called; the next ticket and the queue show it abbreviated.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Register entry, below the console, records a visitor\'s entry under the operator\'s own account, where Free Form Certificate is active and the operator holds the Operator or Manager role. It lists the issuers that record access at the locations the operator may use (see Devices and issuing), and is not shown when there is none; with more than one, Entrance chooses which one the entry counts for. It always asks the full name and the CPF or RF, and the e-mail and the photo as that issuer asks them; the photo is taken with the device\'s camera. The issuer\'s Purpose notice is shown above Confirm entry, and confirming declares the person is 18 or over. A refused field says why beside it and nothing is recorded; once recorded, the form forgets what was typed and the photo.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A shift nobody ended lapses at midnight: the next day the operator chooses a desk again, the daily job closes the desk, and the wait estimate stops counting it.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'While a desk is held, the sign-in lasts until the end of the day, so a security plugin\'s forced sign-out does not interrupt the shift, and End shift signs out.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With the Site PWA plugin, the console is also a screen of the installed app, named WaitCast console under More → Operator, shown only to operators. That is the recommended way: the app has its own window, so a tab is not closed by mistake, it can lock with the device\'s screen lock, and its sessions are kept past a security plugin\'s forced sign-out. Inside the app the sign-in follows the app\'s own rule, because the app holds more than the console: choosing a desk does not change when it ends, and End shift only releases the desk and offers the desks again.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Inside the app the console takes the app\'s look: its accent colour, its corners and its light or dark scheme. On a screen held upright, in the app or on a page, Pause, Close the day and End shift stay at the bottom of the screen, above the app\'s navigation, within reach of the thumb; held sideways they stay at the top, beside the desk.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With Site PWA, a console out of sight at a desk keeps checking every 30 seconds and shows a notification when a ticket arrives while the desk\'s queue was empty. It carries the ticket and the service, never a name. The browser asks for permission the first time, and the operator can turn these off under More → Preferences → Notifications from screens.', 'waitcast' ); ?></p>
