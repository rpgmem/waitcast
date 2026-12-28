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

use WaitCast\Admin\DocMarkup;
use WaitCast\Admin\ReportsPage;
use WaitCast\Follow\Survey;
use WaitCast\Reports\FigureRetention;
use WaitCast\Reports\Plays;
use WaitCast\Reports\Report;

$waitcast_sections = array(
	'filters' => __( 'Filters and groups', 'waitcast' ),
	'figures' => __( 'What the figures count', 'waitcast' ),
	'survey'  => __( 'Satisfaction', 'waitcast' ),
	'plays'   => __( 'What the panels showed', 'waitcast' ),
	'csv'     => __( 'The CSV', 'waitcast' ),
);

DocMarkup::lead( __( 'Counts, per day, location and service, the tickets issued, served, absent and unattended, with the mean wait and the mean service time.', 'waitcast' ) );
DocMarkup::toc( 'reports', $waitcast_sections );

DocMarkup::heading( 'reports', 'filters', 'filter', $waitcast_sections['filters'] );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %d: the most days a report covers. */
			__( 'Filter by dates, up to %d days, by location and by service.', 'waitcast' ),
			Report::MAX_DAYS
		),
		sprintf(
			/* translators: %d: how many days the report shows when no date is chosen. */
			__( 'Without dates, the report covers the last %d days, ending yesterday.', 'waitcast' ),
			Report::DEFAULT_DAYS
		),
		__( 'Group by day, by service or both, by the hour the tickets were issued, by operator, by desk, the pauses by reason, the forwards by reason, the satisfaction scores and comments, or what the panels showed.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'A day appears once the daily job closes it, shortly after midnight, so today is never shown.', 'waitcast' ), 'tip' );
DocMarkup::para( __( 'A location whose **Day turnover** is later than midnight has its day closed by a run five minutes after the turnover: its waiting tickets are then carried or become unattended, and the day is counted. Its tickets issued after midnight count in their hour of the clock.', 'waitcast' ) );

DocMarkup::heading( 'reports', 'figures', 'chart', $waitcast_sections['figures'] );
DocMarkup::options(
	array(
		__( 'Mean wait', 'waitcast' )                   => __( 'From the issue to the call, over the tickets called. A carried ticket waits from the opening of the day that serves it.', 'waitcast' ),
		__( 'Median wait', 'waitcast' )                 => __( 'Half the tickets called waited up to it, and half longer.', 'waitcast' ),
		__( 'Wait p90', 'waitcast' )                    => __( 'Nine in ten tickets called waited up to it: the long waits a mean hides. Each day keeps how many waits fell in each band (up to 5, 10, 15, 20, 30, 45, 60, 90 and 120 minutes, and more), the median and the p90 are placed in proportion within their band, and a wait of two hours or more counts as two hours. A day counted before the bands were kept has none, so a period that includes one shows the mean alone.', 'waitcast' ),
		__( 'Mean service', 'waitcast' )                => __( 'From the call to **Finish**, over the tickets served.', 'waitcast' ),
		__( 'Within target', 'waitcast' )               => __( 'The share of the tickets issued that were called within their service\'s wait target (set per service under **Queues and services**, with a default under Settings), so a ticket never called counts against it.', 'waitcast' ),
		__( 'Absent rate', 'waitcast' )                 => __( 'The share of the tickets called that were marked absent. A ticket marked absent counts as absent even when it was returned to the queue and served later.', 'waitcast' ),
		_x( 'Returned', 'tickets counted', 'waitcast' ) => __( 'The tickets returned to the queue at least once.', 'waitcast' ),
		_x( 'Carried', 'tickets counted', 'waitcast' )  => __( 'The tickets carried to the next day when a day closed. Such a ticket counts on the day it is served, not the day it was issued, and its wait, and its hour of issue, start when that day opens.', 'waitcast' ),
		_x( 'Reclassified', 'tickets counted', 'waitcast' ) => __( 'The tickets an operator reclassified at the desk, to general or to a priority level, or between two levels. They also count by what became of them: served, absent or unattended.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'An operator whose account was deleted keeps their figures under their account number.', 'waitcast' ),
		__( 'Pauses belong to no service, so the service filter does not narrow them.', 'waitcast' ),
		__( 'A forwarded ticket counts once, by its last forward: the service it left, the one it reached and the reason given. The service filter keeps the forwards that left it or reached it.', 'waitcast' ),
	)
);

DocMarkup::heading( 'reports', 'survey', 'success', $waitcast_sections['survey'] );
DocMarkup::options(
	array(
		__( 'Satisfaction scores', 'waitcast' )   => __( 'The answers to the survey on the follow page, by location, service, desk and operator, with the mean score and the share of each score from 1 (**Very bad**) to 5 (**Very good**).', 'waitcast' ),
		__( 'Satisfaction comments', 'waitcast' ) => sprintf(
			/* translators: %d: how many days a survey comment is kept. */
			__( 'The comments still kept, newest first, with their day, service, desk and score. A comment is deleted after %d days and its score stays.', 'waitcast' ),
			Survey::COMMENT_DAYS
		),
	)
);
DocMarkup::para( __( 'Both read the answers as they are given, so today appears once the period holds it; neither carries a name.', 'waitcast' ) );

DocMarkup::heading( 'reports', 'plays', 'monitor', $waitcast_sections['plays'] );
DocMarkup::options(
	array(
		__( 'Plays by content', 'waitcast' )           => __( 'Each content item, post, message and emergency notice the panels showed, with how many panels showed it, its plays, its time on screen and the first and last time it was shown.', 'waitcast' ),
		__( 'Plays by content and panel', 'waitcast' ) => __( 'The same, one row per panel, with the panel\'s location. A panel missing from an emergency notice\'s rows never showed it.', 'waitcast' ),
	)
);
DocMarkup::items(
	array(
		__( 'An image, a video, a page, a card or a post counts a play each time it is placed on the screen; music counts the time it plays; a ticker and an agenda count time alone.', 'waitcast' ),
		__( 'Each panel counts on its own and sends its figures with its health report. Today never shows; the figures of a day appear once the day is over.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many days a panel may still send a day's plays. */
			__( 'A panel left offline sends a day\'s plays for up to %d days, so a recent day may still grow.', 'waitcast' ),
			Plays::LATE_DAYS
		),
		__( 'The service filter does not narrow plays. No person, address or device detail is kept, only the panel.', 'waitcast' ),
	)
);

DocMarkup::heading( 'reports', 'csv', 'download', $waitcast_sections['csv'] );
DocMarkup::items(
	array(
		sprintf(
			/* translators: %d: how many rows a page of the screen shows. */
			__( 'The screen shows %d rows a page, with Previous and Next under the table; the Total row and the CSV cover the whole period.', 'waitcast' ),
			ReportsPage::PER_PAGE
		),
		__( 'The CSV holds the same table, separated by semicolons, which a spreadsheet set to Portuguese reads as columns. It opens with a byte-order mark, so accents read right.', 'waitcast' ),
		__( 'A cell that opens like a formula (=, +, - or @) is kept as text, so the spreadsheet never runs it.', 'waitcast' ),
		__( 'The means are in seconds and the shares in percent.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many days the report figures are kept. */
			__( 'The figures keep no name, so they stay after the tickets are deleted, for %d days: each night the days older than that, which no report can reach, are deleted with their scores.', 'waitcast' ),
			FigureRetention::DAYS
		),
	)
);
