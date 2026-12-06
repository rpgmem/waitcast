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
?>
<?php
use WaitCast\Admin\TicketsPage;
use WaitCast\Queue\DailyJob;
?>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many days a ticket is kept. */
			__( 'WaitCast → Tickets lists the tickets of one day, with the full name, the service, the state and the times it was issued, called and finished, the desk and the operator. It reaches back the %d days a ticket is kept; after that only the daily totals in Reports remain.', 'waitcast' ),
			DailyJob::RETENTION_DAYS
		)
	);
	?>
</p>
<p><?php esc_html_e( 'Pick the Day, and narrow by Location, Service and Status. Full name finds the name as it was typed, in any case and with or without accents; a part of a name finds nothing, because the stored name is encrypted and only compared whole.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many tickets a page shows. */
			__( 'A page shows %d tickets, in the order they were issued. The screen has no download: it looks a person up, it does not hand out the list. The form posts what was searched, so a name never lands in an address or the browser history.', 'waitcast' ),
			TicketsPage::PER_PAGE
		)
	);
	?>
</p>
<p><?php esc_html_e( 'The screen needs the "view tickets" capability, which the WaitCast - Manager role holds; the Operator role does not.', 'waitcast' ); ?></p>
