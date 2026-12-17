<?php
/**
 * Documentation topic: settings.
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

$waitcast_sections = array(
	'general' => __( 'General', 'waitcast' ),
	'key'     => __( 'Encryption key', 'waitcast' ),
);

DocMarkup::lead( __( 'What applies to every location. The Settings group of the WaitCast menu holds **General**, which only an administrator opens, then **Priorities and order**, which a Manager opens too (its own topic), and this **Documentation**. The panels\' defaults and the devices\' rules are tabs of Devices (see Devices and panels).', 'waitcast' ) );
DocMarkup::toc( 'settings', $waitcast_sections );
DocMarkup::note( __( '**Save settings**, in the side column, saves the open screen and keeps the others as they were.', 'waitcast' ), 'tip' );

DocMarkup::heading( 'settings', 'general', 'settings', $waitcast_sections['general'] );
DocMarkup::options(
	array(
		__( 'Dark Mode', 'waitcast' )           => __( 'Under **Appearance**. **On** turns the WaitCast screens of the WordPress admin dark, **Off** keeps them light, **Auto** follows the device\'s preference. When Free Form Certificate is active, the field says it is controlled by Free Form Certificate and WaitCast follows the Dark Mode set in FFC Settings → General, so both plugins look alike.', 'waitcast' ),
		__( 'Logo', 'waitcast' )                => __( 'The logo panels and issuers show. **The site\'s logo** is the theme\'s logo, or else the site icon; with neither, panels and issuers show no logo. **Custom** shows an image picked with **Choose an image**, a JPG, PNG or WebP from the Media Library.', 'waitcast' ),
		__( 'Pause reasons', 'waitcast' )       => __( 'The reasons an operator picks on Pause at the console, one per line, in the order the console shows them: at most 12, of up to 40 characters each.', 'waitcast' ),
		__( 'Wait target', 'waitcast' )         => __( 'From 1 to 240 minutes, 15 by default: how long a ticket may wait for its call and count as within target in the reports. A service can set its own on its location\'s Queues and services tab, where 0 follows this one.', 'waitcast' ),
		__( 'Accent colour', 'waitcast' )       => __( 'Under **Follow page**. The colour of a ticket whose service has no colour of its own on the follow page, and of the card shown when a link can no longer be followed; the text on it turns white or black, whichever reads better. A dark amber by default.', 'waitcast' ),
		__( 'Satisfaction survey', 'waitcast' ) => __( 'Off by default. When on, the follow page of a finished ticket asks, on the day it was issued, for a score from 1 (very bad) to 5 (very good) and an optional comment, once per ticket.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Logo', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Switching back to the site\'s logo keeps the custom image, so **Custom** brings it back without choosing it again.', 'waitcast' ),
		__( 'A panel or an issuer reads the logo when it loads its page.', 'waitcast' ),
		__( '**Show this logo on a panel\'s loading screen**: off, a panel shows WaitCast\'s mark while it loads; on, it shows the logo chosen above, or WaitCast\'s mark when there is none.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Pause reasons', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'A pause keeps the reason as it was named when taken, so renaming a line leaves the earlier pauses under the old name.', 'waitcast' ),
		__( 'An empty list is refused and the previous one kept.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Wait target', 'waitcast' ) );
DocMarkup::para( __( 'The daily job counts each closed day with the targets in force, and counts again the days whose tickets are still kept.', 'waitcast' ) );
DocMarkup::subheading( __( 'Satisfaction survey', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'The answer carries no name and is tied to the service, the desk and the operator who called the ticket.', 'waitcast' ),
		sprintf(
			/* translators: %d: how many days a survey comment is kept. */
			__( 'The comment is stored encrypted and the daily job deletes it after %d days; the score is kept.', 'waitcast' ),
			(int) Survey::COMMENT_DAYS
		),
	)
);

DocMarkup::heading( 'settings', 'key', 'key', $waitcast_sections['key'] );
DocMarkup::para( __( 'Under **Privacy**, at the end of General. It shows:', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'whether the plugin\'s own key is configured, in the badge beside the title (**Configured** or **Not configured**);', 'waitcast' ),
		__( 'where the key that encrypts names comes from;', 'waitcast' ),
		__( 'a line to paste into `wp-config.php`;', 'waitcast' ),
		__( 'how to rotate it without losing the names of the last 30 days.', 'waitcast' ),
	)
);
