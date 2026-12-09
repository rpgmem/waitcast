<?php
/**
 * Documentation topic: settings.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Follow\Survey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p><?php esc_html_e( 'The Settings group of the WaitCast menu holds what applies to every location, and only an administrator opens it: General, Devices and issuing, and Panels. Save settings, in the side column, saves the open section and keeps the others as they were.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'General, Appearance: Dark Mode turns the WaitCast screens of the WordPress admin dark (On), keeps them light (Off), or follows the device\'s preference (Auto). When Free Form Certificate is active, the field shows Controlled by Free Form Certificate and WaitCast follows the Dark Mode set in FFC Settings → General, so both plugins look alike.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'General, Logo: the logo panels and issuers show. The site\'s logo is the theme\'s logo, or else the site icon; with neither, panels and issuers show no logo. Custom shows an image chosen with Choose an image, a JPG, PNG or WebP from the Media Library. Switching back to the site\'s logo keeps the custom image, so Custom brings it back without choosing it again. A panel or an issuer reads the logo when it loads its page.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'General, Logo, Show this logo on a panel\'s loading screen: off, a panel shows WaitCast\'s mark while it loads; on, it shows the logo chosen above, or WaitCast\'s mark when there is none.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'General, Pause reasons: the reasons an operator picks on Pause at the console, one per line, in the order the console shows them. A pause keeps the reason as it was named when taken, so renaming a line leaves the earlier pauses under the old name; an empty list is refused and the previous one kept.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'General, Wait target: how many minutes a ticket may wait for its call and count as within target in the reports. A service can set its own on its location\'s Queues and services tab, where 0 follows this one. The daily job counts each closed day with the targets in force, and counts again the days whose tickets are still kept.', 'waitcast' ); ?></p>
<p>
	<?php
	printf(
		/* translators: %d: how many days a survey comment is kept. */
		esc_html__( 'General, Satisfaction survey: off by default. When on, the follow page of a finished ticket asks, on the day it was issued, for a score from 1 (very bad) to 5 (very good) and an optional comment, once per ticket. The answer carries no name and is tied to the service, the desk and the operator who called the ticket. The comment is stored encrypted and the daily job deletes it after %d days; the score is kept.', 'waitcast' ),
		(int) Survey::COMMENT_DAYS
	);
	?>
</p>
<p><?php esc_html_e( 'Devices and issuing: how often a device\'s visit is recorded (a device is offline after twice that), how many tickets an issuer may issue a minute, how many bookings an issuer may make an hour (Bookings per hour per issuer, 10 by default, refused attempts included), and after how many days without a visit the daily job revokes a device.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels: whether panels show names. A name is shown as the first name and the initials of the surnames, and each panel can say otherwise.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Keep the weather for (minutes), on the same tab, from 10 to 180 and 30 by default: how long the site keeps a location\'s forecast before asking Open-Meteo again, in the background, so a panel never waits for it. A forecast twice as old, and at least three hours old, is no longer shown.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels, Sound: the volumes of every panel, in a fixed order. The voice is the reference: it is the device\'s own and can only be lowered, so it always plays at 100%, and the panel\'s TV or speaker is set by ear on it. Emergency tones always play at 100% too. Chime volume goes from 50% to 100%, 90% by default. Content volume (music and videos with sound) goes from 30% to 80%, 70% by default, and never above the chime volume minus 20 points: lowering the chime lowers the content with it, and the screen says so. A panel reads the volumes when it loads, so reload it after a change.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels, Sound, Test: each row has a Test button that plays its sound once at the level the row shows now, saved or not: the red emergency tone, the test phrase, the chime, or ten seconds from the middle of a music track. Play the tests on chooses where: this computer, or an active panel, which plays the test at its next request, within two minutes; set the TV or speaker by the voice first, then the chime and the content by their sliders. The content is tested on a panel only, from a track it has downloaded, at its measured gain; a panel with no music plays a reference tone. A panel that may not play sound without a tap shows its sound button, and one tap plays the test. Only whoever manages devices sees the panels; the voice needs Site PWA.', 'waitcast' ); ?></p>
<p>
	<?php
	printf(
		/* translators: 1: the ticket token, 2: the desk token, 3: the service token. */
		esc_html__( 'Panels, Sound, Phrases and chime: the phrase a panel speaks for a call with a desk and for one without, where %1$s is the ticket, %2$s the desk and %3$s the service; empty uses the built-in phrase. The chime is an audio file on this site; empty plays the built-in chime. A panel reads both when it loads, so reload it after a change.', 'waitcast' ),
		'<code>{{ticket}}</code>',
		'<code>{{counter}}</code>',
		'<code>{{service}}</code>'
	);
	?>
</p>
<p><?php esc_html_e( 'A chime file is brought to the same loudness as the music and videos before the call volume applies, so a file recorded loud or quiet plays at the same level, also on an iPhone or iPad. The voice is the device\'s own and cannot be measured: it follows the call volume over the volume of the device\'s voice.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Panels, Default post image: the image a post without a featured image shows on a panel. Choose an image picks a JPG, PNG or WebP from the Media Library, and Use the built-in image goes back to the plugin\'s own; the change reaches the panels when you save. An image deleted from the Media Library is replaced by the built-in one.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Encryption key, under Privacy at the end of General: whether the plugin\'s own key is configured, which the badge beside the title says (Configured or Not configured), where the key that encrypts names comes from, a line to paste into wp-config.php, and how to rotate it without losing the names of the last 30 days.', 'waitcast' ); ?></p>
