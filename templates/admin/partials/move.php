<?php
/**
 * The ↑ / ↓ buttons of an item in a list a manager orders (#340), one markup
 * for every such list: the Content screen's items, and a location's queues,
 * services and desks. The first item's ↑ and the last item's ↓ are disabled
 * by the script that draws or moves the list.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Icons;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<button type="button" class="wc-btn wc-btn-neutral wc-btn-icon" data-wc-move="-1">
	<?php echo Icons::svg( 'chevron-up' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span class="screen-reader-text"><?php esc_html_e( 'Move up', 'waitcast' ); ?></span>
</button>
<button type="button" class="wc-btn wc-btn-neutral wc-btn-icon" data-wc-move="1">
	<?php echo Icons::svg( 'chevron-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span class="screen-reader-text"><?php esc_html_e( 'Move down', 'waitcast' ); ?></span>
</button>
