<?php
/**
 * Documentation topic: privacy.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Follow\Survey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p><?php esc_html_e( 'The only personal data WaitCast keeps is the name on a ticket, encrypted with the site\'s key, for 30 days. The daily job then deletes the ticket and keeps counts and times per day, location and service, never a name.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'For the reports, the daily job also keeps, per day, the tickets each operator called and served, at which desk, and their pauses by reason and length, under the operator\'s account. These are staff figures with no ticket\'s name, kept like the day\'s totals; deleting the account leaves them under a removed operator.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels and the follow page show the ticket and the desk. A name appears only where a panel turns it on, and then as the first name and initials; the console shows the full name of the ticket being served, so the operator can confirm whom they called, and the others abbreviated.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The follow page\'s address carries a random token after the # sign, which the browser never sends to the server, so it reaches no log. The page shows that ticket and nothing else.', 'waitcast' ); ?></p>
<p>
	<?php
	printf(
		/* translators: %d: how many days a survey comment is kept. */
		esc_html__( 'The satisfaction survey, when it is on, keeps a score and an optional comment per ticket with no name: the comment is encrypted and deleted after %d days, the score kept. Its text asks people not to write names, because a comment is free text and nothing can stop someone from typing one.', 'waitcast' ),
		(int) Survey::COMMENT_DAYS
	);
	?>
</p>
<p><?php esc_html_e( 'A device keeps a token, not an account. The plugin records when it was last seen and its health report (the app\'s version, voice, fullscreen and media), with nothing about people.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With the Site PWA plugin, a ticket tied to an account, such as one issued from a booking, gets two notices on that person\'s app: that their turn is near (two tickets or fewer ahead) and that the ticket was called, with the desk. A notice shows on a locked screen, so it carries the ticket\'s code and the desk, never a name. Each person can turn either kind off in the app\'s Preferences; a walk-in ticket gets none.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'WaitCast → Tickets shows the full name to whoever holds the "view tickets" capability, the WaitCast - Manager role among them, for the days a ticket is kept. It has no download, and a searched name travels in the form\'s post, never in the address.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Settings → Privacy → Policy Guide holds a suggested text for the site\'s privacy policy under WaitCast: what a ticket records, how long it is kept, who sees the name, and that choosing priority service may say something about a person. Copy it into the policy page and adapt it to the reception.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Tools → Export Personal Data lists the tickets linked to a person\'s account, with the name. Tools → Erase Personal Data removes the name and the link from those tickets and keeps the tickets, which the day\'s totals still count, until the daily job deletes them. A ticket taken at the issuer or the console has no account, so only its 30 days remove it.', 'waitcast' ); ?></p>
