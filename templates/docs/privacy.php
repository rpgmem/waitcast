<?php
/**
 * Documentation topic: privacy.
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
<p><?php esc_html_e( 'The only personal data WaitCast keeps is the name on a ticket, encrypted with the site\'s key, for 30 days. The daily job then deletes the ticket and keeps counts and times per day, location and service, never a name.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels and the follow page show the ticket and the desk. A name appears only where a panel turns it on, and then as the first name and initials; the console shows it abbreviated too.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The follow page\'s address carries a random token after the # sign, which the browser never sends to the server, so it reaches no log. The page shows that ticket and nothing else.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A device keeps a token, not an account. The plugin records when it was last seen and its health report (the app\'s version, voice, fullscreen and media), with nothing about people.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With the Site PWA plugin, a ticket tied to an account, such as one issued from a booking, gets two notices on that person\'s app: that their turn is near (two tickets or fewer ahead) and that the ticket was called, with the desk. A notice shows on a locked screen, so it carries the ticket\'s code and the desk, never a name. Each person can turn either kind off in the app\'s Preferences; a walk-in ticket gets none.', 'waitcast' ); ?></p>
