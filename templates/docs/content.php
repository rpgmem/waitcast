<?php
/**
 * Documentation topic: content.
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
use WaitCast\Content\Schedule;
?>
<p><?php esc_html_e( 'WaitCast → Content sets what a location\'s panels play: a screen list of images, videos and web pages, and a music list, each in order. A file comes from the Media Library, and a page by its address.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'A browser plays sound only after someone touches the screen. When it blocks the music, the panel shows "Tap to turn on the sound"; one tap starts the music and the voice. A track the device cannot play is skipped, and its name is not shown.', 'waitcast' ); ?></p>
<p><?php esc_html_e( 'With no rule, an item plays every day on every panel of its location. Its advanced rules narrow it to a range of dates, a time of day, some weekdays or some panels.', 'waitcast' ); ?></p>
<p>
	<?php
	echo esc_html(
		sprintf(
			/* translators: %s: the most a panel keeps, such as "1 GB". */
			__( 'A panel downloads the files and keeps them, so it goes on playing without a connection. The screen shows how much a panel would keep against its limit of %s.', 'waitcast' ),
			size_format( Schedule::LIMIT_BYTES )
		)
	);
	?>
</p>
