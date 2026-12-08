<?php
/**
 * Documentation topic: devices and panels.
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
use WaitCast\Devices\Pairing;
?>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many minutes a pairing code lasts. */
			__( 'To pair a device, choose its kind (an issuer, which is a tablet or totem, or a panel, which is a screen), its location and a label, and make a pairing code. On the device, open the address the screen shows, or scan its QR, and type the code. A code lasts %d minutes and works once.', 'waitcast' ),
			intdiv( Pairing::CODE_TTL, 60 )
		)
	);
	?>
</p>
<p><?php esc_html_e( 'The list shows each device\'s state and what needs a look: offline, an older version that a reload updates, not in fullscreen, no voice to call tickets, media still downloading (with how many files and since when), files that do not fit the storage limit, or an unstable connection. A device is offline when it has not been seen for twice the health interval set in Devices and issuing.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Storage shows what a panel keeps of its media and the limit it may fill (see Content). A file that does not fit is never downloaded and never plays: the warning says how many files and how much is missing, until media is removed or shortened on the Content screen. Downloading is only information, and leaves the list on its own once everything is stored. An unstable connection counts the times the panel failed to reach the site in the last hour and the time of the last one; it leaves an hour after the last failure. A panel sends all of this with its health report, every few minutes, as counts and sizes only.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With Site PWA, whoever manages devices receives a notice on the phone when a panel or an issuer stops answering for three times that interval while its location is open, and another when it answers again. Each notice names the device and its location and opens this list. A device switched off after closing raises nothing. Each manager can turn the notice off in the app\'s Preferences, under "A panel or issuer stopped answering".', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Filter the list by location, and tick Only those that need a look to keep the active devices that report a warning. WaitCast → Overview links there.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Revoke a device that was lost or replaced: its token stops working at once, and pairing it again takes a new code.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Pair again, on any device of the list, makes a code for that same device: when its browser lost its key, the device was replaced, or it was revoked. The device keeps its name, location and panel settings, and comes back active; once the code is used, the key it had stops working. On the device, open the address or scan the QR, which carries the code, even while the page still shows the old pairing.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A revoked device stays on the list, last, for 30 days, with the date it leaves under its state; then the daily job deletes it with its health report. A device that is not revoked is never deleted.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A device that has not reached the site for the days set in WaitCast → Devices and issuing (7 by default, from 1 to 30) is revoked by the daily job, and shows "Revoked automatically". That covers a lost or stolen device that was switched off; one stolen and kept on is stopped only by revoking it here, at once. Raise the setting before a long closure, such as a school break, or pair the devices again afterwards.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Configure, on an active panel, sets its layout (A: the tickets in a strip beside the content; B: a call takes the content\'s place for a moment, the previous and next tickets staying in view; C: a call shows over the content; D: content only), its orientation and colours, how many next tickets it shows, how often a call is repeated, whether it shows names, which of the playing track\'s name, artist and album it shows (name and artist by default), whether "Now playing" comes before the track, beside its note (off by default), whether position dots show on images, videos and web pages and on posts, and which queues it calls. The dots count everything that plays now, media and posts together; turning one off hides them only while that kind shows. No queue ticked means every queue. The accent must contrast with the background, so the ticket can be read from afar.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Beside the clock, a panel shows the weather of its location: an icon for the conditions, the temperature and today\'s highest and lowest, in degrees Celsius. Layout A puts the logo on a line of its own and the weather with the clock on the next. The weather needs the location\'s coordinates (Locations → General → Weather); "The weather" in Configure turns it off on one panel, and Keep the weather for, in WaitCast → Panels, says how often the site asks for a new forecast.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Right of the clock, a panel shows small, dim signs of its own state, for whoever looks after it, and nothing while all is well: a weak wifi, alternating with a crossed-out one, from the first time it fails to reach the site until the next answer (after a few failures in a row the "No connection" notice covers the screen, as before); a download arrow in a ring that fills while media downloads, gone once everything is stored; and a storage cylinder with an exclamation mark while a file does not fit the storage limit, shown only once the downloads end, so the two never appear together. The signs step aside during a call, a message and an emergency, and carry no number or name.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A panel with tickets names the kind of each call (priority or general) beside its service, and says under the next tickets how many wait, general and priority apart.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'When no desk is serving a ticket of the panel\'s queues, because each operator finished or marked absent the last one and nobody called again, the panel stops showing that ticket as the call: it moves to Previous, and the call\'s place asks people to wait to be called, or, when nobody waits, to take a ticket at the issuer. The next call brings the panel back and is announced as usual.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The panel follows the location\'s opening hours, by the same rule as the issuer. Outside them, after the last issue or on a closed day, a panel with nobody waiting says "Service closed" and when it reopens, instead of asking for a ticket; while people still wait, it keeps asking them to wait to be called. A location with no hours set is always open.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Devices talk to the site over HTTPS only. A device has no account: its key is its whole identity, and a panel shows on a public screen whatever the site answers. Over plain HTTP, anyone on the same network could copy that key, or change an answer on its way and put a forged emergency notice on a panel. On a site without HTTPS, pairing and every device are refused, and Devices and Overview say so; once HTTPS is on, the devices connect again by themselves, without being paired again. A site behind a proxy that ends HTTPS counts as secure when its WordPress address starts with https.', 'waitcast' ); ?></p>
