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
use WaitCast\Follow\Survey;
use WaitCast\Reports\Report;
?>
<p><?php esc_html_e( 'WaitCast → Reports counts, per day, location and service, the tickets issued, served, absent and unattended, with the mean wait and the mean service time.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: the most days a report covers. */
			__( 'Filter by dates, up to %d days, by location and by service, and group by day, by service or both, by the hour the tickets were issued, by operator, by desk, the pauses by reason, or the satisfaction scores and comments. A day appears once the daily job closes it, shortly after midnight, so today is never shown.', 'waitcast' ),
			Report::MAX_DAYS
		)
	);
	?>
</p>
<p><?php esc_html_e( 'A location whose Day turnover is later than the daily job, which runs at 00:15, still has its day open then: that day is closed, its waiting tickets become unattended and it is counted on the following night\'s run, so it appears in the reports a day later than the others. Its tickets issued after midnight count in their hour of the clock.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Within target is the share of the tickets issued that were called within their service\'s wait target (set per service under Queues and services, with a default under Settings), so a ticket never called counts against it. The absent rate is the share of the tickets called that were marked absent.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A ticket marked absent counts as absent even when it was returned to the queue and served later; Returned counts the tickets returned to the queue at least once.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A ticket carried to the next day when a day closed counts on the day it is served, not the day it was issued, and Carried counts those tickets. Its wait, and its hour of issue, start when that day opens.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'An operator whose account was deleted keeps their figures under their account number. Pauses belong to no service, so the service filter does not narrow them.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %d: how many days a survey comment is kept. */
			__( 'Satisfaction scores counts the answers to the survey on the follow page, by location, service, desk and operator, with the mean score and the share of each score from 1 (Very bad) to 5 (Very good). Satisfaction comments lists the comments still kept, newest first, with their day, service, desk and score; a comment is deleted after %d days and its score stays. Both read the answers as they are given, so today appears once the period holds it; neither carries a name.', 'waitcast' ),
			Survey::COMMENT_DAYS
		)
	);
	?>
</p>
<p><?php esc_html_e( 'The CSV holds the same table, separated by semicolons, which a spreadsheet set to Portuguese reads as columns; the means are in seconds and the shares in percent. The figures keep no name, so they stay after the tickets are deleted.', 'waitcast' ); ?></p>
