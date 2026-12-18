<?php
/**
 * Documentation topic: access records.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WaitCast\Access\EntryReport;
use WaitCast\Access\PhotoVersions;
use WaitCast\Access\Retention;
use WaitCast\Admin\AccessPage;
use WaitCast\Admin\DocMarkup;

$waitcast_sections = array(
	'recording' => __( 'Recording an entry', 'waitcast' ),
	'list'      => __( 'The list and the search', 'waitcast' ),
	'reveal'    => __( 'Reveal and photos', 'waitcast' ),
	'accounts'  => __( 'Linked accounts', 'waitcast' ),
	'keeping'   => __( 'How long records stay', 'waitcast' ),
	'report'    => __( 'Entries per station and day', 'waitcast' ),
	'who'       => __( 'Who may open it', 'waitcast' ),
);

DocMarkup::lead( __( 'Access control records who enters a building, on an issuer or on the console, and keeps every record audited in Free Form Certificate.', 'waitcast' ) );
DocMarkup::toc( 'access', $waitcast_sections );

DocMarkup::heading( 'access', 'recording', 'id-card', $waitcast_sections['recording'] );
DocMarkup::para( __( 'An issuer records entries when **What this issuer is for**, on its **Offers** card in Devices, is one of these:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Access', 'waitcast' )           => __( 'Entries only, no ticket.', 'waitcast' ),
		__( 'Queue and access', 'waitcast' ) => __( 'A ticket and the entry together.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'An operator or a manager (the WaitCast - Operator and WaitCast - Manager roles) can also register an entry on the console.', 'waitcast' ),
		__( 'Confirming an entry is the person\'s declaration of being 18 or over: the last step says so and no separate box is asked. On the console the operator who types the CPF or RF confirms it, and the entry keeps who declared.', 'waitcast' ),
		__( 'The fields an issuer asks, its purpose notice and how long it keeps its records are set on its **Access record** card in Devices.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'It needs Free Form Certificate, active and in a version that offers access records: every entry, Reveal, download and account change is written to its activity log, and the link to an existing account comes from it. Without it nothing here is offered and the queue keeps working alone.', 'waitcast' ) );

DocMarkup::heading( 'access', 'list', 'list', $waitcast_sections['list'] );
DocMarkup::para( __( 'WaitCast → **Access records** lists the entries recorded for access control, newest first. Each row shows:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'the location and the station, and the operator for an entry registered on the console;', 'waitcast' ),
		__( 'the name, abbreviated;', 'waitcast' ),
		__( 'whether there is a CPF or RF, an e-mail, a photo and a linked account.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'The CPF or RF and the e-mail show masked, and a linked account shows only as **Linked**.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Narrow by **Location**, or type a full CPF or RF to find one person\'s entries. A part of a number finds nothing, because the stored number is encrypted and only compared whole.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many entries a page shows. */
			__( 'A page shows %d entries.', 'waitcast' ),
			AccessPage::PER_PAGE
		),
		__( 'The form posts what was searched, so a number never lands in an address or the browser history.', 'waitcast' ),
	)
);

DocMarkup::heading( 'access', 'reveal', 'eye', $waitcast_sections['reveal'] );
DocMarkup::para( __( '**Reveal** shows one record in full: the name, the CPF or RF, the e-mail, the photo and the linked account.', 'waitcast' ) );
DocMarkup::note( __( 'Each Reveal is written to Free Form Certificate\'s activity log under your name before anything shows, and is refused while that log cannot be written. Nothing revealed stays on the screen after a reload.', 'waitcast' ) );
DocMarkup::subheading( __( 'Photos', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A record keeps at most two photos. A new photo makes the current one the previous one.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many days the previous photo is kept. */
			__( 'The previous photo is kept %d days and then deleted. This period is fixed, by a decision on personal data protection (LGPD), and no setting changes it.', 'waitcast' ),
			(int) ( PhotoVersions::KEEP_PREVIOUS / DAY_IN_SECONDS )
		),
		__( 'Reveal lists both with the date, who took each (an operator, or an issuer), why the previous one was replaced (more than a year old, or not of this person) and when its file goes. After that, the date, the author and the reason stay and the photo does not.', 'waitcast' ),
	)
);

