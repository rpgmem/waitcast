<?php
/**
 * Documentation topic: tickets.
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
use WaitCast\Admin\TicketsPage;
use WaitCast\Queue\DailyJob;

DocMarkup::lead(
	sprintf(
		/* translators: %d: how many days a ticket is kept. */
		__( 'Lists the tickets of one day, for the %d days a ticket is kept; after that only the daily totals in Reports remain.', 'waitcast' ),
		DailyJob::RETENTION_DAYS
	)
);
DocMarkup::para( __( 'Each ticket shows its code, the full name, the service, the kind (general or priority), the status, the times it was issued, called and finished, the desk, the operator, and where it came from: Issuer, Console or Booking. A name removed by an erasure shows as a dash.', 'waitcast' ) );

DocMarkup::heading( 'tickets', 'search', 'search', __( 'Finding a ticket', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Day', 'waitcast' )       => __( 'The day to list.', 'waitcast' ),
		__( 'Location', 'waitcast' )  => __( 'Narrows the list, as **Service** and **Status** do.', 'waitcast' ),
		__( 'Status', 'waitcast' )    => __( 'Waiting, Called, Finished, Absent or Unattended.', 'waitcast' ),
		__( 'Full name', 'waitcast' ) => __( 'Finds the name as it was typed, in any case and with or without accents. Then press **Show**.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A part of a name finds nothing, because the stored name is encrypted and only compared whole.', 'waitcast' ) );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %d: how many tickets a page shows. */
			__( 'A page shows %d tickets, in the order they were issued.', 'waitcast' ),
			TicketsPage::PER_PAGE
		),
		__( 'The screen has no download: it looks a person up, it does not hand out the list.', 'waitcast' ),
		__( 'The form posts what was searched, so a name never lands in an address or the browser history.', 'waitcast' ),
		__( 'It needs the "view tickets" capability, which the **WaitCast - Manager** and **WaitCast - Administrator** roles hold; the Operator role does not.', 'waitcast' ),
	)
);
