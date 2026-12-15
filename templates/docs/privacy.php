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

use WaitCast\Admin\DocMarkup;
use WaitCast\Follow\Survey;

$waitcast_sections = array(
	'kept'    => __( 'What is kept, and for how long', 'waitcast' ),
	'shown'   => __( 'Who sees a name', 'waitcast' ),
	'notices' => __( 'Notices on the phone', 'waitcast' ),
	'tools'   => __( 'Policy, export and erasure', 'waitcast' ),
);

DocMarkup::lead( __( 'The only personal data WaitCast keeps is the name on a ticket, encrypted with the site\'s key, for 30 days.', 'waitcast' ) );
DocMarkup::toc( 'privacy', $waitcast_sections );

DocMarkup::heading( 'privacy', 'kept', 'database', $waitcast_sections['kept'] );
DocMarkup::options(
	array(
		__( 'Tickets', 'waitcast' )   => __( 'After 30 days the daily job deletes the ticket and keeps counts and times per day, location and service, never a name.', 'waitcast' ),
		__( 'Operators', 'waitcast' ) => __( 'For the reports, the daily job keeps per day the tickets each operator called and served, at which desk, and their pauses by reason and length, under the operator\'s account. These are staff figures with no ticket\'s name, kept like the day\'s totals; deleting the account leaves them under a removed operator.', 'waitcast' ),
		__( 'Survey', 'waitcast' )    => sprintf(
			/* translators: %d: how many days a survey comment is kept. */
			__( 'When it is on, a score and an optional comment per ticket, with no name: the comment is encrypted and deleted after %d days, the score kept.', 'waitcast' ),
			(int) Survey::COMMENT_DAYS
		),
		__( 'Devices', 'waitcast' )   => __( 'A token, not an account. The plugin records when a device was last seen and its health report (the app\'s version, voice, fullscreen and media), with nothing about people.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'The survey\'s text asks people not to write names, because a comment is free text and nothing can stop someone from typing one.', 'waitcast' ) );

DocMarkup::heading( 'privacy', 'shown', 'eye', $waitcast_sections['shown'] );
DocMarkup::items(
	array(
		__( 'Panels and the follow page show the ticket and the desk. A name appears only where a panel turns it on, and then as the first name and initials.', 'waitcast' ),
		__( 'The console shows the full name of the ticket being served, so the operator can confirm whom they called, and the others abbreviated.', 'waitcast' ),
		__( 'The follow page\'s address carries a random token after the # sign, which the browser never sends to the server, so it reaches no log. The page shows that ticket and nothing else.', 'waitcast' ),
		__( 'WaitCast → Tickets shows the full name to whoever holds the "view tickets" capability, the **WaitCast - Manager** role among them, for the days a ticket is kept. It has no download, and a searched name travels in the form\'s post, never in the address.', 'waitcast' ),
	)
);

DocMarkup::heading( 'privacy', 'notices', 'bell', $waitcast_sections['notices'] );
DocMarkup::para( __( 'With the Site PWA plugin, a ticket tied to an account, such as one issued from a booking, gets two notices on that person\'s app: that their turn is near (two tickets or fewer ahead) and that the ticket was called, with the desk.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A notice shows on a locked screen, so it carries the ticket\'s code and the desk, never a name.', 'waitcast' ),
		__( 'Each person can turn either kind off in the app\'s Preferences; a walk-in ticket gets none.', 'waitcast' ),
	)
);

DocMarkup::heading( 'privacy', 'tools', 'shield', $waitcast_sections['tools'] );
DocMarkup::options(
	array(
		__( 'Settings → Privacy → Policy Guide', 'waitcast' ) => __( 'A suggested text for the site\'s privacy policy under WaitCast: what a ticket records, how long it is kept, who sees the name, and that choosing priority service may say something about a person. Copy it into the policy page and adapt it to the reception.', 'waitcast' ),
		__( 'Tools → Export Personal Data', 'waitcast' ) => __( 'Lists the tickets linked to a person\'s account, with the name.', 'waitcast' ),
		__( 'Tools → Erase Personal Data', 'waitcast' )  => __( 'Removes the name and the link from those tickets and keeps the tickets, which the day\'s totals still count, until the daily job deletes them.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A ticket taken at the issuer or the console has no account, so only its 30 days remove it.', 'waitcast' ), 'tip' );
