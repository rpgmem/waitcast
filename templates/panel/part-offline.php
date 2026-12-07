<?php
/**
 * The notice over the queue area when the site does not answer. A part
 * the layouts include.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-offline" data-waitcast-panel="offline" role="alert" hidden>
	<?php echo WaitCast\Icons::svg( 'wifi-off' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<span><?php esc_html_e( 'No connection — tell the operator', 'waitcast' ); ?></span>
</div>
