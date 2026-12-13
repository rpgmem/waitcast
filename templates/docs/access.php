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
?>
<?php
use WaitCast\Access\PhotoVersions;
use WaitCast\Access\Retention;
use WaitCast\Access\EntryReport;
use WaitCast\Admin\AccessPage;
?>
<p><?php esc_html_e( 'Access control records who enters a building. An issuer does it when What this issuer is for, on its Offers card in Devices, is Access (entries only, no ticket) or Queue and access (a ticket and the entry together); an operator can also register an entry on the console. It needs Free Form Certificate, active and in a version that offers access records, because every entry, Reveal, download and account change is written to its activity log and the link to an existing account comes from it. Without it nothing here is offered and the queue keeps working alone.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Confirming an entry is the person\'s declaration of being 18 or over: the last step says so and no separate box is asked. On the console the operator who types the CPF or RF confirms it, and the entry keeps who declared. The fields an issuer asks, its purpose notice and how long it keeps its records are set on its Access record card in Devices.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: 1: the fewest days an issuer keeps its records, 2: the most, 3: the default. */
			__( 'Each issuer keeps its records from %1$d to %2$d days, %3$d by default, and never longer than Free Form Certificate\'s activity log keeps WaitCast\'s entries: a record is not kept without its audit.', 'waitcast' ),
			Retention::MIN,
			Retention::MAX,
			Retention::DEFAULT
		)
	);
	?>
</p>
<p><?php esc_html_e( 'WaitCast → Access records lists the entries an issuer recorded for access control, newest first, with the location, the station (and the operator, for an entry registered on the console), the name abbreviated and whether there is a CPF or RF, an e-mail, a photo and a linked account. The CPF or RF and the e-mail show masked, and a linked account shows only as Linked.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many entries a page shows. */
			__( 'Narrow by Location, or type a full CPF or RF to find one person\'s entries; a part of a number finds nothing, because the stored number is encrypted and only compared whole. A page shows %d entries. The form posts what was searched, so a number never lands in an address or the browser history.', 'waitcast' ),
			AccessPage::PER_PAGE
		)
	);
	?>
</p>
<p><?php esc_html_e( 'Reveal shows one record in full: the name, the CPF or RF, the e-mail, the photo and the linked account. Each Reveal is written to Free Form Certificate\'s activity log under your name before anything shows, and is refused while that log cannot be written. Nothing revealed stays on the screen after a reload.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many days the previous photo is kept. */
			__( 'A record keeps at most two photos. A new photo makes the current one the previous one, kept %d days and then deleted; this period is fixed, by a decision on personal data protection (LGPD), and no setting changes it. Reveal lists both with the date, who took each (an operator, or an issuer), why the previous one was replaced (more than a year old, or not of this person) and when its file goes; after that, the date, the author and the reason stay and the photo does not.', 'waitcast' ),
			(int) ( PhotoVersions::KEEP_PREVIOUS / DAY_IN_SECONDS )
		)
	);
	?>
</p>
<p><?php esc_html_e( 'An entry is linked to an account automatically when it is recorded: Free Form Certificate is asked for the account with that CPF or RF, then with that e-mail. Nothing on the account changes, and an entry with no account stays unlinked until the person returns.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Create user makes an account from a record that has an e-mail and no linked account: a subscriber with the record\'s name and e-mail, and nothing else of it, the CPF or RF and the photo included. WordPress sends the person an e-mail to set a password. When an account already uses that e-mail, nothing is created and the button becomes Link to that account, which links the record to it. Both are written to Free Form Certificate\'s activity log, and both are refused while that log cannot be written.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: the fewest days an issuer keeps its records. */
			__( 'Records leave on their own after the days set on each issuer, %d at least, and a visitor leaves with their last entry.', 'waitcast' ),
			Retention::MIN
		)
	);
	?>
</p>
<p><?php esc_html_e( 'WordPress\'s privacy tools (Tools → Export Personal Data and Erase Personal Data) cover access records, also for a person with no account: a request finds the records that carry its e-mail address and those linked to the account with that address. The export lists the record and every entry, with the dates of the photos; the erasure deletes the record, its entries and both photos, and is written to Free Form Certificate\'s activity log. The suggested privacy policy text (Settings → Privacy → Policy Guide) describes access control while it is offered.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The screen needs the "view access records" capability and Create user the "create access users" one, which only the WaitCast - Auditor role holds. No other role receives them, administrators included: give the role to the people who audit entries, on an account of their own. The role cannot create accounts anywhere else, the Users screen included.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: the longest period the report covers, in days. */
			__( 'Entries per station and day, below the list, counts the entries each station recorded on each day and how many people they were, for a period of up to %d days, today included. It names nobody, and neither does its Download CSV, which is separated by semicolons for a spreadsheet. Each download is written to Free Form Certificate\'s activity log under your name, with the period and the location, and is refused while that log cannot be written.', 'waitcast' ),
			EntryReport::MAX_DAYS
		)
	);
	?>
</p>
