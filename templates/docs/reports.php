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
			__( 'Filter by dates, up to %d days, by location and by service, and group by day, by service or both. A day appears once the daily job closes it, shortly after midnight, so today is never shown.', 'waitcast' ),
			Report::MAX_DAYS
		)
	);
	?>
</p>
<p><?php esc_html_e( 'The CSV holds the same table, separated by semicolons, which a spreadsheet set to Portuguese reads as columns; the means are in seconds. The figures keep no name, so they stay after the tickets are deleted.', 'waitcast' ); ?></p>
