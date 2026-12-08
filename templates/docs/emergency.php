<?php
/**
 * Documentation topic: an emergency notice on panels.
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
<p><?php esc_html_e( 'Emergency notice puts one notice over the whole screen of every panel of a location, or of every location: choose Where, write a title, an optional text and the minutes it stays, then Send the emergency notice. Panels paired while it lasts show it too.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Every notice has a Level from the Civil Defence colour scale, and the form explains each one. It shows in the colour of its level, with the level\'s name above the title, whatever the panel\'s colours and layout. Green (Observation) and yellow (Attention) play their tone once and calls go on; orange (Alert) plays again every minute and calls go on; red (Emergency) plays every minute and purple (Extreme risk) every 30 seconds, and calls go quiet on the panel: operators keep calling and the console works as usual, but the panel neither chimes nor speaks a call.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Each level has its own alert tone, which tells it apart by ear from a call and from the other levels: one soft tone (green), two rising tones (yellow), quick beeps in threes (orange), a high-low tone (red) and a rising sweep (purple). From orange up, the panel speaks the level and the title after the tone, where its device has a voice in the site\'s language. The tones are drawn by the panel itself, so they play offline, and the chime chosen in the settings stays the sound of calls. Listen, beside each level on the form, plays its tone in your browser.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'At every level the media and the music pause while it shows. When its time is up, or someone presses End now under Showing now, the panel goes back to the calls and the content. A new notice replaces the one of the same place; one for every location and one for a location can both be live, and a panel shows the newer.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Only an account with the WaitCast - Manager role, or an administrator, may send or end a notice: managing content is not enough. It is a public screen: write no names.', 'waitcast' ); ?></p>
