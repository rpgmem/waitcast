<?php
/**
 * The rules of a web page that no other kind takes, in an item's rules
 * form (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var callable(string): string $waitcast_icon An icon's markup, from the registry.
 */
?>
<div class="wc-admin-state is-warning" data-wc-for="page" data-wc-stream-address>
	<?php echo $waitcast_icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
	<p><?php esc_html_e( 'This address is a video. It still plays as a web page, which never ends with the video: add it again as an Online video and delete this item.', 'waitcast' ); ?></p>
</div>
