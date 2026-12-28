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
use WaitCast\Reports\FigureRetention;

$waitcast_sections = array(
	'kept'    => __( 'What is kept, and for how long', 'waitcast' ),
	'shown'   => __( 'Who sees a name', 'waitcast' ),
	'notices' => __( 'Notices on the phone', 'waitcast' ),
	'tools'   => __( 'Policy, export and erasure', 'waitcast' ),
);

DocMarkup::lead( __( 'WaitCast keeps the name on a ticket, encrypted with the site\'s key, for 30 days; and, where an issuer records access, the visitor\'s record and entries, encrypted, for the days that issuer sets, from 90 to 366.', 'waitcast' ) );
DocMarkup::toc( 'privacy', $waitcast_sections );

DocMarkup::heading( 'privacy', 'kept', 'database', $waitcast_sections['kept'] );
DocMarkup::options(
	array(
		__( 'Tickets', 'waitcast' )        => sprintf(
			/* translators: %d: how many days the report figures are kept. */
			__( 'After 30 days the daily job deletes the ticket and keeps counts and times per day, location and service, never a name, for %d days.', 'waitcast' ),
			FigureRetention::DAYS
		),
		__( 'Operators', 'waitcast' )      => __( 'For the reports, the daily job keeps per day the tickets each operator called and served, at which desk, and their pauses by reason and length, under the operator\'s account. These are staff figures with no ticket\'s name, kept like the day\'s totals; deleting the account leaves them under a removed operator.', 'waitcast' ),
		__( 'Survey', 'waitcast' )         => sprintf(
			/* translators: 1: how many days a survey comment is kept, 2: how many days a score is kept. */
			__( 'When it is on, a score and an optional comment per ticket, with no name, tied to the service, the desk and the operator who called it: the comment is encrypted and deleted after %1$d days, the score after %2$d.', 'waitcast' ),
			(int) Survey::COMMENT_DAYS,
			FigureRetention::DAYS
		),
		__( 'Access records', 'waitcast' ) => __( 'One record per CPF or RF, with the full name and, where the issuer asks, the e-mail and a photo, every value encrypted; the photo is kept in a folder the server never serves, at most two per visitor, the previous one for 7 days. Entries are deleted after the issuer\'s retention, then the visitors with no entry left. Every entry, lookup and reveal is written to Free Form Certificate\'s activity log (see Access records).', 'waitcast' ),
		__( 'Bookings', 'waitcast' )       => __( 'The name, e-mail and CPF or RF typed to book another day on the issuer go to the plugin that owns the calendar; WaitCast does not keep them.', 'waitcast' ),
		__( 'Devices', 'waitcast' )        => __( 'A token, not an account. The plugin records when a device was last seen and its health report (the app\'s version, voice, fullscreen and media), with nothing about people.', 'waitcast' ),
		_x( 'Plays', 'what the panels showed', 'waitcast' ) => sprintf(
			/* translators: %d: how many days the report figures are kept. */
			__( 'Per day and panel, what the panel showed: each item, post, message and notice with its title, how often and how long it was on the screen, and its first and last time. Nothing about people; deleted after %d days.', 'waitcast' ),
			FigureRetention::DAYS
		),
	)
);
DocMarkup::note( __( 'The survey\'s text asks people not to write names, because a comment is free text and nothing can stop someone from typing one.', 'waitcast' ) );

DocMarkup::heading( 'privacy', 'shown', 'eye', $waitcast_sections['shown'] );
DocMarkup::items(
	array(
		__( 'Panels and the follow page show the ticket and the desk. A name appears only where a panel turns it on, and then as the first name and initials.', 'waitcast' ),
		__( 'The console shows the full name of the ticket being served, so the operator can confirm whom they called, and the others abbreviated, unless the location shows whole names in the Absent tab, so the operator can call them out loud.', 'waitcast' ),
		__( 'An access issuer shows a returning visitor only the first name and the photo. Only the **WaitCast - Auditor** and **WaitCast - Administrator** roles and the site\'s administrators see the full access records, and each Reveal is logged.', 'waitcast' ),
		__( 'The follow page\'s address carries a random token after the # sign, which the browser never sends to the server, so it reaches no log. The page shows that ticket and nothing else.', 'waitcast' ),
		__( 'WaitCast → Tickets shows the full name to whoever holds the "view tickets" capability, the **WaitCast - Manager** role among them, for the days a ticket is kept, and a searched name travels in the form\'s post, never in the address. Only whoever may audit (the **WaitCast - Administrator** role and the site\'s administrators) can download a day as CSV, and every download is written to Free Form Certificate\'s activity log, without the name.', 'waitcast' ),
	)
);

DocMarkup::heading( 'privacy', 'notices', 'bell', $waitcast_sections['notices'] );
DocMarkup::para( __( 'With the Site PWA plugin, a ticket tied to an account, such as one issued from a booking, gets notices on that person\'s app: that their turn is near (two tickets or fewer ahead), that the ticket was called, with the desk, and that a ticket marked absent is back in the queue.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A notice shows on a locked screen, so it carries the ticket\'s code and the desk, never a name.', 'waitcast' ),
		__( 'Each person can turn each kind off in the app\'s Preferences.', 'waitcast' ),
		__( 'A walk-in ticket gets notices only when the person turns them on, on its follow page, where Site PWA\'s push is open to everyone: the page keeps the browser\'s push subscription with the ticket, and deletes it when the ticket is finished, when the page turns them off, and in any case the next night, once the ticket no longer waits nor is being called.', 'waitcast' ),
		__( 'Staff get notices too, never with a name: whoever reads the reports, when someone rates their service 2 or less (the location, the service, the desk and the score, never the comment); whoever manages devices, when a device stops answering.', 'waitcast' ),
	)
);

DocMarkup::heading( 'privacy', 'tools', 'shield', $waitcast_sections['tools'] );
DocMarkup::options(
	array(
		__( 'Settings → Privacy → Policy Guide', 'waitcast' ) => __( 'A suggested text for the site\'s privacy policy under WaitCast: what a ticket records, how long it is kept, who sees the name, that choosing priority service may say something about a person, and, where access is recorded, what an entry keeps. Copy it into the policy page and adapt it to the reception.', 'waitcast' ),
		__( 'Tools → Export Personal Data', 'waitcast' ) => __( 'Lists the tickets linked to a person\'s account, with the name, and the access records found by that e-mail, with or without an account.', 'waitcast' ),
		__( 'Tools → Erase Personal Data', 'waitcast' )  => __( 'Removes the name and the link from those tickets and keeps the tickets, which the day\'s totals still count, until the daily job deletes them. It deletes the access records found by that e-mail, with their entries and photos.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A ticket taken at the issuer or the console has no account, so only its 30 days remove it.', 'waitcast' ), 'tip' );
