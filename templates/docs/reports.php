<?php
/**
 * Documentation topic: reports.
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
use WaitCast\Reports\Report;
?>
<p><?php esc_html_e( 'WaitCast → Reports counts, per day, location and service, the tickets issued, served, absent and unattended, with the mean wait and the mean service time.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: the most days a report covers. */
			__( 'Filter by dates, up to %d days, by location and by service, and group by day, by service or both, by the hour the tickets were issued, by operator, by desk, or the pauses by reason. A day appears once the daily job closes it, shortly after midnight, so today is never shown.', 'waitcast' ),
			Report::MAX_DAYS
		)
	);
	?>
</p>
<p><?php esc_html_e( 'Within target is the share of the tickets issued that were called within their service\'s wait target (set per service under Queues and services, with a default under Settings), so a ticket never called counts against it. The absent rate is the share of the tickets called that were marked absent.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'An operator whose account was deleted keeps their figures under their account number. Pauses belong to no service, so the service filter does not narrow them.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The CSV holds the same table, separated by semicolons, which a spreadsheet set to Portuguese reads as columns; the means are in seconds and the shares in percent. The figures keep no name, so they stay after the tickets are deleted.', 'waitcast' ); ?></p>
