<?php
/**
 * An agenda (#477), printed once beside the layouts. The content player
 * clones it, puts the item's title and subtitle in it and fills the body
 * with the events, grouped by day; every text of an event comes formatted
 * in the manifest, and the badge of an event on now is the one string here,
 * so the script holds none. On a wide strip the stylesheet shows up to three
 * events side by side.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<article class="wc-agenda" data-wc-agenda-now="<?php esc_attr_e( 'Now', 'waitcast' ); ?>">
	<header class="wc-agenda-head">
		<h2 class="wc-agenda-title" data-wc-agenda="title"></h2>
		<span class="wc-agenda-sub" data-wc-agenda="subtitle"></span>
	</header>
	<div class="wc-agenda-body" data-wc-agenda="body"></div>
</article>