DocMarkup::heading( 'access', 'accounts', 'user', $waitcast_sections['accounts'] );
DocMarkup::para( __( 'An entry is linked to an account automatically when it is recorded: Free Form Certificate is asked for the account with that CPF or RF, then with that e-mail. Nothing on the account changes, and an entry with no account stays unlinked until the person returns.', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Create user', 'waitcast' )          => __( 'On a record that has an e-mail and no linked account: makes a subscriber with the record\'s name and e-mail, and nothing else of it, the CPF or RF and the photo included. WordPress sends the person an e-mail to set a password.', 'waitcast' ),
		__( 'Link to that account', 'waitcast' ) => __( 'Replaces **Create user** when an account already uses that e-mail: nothing is created, and the record is linked to that account.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Both are written to Free Form Certificate\'s activity log, and both are refused while that log cannot be written.', 'waitcast' ) );

DocMarkup::heading( 'access', 'keeping', 'clock', $waitcast_sections['keeping'] );
DocMarkup::items(
	array(
		sprintf(
			/* translators: 1: the fewest days an issuer keeps its records, 2: the most, 3: the default. */
			__( 'Each issuer keeps its records from %1$d to %2$d days, %3$d by default, and never longer than Free Form Certificate\'s activity log keeps WaitCast\'s entries: a record is not kept without its audit.', 'waitcast' ),
			Retention::MIN,
			Retention::MAX,
			Retention::DEFAULT
		),
		sprintf(
			/* translators: %d: the fewest days an issuer keeps its records. */
			__( 'Records leave on their own after the days set on each issuer, %d at least, and a visitor leaves with their last entry.', 'waitcast' ),
			Retention::MIN
		),
	)
);
DocMarkup::subheading( __( 'Privacy requests', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'WordPress\'s privacy tools (Tools → Export Personal Data and Erase Personal Data) cover access records, also for a person with no account: a request finds the records that carry its e-mail address and those linked to the account with that address.', 'waitcast' ),
		__( 'The export lists the record and every entry, with the dates of the photos.', 'waitcast' ),
		__( 'The erasure deletes the record, its entries and both photos, and is written to Free Form Certificate\'s activity log.', 'waitcast' ),
		__( 'The suggested privacy policy text (Settings → Privacy → Policy Guide) describes access control while it is offered.', 'waitcast' ),
	)
);

DocMarkup::heading( 'access', 'report', 'chart', $waitcast_sections['report'] );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %d: the longest period the report covers, in days. */
			__( 'Below the list, it counts the entries each station recorded on each day and how many people they were, for a period of up to %d days, today included.', 'waitcast' ),
			EntryReport::MAX_DAYS
		),
		sprintf(
			/* translators: %d: how many days the report covers when no date is chosen. */
			__( 'Without dates it covers the last %d days.', 'waitcast' ),
			EntryReport::DEFAULT_DAYS
		),
		__( 'It names nobody, and neither does its **Download CSV**, which is separated by semicolons for a spreadsheet.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'Each download is written to Free Form Certificate\'s activity log under your name, with the period and the location, and is refused while that log cannot be written.', 'waitcast' ) );

DocMarkup::heading( 'access', 'who', 'shield', $waitcast_sections['who'] );
DocMarkup::items(
	array(
		__( 'The screen needs the "view access records" capability, and **Create user** the "create access users" one.', 'waitcast' ),
		__( 'The **WaitCast - Auditor** role holds them, to audit without managing, and so does **WaitCast - Administrator**, which also manages everything a Manager does. The site\'s administrators receive them too. A Manager or an Operator does not.', 'waitcast' ),
		__( 'Neither role can create accounts anywhere else, the Users screen included.', 'waitcast' ),
	)
);
