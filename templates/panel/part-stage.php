<?php
/**
 * The content and the music playlist: a note, "Now playing:" where the
 * panel's configuration turns it on (#133), and the track's name.
 *
 * The content and the music playlist. A part the layouts include. The media
 * layer covers the location's name while the content player shows an item,
 * and a message (#88) covers both while it lasts. The headlines ticker
 * (#476) runs along the bottom of the stage, its label here and its
 * headlines filled by the content player.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-content" data-waitcast-panel="content">
	<span class="wc-panel-placeholder">{{location}}</span>
</div>
<?php /* translators: 1: the page on screen, 2: how many pages the PDF has (#650). */ ?>
<div class="wc-panel-media" data-waitcast-media data-waitcast-page-format="<?php echo esc_attr_x( '%1$d / %2$d', 'page of pages', 'waitcast' ); ?>" hidden></div>
<div class="wc-panel-ticker" data-waitcast-ticker hidden>
	<span class="wc-panel-ticker-label"><?php esc_html_e( 'Latest', 'waitcast' ); ?></span>
	<div class="wc-panel-ticker-window"><div class="wc-panel-ticker-track" data-waitcast-ticker-track></div></div>
</div>
<div class="wc-panel-playlist" data-waitcast-panel="playlist" hidden>
	<?php echo WaitCast\Icons::svg( 'music' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span class="wc-panel-playlist-lead" data-waitcast-track="lead" hidden><?php esc_html_e( 'Now playing:', 'waitcast' ); ?></span>
	<span class="wc-panel-playlist-track" data-waitcast-track="name"></span>
</div>
<div class="wc-panel-message" data-waitcast-panel="message" role="status" hidden>
	<p class="wc-panel-message-title">{{title}}</p>
	<p class="wc-panel-message-body" data-waitcast-if="body">{{body}}</p>
</div>
