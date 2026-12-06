<?php
/**
 * The content and the music playlist. A part the layouts include.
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
<div class="wc-panel-playlist" data-waitcast-panel="playlist" hidden></div>
