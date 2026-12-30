<?php
/**
 * Documentation topic: overview.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\DocMarkup;
use WaitCast\Push\LowScore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

DocMarkup::lead( __( 'Where the WaitCast menu opens: each active location today, at a glance.', 'waitcast' ) );

DocMarkup::heading( 'overview', 'today', 'home', __( 'Today', 'waitcast' ) );
DocMarkup::para( __( 'For each active location:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'whether it is issuing tickets, or when it opens next;', 'waitcast' ),
		__( 'how many tickets wait, and how many of them are priority;', 'waitcast' ),
		__( 'the open desks, with how many operators are on a pause;', 'waitcast' ),
		__( 'the tickets served and absent so far, with the mean wait.', 'waitcast' ),
	)
);
DocMarkup::para( __( 'Below, **Now at** each location lists its queues with the longest wait. Each waiting ticket is held to its service\'s **Wait target**, or to the general one in Settings where the service has none: a queue\'s longest wait turns amber, with how many are near the target, once a ticket has waited 80% of its target, and red, with how many are past it, once one has waited longer than its target. The same targets count as within target in Reports.', 'waitcast' ) );
DocMarkup::para(
	sprintf(
		/* translators: %d: the highest score counted as low. */
		__( 'While the satisfaction survey is on, **Mean score** shows today\'s mean at each location, how many answered and how many gave %d or less.', 'waitcast' ),
		LowScore::LOW_MAX
	)
);
DocMarkup::note( __( 'With Site PWA, whoever views the reports also receives a notice on the phone for each low score, naming the location, the service, the desk and the score, never the comment; it opens the day\'s comments. Each reader can turn it off in the app\'s Preferences, under **A low satisfaction score**.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'overview', 'cards', 'layout', __( 'The other cards', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'Getting started', 'waitcast' )      => __( 'Shows while a setup step is left: the same steps as at the top of this documentation, each read from the site as it is now, with a link to its screen for whoever may open it. It refreshes with the others and leaves on its own once every step is done.', 'waitcast' ),
		__( 'Needs a look', 'waitcast' )         => __( 'A location where tickets wait and no desk is open, a queue with tickets past their wait target (it leads to the queue under **Now at**), the devices that report a warning, and, for whoever manages the content, a panel with nothing to show today and panels-only files the internet can open (see Content). A panel has nothing to show when every item it could play is paused, out of its dates or weekdays, kept to other panels or empty; an item whose time window is not open yet still counts. A device line opens Devices filtered to that location and to the devices that need a look.', 'waitcast' ),
		__( 'Go to', 'waitcast' )                => __( 'Shortcuts to Content, Locations, Devices and Reports, each shown only to whoever may open it.', 'waitcast' ),
		__( 'Now at each location', 'waitcast' ) => __( 'Under the table: every queue with the tickets waiting and how long the oldest has waited, and every desk, open with its operator and the ticket being served and for how long, on a pause with who, why and for how long, or closed. A ticket shows by its code, never by a name.', 'waitcast' ),
	)
);

DocMarkup::heading( 'overview', 'refresh', 'sync', __( 'Refresh and access', 'waitcast' ) );
DocMarkup::items(
	array(
		__( '**Today**, **Getting started** and **Needs a look** refresh themselves every 30 seconds while the screen is open and in view; when you come back to it, at once if 30 seconds have passed.', 'waitcast' ),
		__( 'Whoever views the reports sees it; a shortcut or a link appears only for a screen the user can open.', 'waitcast' ),
	)
);
