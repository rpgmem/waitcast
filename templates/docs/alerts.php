<?php
/**
 * Documentation topic: alerts on panels, a message or an emergency notice
 * (#286).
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
<p><?php esc_html_e( 'Alerts puts something on the panels over the calls and the content. Use it sparingly: an alert that shows every day stops being read. A message is for a passing announcement; an emergency notice only for a real risk.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'On the air now, at the top, lists every message and emergency notice showing, with where it shows and until when; End now takes it off every panel it reached. While anything is on the air, the menu shows how many beside Alerts.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'To send one, choose the Kind, then Where: every location (emergency only), a location\'s every panel, or single panels. Write a title and an optional text, pick a Duration (or Other… for 1 to 240 minutes) and send. It is a public screen: write no names. The preview shows how the panel will look, and Recent keeps the last alerts sent, with Use again to fill the form with one.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'An alert stays in Recent for 15 days after it was last sent; sending it again starts its 15 days again. Delete takes one off the list at once; it does not touch an alert on the air.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'The rest of the form shows once at least one location or panel is ticked (or every location, for an emergency); until then the screen asks for one. Unticking every target hides it again and keeps what was typed.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A message takes the content area: the media and the music pause, the chime plays once and nothing is spoken. When its time is up it leaves and the content goes on with the next item. A new message replaces the one a panel shows, and a call still takes its turn. Sending one needs the permission to manage content.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'An emergency notice takes the whole screen, in the colour of its level, and asks you to confirm before it goes. Sent to a location or to every location, it reaches the panels paired while it lasts too; sent to single panels, it reaches those only. A new notice replaces the one of the same place; when a panel has more than one, it shows the newer.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Every notice has a Level from the Civil Defence colour scale, and the form explains each one. It shows in the colour of its level, with the level\'s name above the title, whatever the panel\'s colours and layout. Green (Observation) and yellow (Attention) play their tone once and calls go on; orange (Alert) plays again every minute and calls go on; red (Emergency) plays every minute and purple (Extreme risk) every 30 seconds, and calls go quiet on the panel: operators keep calling and the console works as usual, but the panel neither chimes nor speaks a call.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Each level has its own alert tone, which tells it apart by ear from a call and from the other levels: one soft tone (green), two rising tones (yellow), quick beeps in threes (orange), a high-low tone (red) and a rising sweep (purple). From orange up, the panel speaks the level and the title after the tone, where its device has a voice in the site\'s language. The tones are drawn by the panel itself, so they play offline, and the chime chosen in the settings stays the sound of calls. Listen, beside each level on the form, plays its tone in your browser.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'At every level the media and the music pause while it shows. Only an account with the WaitCast - Manager role, or an administrator, may send or end an emergency notice: managing content is not enough, and without that permission the Emergency kind does not show.', 'waitcast' ); ?></p>
