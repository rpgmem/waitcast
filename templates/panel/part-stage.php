<?php
/**
 * The content and the music playlist. A part the layouts include. The media
 * layer covers the location's name while the content player shows an item,
 * and a message (#88) covers both while it lasts.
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
<div class="wc-panel-media" data-waitcast-media hidden></div>
<div class="wc-panel-playlist" data-waitcast-panel="playlist" hidden></div>
<div class="wc-panel-message" data-waitcast-panel="message" role="status" hidden>
	<p class="wc-panel-message-title">{{title}}</p>
	<p class="wc-panel-message-body" data-waitcast-if="body">{{body}}</p>
</div>
