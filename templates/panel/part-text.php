<?php
/**
 * A text-only item (#475), printed once beside the layouts. The content
 * player clones it and puts the item's title and text in it; on a wide
 * strip the stylesheet keeps the title alone.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<article class="wc-text">
	<h2 class="wc-text-title" data-wc-text="title"></h2>
	<p class="wc-text-body" data-wc-text="text" hidden></p>
</article>
