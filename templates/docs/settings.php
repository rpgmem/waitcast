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
	'devices' => __( 'Devices and issuing', 'waitcast' ),
	'panels'  => __( 'Panels', 'waitcast' ),
	'sound'   => __( 'Sound', 'waitcast' ),
	'key'     => __( 'Encryption key', 'waitcast' ),
);

DocMarkup::lead( __( 'What applies to every location. The Settings group of the WaitCast menu holds **General**, **Devices and issuing** and **Panels**, which only an administrator opens, then **Call order**, which a Manager opens too (its own topic), and this **Documentation**.', 'waitcast' ) );
DocMarkup::toc( 'settings', $waitcast_sections );
DocMarkup::note( __( '**Save settings**, in the side column, saves the open section and keeps the others as they were.', 'waitcast' ), 'tip' );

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

DocMarkup::heading( 'settings', 'devices', 'monitor', $waitcast_sections['devices'] );
DocMarkup::options(
	array(
		__( 'Device health interval (seconds)', 'waitcast' ) => __( 'From 60 to 3600, 60 by default: how often a device\'s visit is recorded; a device is offline after twice that.', 'waitcast' ),
		__( 'Tickets per minute per issuer', 'waitcast' ) => __( 'From 1 to 60, 6 by default: how many tickets an issuer may issue a minute, refused attempts included, so a device cannot try names faster than it could issue.', 'waitcast' ),
		__( 'Bookings per hour per issuer', 'waitcast' )  => __( 'How many bookings an issuer may make an hour, refused attempts included; 10 by default.', 'waitcast' ),
		__( 'Revoke a device not seen for (days)', 'waitcast' ) => __( 'From 1 to 30, 7 by default: after how many days without a visit the daily job revokes a device. A revoked device is paired again with a new code.', 'waitcast' ),
	)
);

DocMarkup::heading( 'settings', 'panels', 'monitor', $waitcast_sections['panels'] );
DocMarkup::options(
	array(
		__( 'Show names on panels', 'waitcast' )           => __( 'Whether panels show names. A name is shown as the first name and the initials of the surnames, and each panel can say otherwise.', 'waitcast' ),
		__( 'Keep the weather for (minutes)', 'waitcast' ) => __( 'From 10 to 180, 30 by default: how long the site keeps a location\'s forecast before asking Open-Meteo again, in the background, so a panel never waits for it. A forecast twice as old, and at least three hours old, is no longer shown.', 'waitcast' ),
		__( 'Default post image', 'waitcast' )             => __( 'The image a post without a featured image shows on a panel. **Choose an image** picks a JPG, PNG or WebP from the Media Library, and **Use the built-in image** goes back to the plugin\'s own; the change reaches the panels when you save. An image deleted from the Media Library is replaced by the built-in one.', 'waitcast' ),
	)
);

DocMarkup::heading( 'settings', 'sound', 'music', $waitcast_sections['sound'] );
DocMarkup::para( __( 'The volumes of every panel, in the screen\'s order. The content pauses during each call and goes on after it. A panel reads the volumes when it loads, so reload it after a change.', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Sound', 'waitcast' ), __( 'Volume', 'waitcast' ) ),
	array(
		array( __( 'Emergency tones', 'waitcast' ), __( 'Always 100%.', 'waitcast' ) ),
		array( __( 'Voice', 'waitcast' ), __( 'Always 100%: it is the device\'s own and can only be lowered. It is the reference, so set the panel\'s TV or speaker by ear on it.', 'waitcast' ) ),
		array( __( '**Chime volume**', 'waitcast' ), __( 'From 50% to 100%, 90% by default.', 'waitcast' ) ),
		array( __( '**Content volume (music and videos with sound)**', 'waitcast' ), __( 'From 30% to 80%, 70% by default, and never above the chime volume minus 20 points: lowering the chime lowers the content with it, and the screen says so.', 'waitcast' ) ),
	)
);
DocMarkup::subheading( __( 'Testing the sound', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'Each row has a **Test** button that plays its sound once at the level the row shows now, saved or not: the red emergency tone, the test phrase, the chime, or ten seconds from the middle of a music track.', 'waitcast' ),
		__( '**Play the tests on** chooses where: this computer, or an active panel, which plays the test at its next request, within two minutes. Set the TV or speaker by the voice first, then the chime and the content by their sliders.', 'waitcast' ),
		__( 'The content is tested on a panel only, from a track it has downloaded, at its measured gain; a panel with no music plays a reference tone.', 'waitcast' ),
		__( 'A panel that may not play sound without a tap shows its sound button, and one tap plays the test.', 'waitcast' ),
		__( 'Only whoever manages devices sees the panels; the voice needs Site PWA.', 'waitcast' ),
	)
);
DocMarkup::subheading( __( 'Phrases and chime', 'waitcast' ) );
DocMarkup::para(
	sprintf(
		/* translators: 1: the ticket token, 2: the desk token, 3: the service token. */
		__( 'The phrase a panel speaks for a call with a desk and for one without, where %1$s is the ticket, %2$s the desk and %3$s the service; empty uses the built-in phrase. A phrase without %1$s is refused and the stored one kept.', 'waitcast' ),
		'`{{ticket}}`',
		'`{{counter}}`',
		'`{{service}}`'
	)
);
DocMarkup::items(
	array(
		__( 'The ticket is spoken one character at a time (S A 0 0 1), so a priority level\'s letter and the service\'s are never read as a word.', 'waitcast' ),
		__( 'The chime is an MP3 or OGG on this site, such as one uploaded to the Media Library; empty plays the built-in chime. A panel reads the phrases and the chime when it loads, so reload it after a change.', 'waitcast' ),
		__( 'A chime file is brought to the same loudness as the music and videos before the call volume applies, so a file recorded loud or quiet plays at the same level, also on an iPhone or iPad.', 'waitcast' ),
		__( 'The voice is the device\'s own and cannot be measured: it follows the call volume over the volume of the device\'s voice.', 'waitcast' ),
		__( '**New-ticket alert** is what a panel shows and says when a ticket reaches queues that were idle, on the panels that alert (Devices → Configure); empty uses the built-in text, and it is cut at 160 characters.', 'waitcast' ),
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
