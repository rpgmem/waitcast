<?php
/**
 * A post's card (#100), printed once beside the layouts. The content player
 * clones it for each post and sets the text of each `data-wc-post` element;
 * an element whose value the post does not show is removed.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<article class="wc-post">
	<div class="wc-post-image" data-wc-post="image"></div>
	<div class="wc-post-body">
		<p class="wc-post-meta" data-wc-post="meta"><span class="wc-post-tag" data-wc-post="category"></span><span data-wc-post="date"></span></p>
		<h2 class="wc-post-title" data-wc-post="title"></h2>
		<p class="wc-post-excerpt" data-wc-post="excerpt"></p>
		<div class="wc-post-foot">
			<div class="wc-post-qr" data-wc-post="qr"></div>
			<div class="wc-post-cta">
				<strong><?php esc_html_e( 'Read on your phone', 'waitcast' ); ?></strong>
				<span class="wc-post-hint"><?php esc_html_e( 'Point the camera at the code', 'waitcast' ); ?></span>
				<span class="wc-post-url" data-wc-post="address"></span>
			</div>
			<ol class="wc-post-dots" data-wc-post="dots" aria-hidden="true"></ol>
		</div>
	</div>
</article>
