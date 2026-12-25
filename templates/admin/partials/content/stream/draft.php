<?php
/**
 * The form that adds an online video to a location's list, a template the
 * script clones (`templates/admin/content.php`, #751).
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
<template data-wc-draft-template="stream">
	<li class="wc-content-item is-draft">
		<form class="wc-content-draft" data-wc-draft-form>
			<input type="hidden" name="kind" value="stream">
			<p class="wc-content-draft-title">
				<?php echo $waitcast_icon( 'monitor' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<strong><?php esc_html_e( 'New online video', 'waitcast' ); ?></strong>
			</p>
			<label>
				<span><?php esc_html_e( 'Video address', 'waitcast' ); ?></span>
				<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500" data-wc-stream-check-url>
			</label>
			<div class="wc-admin-state wc-stream-check" data-wc-stream-check aria-live="polite" hidden><p data-wc-stream-check-text></p></div>
			<p class="description"><?php esc_html_e( 'A YouTube or Vimeo video, or an HLS stream (.m3u8). It plays from the network and is never kept offline. A camera\'s RTSP needs a gateway that publishes HLS; see the documentation.', 'waitcast' ); ?></p>
			<div class="wc-admin-actions">
				<button type="submit" class="wc-btn wc-btn-create wc-btn-inline">
					<?php echo $waitcast_icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Add', 'waitcast' ); ?></span>
				</button>
				<button type="button" class="wc-btn wc-btn-neutral wc-btn-inline" data-wc-draft-cancel>
					<?php echo $waitcast_icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Cancel', 'waitcast' ); ?></span>
				</button>
			</div>
		</form>
	</li>
</template>
