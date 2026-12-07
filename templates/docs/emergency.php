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
<p><?php esc_html_e( 'Emergency notice puts one notice over the whole screen of every panel of a location, or of every location: choose Where, write a title, an optional text and the minutes it stays, then Send the emergency notice. Panels paired while it lasts show it too. It shows in red, whatever the panel\'s colours and layout.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'While it shows, the chime plays at once and again every minute, the media and the music pause, and calls go quiet on the panel: operators keep calling and the console works as usual, but the panel neither chimes nor speaks a call. When its time is up, or someone presses End now under Showing now, the panel goes back to the calls and the content. A new notice replaces the one of the same place; one for every location and one for a location can both be live, and a panel shows the newer.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'Only an account with the WaitCast - Manager role, or an administrator, may send or end a notice: managing content is not enough. It is a public screen: write no names.', 'waitcast' ); ?></p>
