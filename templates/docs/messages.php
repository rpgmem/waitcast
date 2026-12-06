<?php
/**
 * Documentation topic: a message on panels.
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
<p><?php esc_html_e( 'Message on panels puts a short announcement on the panels you tick: a title, an optional text and the minutes it stays. It takes the content area at once; the media and the music pause, the chime plays once and nothing is spoken. When its time is up it leaves and the content goes on with the next item. A new message replaces the one a panel shows, End now takes it off, and a call still takes its turn. It is a public screen: write no names.', 'waitcast' ); ?></p>
