<?php
/**
 * The form that adds a link card to a location's list, a template the
 * script clones (`templates/admin/content.php`, #751).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Model\ContentItems;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var callable(string): string $waitcast_icon An icon's markup, from the registry.
 */
?>
<template data-wc-draft-template="link">
	<li class="wc-content-item is-draft">
		<form class="wc-content-draft" data-wc-draft-form>
			<input type="hidden" name="kind" value="link">
			<p class="wc-content-draft-title">
				<?php echo $waitcast_icon( 'qr' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<strong><?php esc_html_e( 'New link card', 'waitcast' ); ?></strong>
			</p>
			<div class="wc-content-grid">
				<label>
					<span><?php esc_html_e( 'Address for the QR code', 'waitcast' ); ?></span>
					<input type="url" class="regular-text" name="url" required placeholder="https://" maxlength="500">
				</label>
				<label>
					<span><?php esc_html_e( 'Title', 'waitcast' ); ?></span>
					<input type="text" class="regular-text" name="caption_title" required maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TITLE_MAX ); ?>">
				</label>
				<label class="wc-content-wide">
					<span><?php esc_html_e( 'Text', 'waitcast' ); ?></span>
					<input type="text" class="regular-text" name="caption_text" maxlength="<?php echo esc_attr( (string) ContentItems::CAPTION_TEXT_MAX ); ?>">
				</label>
			</div>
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
